<?php

namespace App\DatiPersonali;

use App\Esercizio\Deposito;
use App\Mail\AnonimizzazioneProposta;
use App\Mascheratore;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use App\Models\RaccoltaOccasionale;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Onboarding\Prova;
use App\Permesso;
use App\RegistroErrori;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * L'anonimizzazione di un esercizio dieci anni dopo la sua fine (#69, #27, glossario): la propone l'app, la conferma l'Amministratore.
 * Gli esercizi si riconoscono dai movimenti (anche eliminati): uno storico (#63) non ne ha e non c'è niente da anonimizzare.
 */
final class Anonimizzazione
{
    /** Anni dalla fine dell'esercizio (#27: «Conservazione»). */
    public const ANNI = 10;

    /**
     * L'ultimo esercizio finito da `ANNI` anni: il 31 dicembre di quell'anno più dieci anni è oggi o prima.
     */
    public static function ultimoScaduto(): int
    {
        $limite = today()->subYears(self::ANNI);

        return $limite->month === 12 && $limite->day === 31 ? $limite->year : $limite->year - 1;
    }

    /**
     * Gli esercizi scaduti con movimenti la cui anonimizzazione nessuno ha ancora confermato, dal più vecchio.
     *
     * @return list<int>
     */
    public static function daAnonimizzare(): array
    {
        $fatti = DatiEsercizio::whereNotNull('anonimizzato_il')->pluck('esercizio')->map(fn ($anno) => (int) $anno)->all();

        return Movimento::withTrashed()->where('data', '<=', self::ultimoScaduto().'-12-31')->selectRaw('distinct year(data) as anno')->orderBy('anno')->pluck('anno')
            ->map(fn ($anno) => (int) $anno)->reject(fn (int $anno) => in_array($anno, $fatti, true))->values()->all();
    }

    /**
     * La conferma dell'Amministratore (#27): importi e classificazione restano, la controparte resta il suo tipo (`tipo_controparte`: l'app non ha altro campo, il nome sta nella descrizione),
     * i nomi spariscono dalle descrizioni, dalle causali, dai riferimenti dei giustificativi, dalle note dell'esercizio (#67: testo e dati di partenza) e dal registro delle modifiche di quei movimenti, le note si cancellano (e le loro menzioni).
     * Sui conti PayPal la descrizione è il nome di chi paga (colonna «Nome»), senza formule che il mascheratore riconosca e anche per chi non è un utente: diventa `[controparte PayPal]`, come per l'AI
     * (`SuggerimentiAi::descrizione`), nei movimenti, nei conflitti di import e nel registro (#94).
     * Anche il testo libero dell'anno: righe figurative, destinazioni dell'avanzo, raccolte occasionali e liberalità, motivazione di una riapertura, e le righe del registro di quegli oggetti e dell'esercizio (#94).
     * Vale anche per gli eliminati. Non è una scrittura di movimenti nel senso di #60: l'esercizio depositato resta depositato e le cifre della sua istantanea (versione approvata e deposito) sono ciò che la conservazione tiene.
     * Nell'istantanea non ci sono movimenti né controparti (#27, «Esportazioni»), ma ci sono i testi liberi (raccolte, liberalità, destinazioni dell'avanzo): si mascherano (#96, `mascheraIstantanee`),
     * e l'impronta del PDF depositato resta quella del file inviato. La chiave dei movimenti, che contiene la descrizione, diventa casuale (#96).
     *
     * Dopo la conferma l'esercizio non si scrive più (`DatiEsercizio::controllaNonAnonimizzato`).
     * shortcut: il dizionario del mascheratore sono gli utenti (non c'è un'anagrafica dei soci) e non c'è un'anteprima. Da chiudere quando c'è l'anagrafica o se serve un'anteprima.
     * shortcut: `annotazione_in_calce` (dati dell'esercizio) è testo libero e non si tocca: la scrive il Tesoriere sugli esiti dei test, e il suo testo precompilato non porta nomi.
     *
     * Si blocca la riga dei dati e i movimenti dell'anno, e solo dopo si legge (REPEATABLE READ); il permesso dell'Amministratore si rilegge a riga bloccata (`gestire_utenti`).
     * Ogni riga che poi si riscrive si legge con blocco: una lettura semplice, su MySQL, vedrebbe la fotografia della transazione e non ciò che altri hanno scritto nel frattempo.
     *
     * @return array{esercizio: int, movimenti: int, note_cancellate: int, righe_registro: int}
     *
     * @throws ValidationException sotto `anno`
     */
    public static function conferma(User $utente, int $anno): array
    {
        $movimenti = collect();
        $blocca = function () use ($anno, &$movimenti) {
            $movimenti = Movimento::withTrashed()->whereBetween('data', ["$anno-01-01", "$anno-12-31"])->orderBy('id')->lockForUpdate()->get(['id', 'conto_id', 'chiave', 'descrizione', 'causale', 'motivazione_eliminazione']);
        };

        // Prima, senza blocchi: `sottoBlocchi` crea la riga dei dati e un anno sbagliato non deve lasciarne una vuota. Il controllo che vale è quello sotto, a riga bloccata.
        self::controlla($anno, Movimento::withTrashed()->whereBetween('data', ["$anno-01-01", "$anno-12-31"])->exists());

        return DatiEsercizio::sottoBlocchi($utente, [$anno], function (array $dati) use ($utente, $anno, &$movimenti) {
            if ($dati[$anno]->anonimizzato_il !== null) {
                self::rifiuta("L'esercizio $anno è già anonimizzato.");
            }
            self::controlla($anno, $movimenti->isNotEmpty());

            $mascheratore = Mascheratore::degliUtenti();
            $maschera = fn (?string $testo) => $testo === null ? null : $mascheratore->maschera($testo);
            $ids = $movimenti->pluck('id')->all();
            // I movimenti dei conti PayPal: il formato di un conto non cambia, quindi i conti si leggono senza bloccarli (i conti si bloccano prima dei movimenti: bloccarli qui invertirebbe l'ordine).
            $paypal = array_fill_keys($movimenti->whereIn('conto_id', DB::table('conti')->where('formato_import', 'paypal_csv')->pluck('id')->all())->pluck('id')->all(), true);
            foreach ($movimenti as $m) {
                DB::table('movimenti')->where('id', $m->id)->update([
                    'descrizione' => isset($paypal[$m->id]) ? Mascheratore::CONTROPARTE_PAYPAL : $maschera($m->descrizione), 'causale' => $maschera($m->causale),
                    'motivazione_eliminazione' => $maschera($m->motivazione_eliminazione), 'updated_at' => now(),
                    // La chiave contiene la descrizione (sha1, o il codice di PayPal e Satispay): con il dump si proverebbero i nomi (#96). `Conto::classifica` non la usa più per gli anni anonimizzati.
                    ...($m->chiave === null ? [] : ['chiave' => 'anon:'.bin2hex(random_bytes(16))]),
                ]);
            }
            foreach (array_chunk($ids, 500) as $gruppo) {
                self::mascheraRighe(DB::table('giustificativi')->whereIn('movimento_id', $gruppo), ['riferimento'], $maschera);
                self::mascheraRighe(DB::table('imputazioni')->whereIn('movimento_id', $gruppo)->whereNotNull('forzatura_motivazione'), ['forzatura_motivazione'], $maschera);
                foreach (DB::table('import_conflitti')->whereIn('movimento_id', $gruppo)->lockForUpdate()->get(['id', 'movimento_id', 'riga']) as $c) {
                    $riga = json_decode($c->riga, true);
                    $nuova = array_map($maschera, array_intersect_key($riga, ['descrizione' => 1, 'causale' => 1]));
                    if (isset($paypal[$c->movimento_id]) && array_key_exists('descrizione', $nuova)) {
                        $nuova['descrizione'] = Mascheratore::CONTROPARTE_PAYPAL;
                    }
                    DB::table('import_conflitti')->where('id', $c->id)->update(['riga' => json_encode(array_merge($riga, $nuova), JSON_UNESCAPED_UNICODE)]);
                }
            }

            // Gli esempi di classificazione (#43, #63) non hanno movimento: si riconoscono dalla data. Il dizionario è quello di adesso, non quello di quando furono caricati.
            self::mascheraRighe(DB::table('esempi_classificazione')->whereBetween('data', ["$anno-01-01", "$anno-12-31"]), ['descrizione', 'causale'], $maschera);

            // Le note dell'esercizio (#67) copiano descrizioni, causali e nomi dei conti: il modello rifiuta ogni modifica, quindi si passa dalla tabella.
            foreach (DB::table('note_esercizio')->where('esercizio', $anno)->lockForUpdate()->get(['id', 'testo', 'dati_partenza']) as $n) {
                $partenza = json_decode($n->dati_partenza, true);
                array_walk_recursive($partenza, function (&$valore) use ($maschera) {
                    $valore = is_string($valore) ? $maschera($valore) : $valore;
                });
                DB::table('note_esercizio')->where('id', $n->id)->update(['testo' => $maschera($n->testo), 'dati_partenza' => json_encode($partenza, JSON_UNESCAPED_UNICODE)]);
            }

            // Il testo libero dell'esercizio (#94): le scritture di questi dati passano dal blocco della riga dei dati, che qui è nostro.
            self::mascheraRighe(DB::table('righe_figurative')->where('esercizio', $anno), ['descrizione'], $maschera);
            self::mascheraRighe(DB::table('destinazioni_avanzo')->where('esercizio', $anno), ['descrizione', 'nota'], $maschera);
            self::mascheraRighe(DB::table('versioni_esercizio')->where('esercizio', $anno), ['motivazione_riapertura'], $maschera);
            self::mascheraIstantanee($anno, $maschera);
            $raccolte = self::mascheraRighe(DB::table('raccolte_occasionali')->where('esercizio', $anno), RaccoltaOccasionale::TESTI, $maschera);
            foreach (array_chunk($raccolte, 500) as $gruppo) {
                self::mascheraRighe(DB::table('liberalita_non_monetarie')->whereIn('raccolta_id', $gruppo), ['descrizione', 'documento'], $maschera);
            }

            $note = [];
            foreach (array_chunk($ids, 500) as $gruppo) {
                array_push($note, ...DB::table('note')->where('oggetto_tipo', 'movimento')->whereIn('oggetto_id', $gruppo)->lockForUpdate()->pluck('id')->all());
            }
            // Il registro delle modifiche è in sola aggiunta per ogni scrittura dell'app (il modello rifiuta update e delete); questa è l'unica eccezione, decisa in #27: si toglie il nome, non la riga.
            $registro = fn (string $tipo) => DB::table('registro_modifiche')->where('oggetto_tipo', $tipo);
            // Gli oggetti che si tolgono (una destinazione, una liberalità) non ci sono più nella tabella: le loro righe di registro si riconoscono dall'esercizio che portano.
            $delAnno = fn (string $tipo) => $registro($tipo)->where(fn ($q) => $q->whereRaw("json_unquote(json_extract(prima, '\$.esercizio')) = ?", [(string) $anno])->orWhereRaw("json_unquote(json_extract(dopo, '\$.esercizio')) = ?", [(string) $anno]));
            $righe = 0;
            foreach (array_chunk($ids, 500) as $gruppo) {
                $righe += self::ripulisciRegistro($registro('movimento')->whereIn('oggetto_id', $gruppo), ['descrizione', 'giustificativi'], $maschera, false, $paypal);
            }
            foreach (array_chunk($note, 500) as $gruppo) {
                $righe += self::ripulisciRegistro($registro('nota')->whereIn('oggetto_id', $gruppo), ['testo'], $maschera, true);
                DB::table('note')->whereIn('id', $gruppo)->delete(); // le menzioni vanno con loro (chiave esterna a cascata)
            }
            $righe += self::ripulisciRegistro($delAnno('destinazione_avanzo'), ['descrizione', 'nota'], $maschera);
            $righe += self::ripulisciRegistro($delAnno('raccolta_occasionale'), [...RaccoltaOccasionale::TESTI, 'liberalita'], $maschera);
            $righe += self::ripulisciRegistro($registro('esercizio')->where('oggetto_id', $anno), [], $maschera); // approvazione e riapertura: la motivazione

            $dati[$anno]->forceFill(['anonimizzato_il' => now(), 'anonimizzato_da' => $utente->id])->save();
            $esito = ['esercizio' => $anno, 'movimenti' => count($ids), 'note_cancellate' => count($note), 'righe_registro' => $righe];
            // Come approvazione e deposito: l'oggetto è l'esercizio (l'anno), non la riga dei dati.
            RegistroModifica::create(['user_id' => $utente->id, 'oggetto_tipo' => 'esercizio', 'oggetto_id' => $anno, 'azione' => 'anonimizzazione', 'prima' => null, 'dopo' => $esito]);

            return $esito;
        }, Permesso::GestireUtenti, $blocca);
    }

    /**
     * Le istantanee di ogni versione dell'anno (#96): pagine e PDF di un esercizio approvato o depositato leggono da lì, non dalle tabelle. Si mascherano solo i testi liberi noti,
     * negli stessi punti del prospetto: i campi della relazione di ogni raccolta, descrizione e documento delle sue liberalità, descrizione e nota delle destinazioni dell'avanzo.
     * (I figurativi non ci sono: il Modello D ne tiene le somme per area, senza descrizione.) L'impronta del deposito si fissa prima, se la versione non l'ha: il PDF già inviato la porta,
     * e dopo la maschera quella ricalcolata sarebbe un'altra. Nell'istantanea del deposito i prospetti stanno sotto `prospetti`.
     */
    private static function mascheraIstantanee(int $anno, Closure $maschera): void
    {
        foreach (DB::table('versioni_esercizio')->where('esercizio', $anno)->lockForUpdate()->get(['id', 'istantanea', 'istantanea_deposito', 'impronta_deposito']) as $v) {
            $istantanea = json_decode($v->istantanea, true) ?? [];
            $deposito = $v->istantanea_deposito === null ? null : json_decode($v->istantanea_deposito, true);
            $nuove = [];
            if ($deposito !== null) {
                if ($v->impronta_deposito === null) {
                    $nuove['impronta_deposito'] = Deposito::improntaDi($deposito);
                }
                $nuovo = $deposito;
                $nuovo['prospetti'] = self::mascheraProspetti($deposito['prospetti'] ?? [], $maschera);
                if ($nuovo !== $deposito) {
                    $nuove['istantanea_deposito'] = json_encode($nuovo, JSON_UNESCAPED_UNICODE);
                }
            }
            if (($mascherata = self::mascheraProspetti($istantanea, $maschera)) !== $istantanea) {
                $nuove['istantanea'] = json_encode($mascherata, JSON_UNESCAPED_UNICODE);
            }
            if ($nuove !== []) {
                DB::table('versioni_esercizio')->where('id', $v->id)->update($nuove);
            }
        }
    }

    /** @return array i prospetti di `Verifiche::istantanea` con i testi liberi mascherati */
    private static function mascheraProspetti(array $p, Closure $maschera): array
    {
        $campi = function (array $riga, array $nomi) use ($maschera): array {
            foreach ($nomi as $nome) {
                if (is_string($riga[$nome] ?? null)) {
                    $riga[$nome] = $maschera($riga[$nome]);
                }
            }

            return $riga;
        };
        foreach ($p['rendiconto']['destinazione']['righe'] ?? [] as $i => $riga) {
            $p['rendiconto']['destinazione']['righe'][$i] = $campi($riga, ['descrizione', 'nota']);
        }
        foreach ($p['raccolte']['raccolte'] ?? [] as $i => $raccolta) {
            if (isset($raccolta['relazione']['campi'])) {
                $p['raccolte']['raccolte'][$i]['relazione']['campi'] = $campi($raccolta['relazione']['campi'], RaccoltaOccasionale::TESTI);
            }
            foreach ($raccolta['liberalita'] ?? [] as $j => $liberalita) {
                $p['raccolte']['raccolte'][$i]['liberalita'][$j] = $campi($liberalita, ['descrizione', 'documento']);
            }
        }

        return $p;
    }

    /**
     * Le colonne di testo di queste righe si mascherano (con blocco: si leggono per riscriverle). Tocca solo le righe che cambiano.
     *
     * @param  list<string>  $colonne
     * @return list<int> gli `id` delle righe lette
     */
    private static function mascheraRighe(Builder $righe, array $colonne, Closure $maschera): array
    {
        $ids = [];
        foreach ($righe->lockForUpdate()->get(['id', ...$colonne]) as $riga) {
            $ids[] = $riga->id;
            $nuove = [];
            foreach ($colonne as $colonna) {
                if ($riga->$colonna !== null && ($testo = $maschera($riga->$colonna)) !== $riga->$colonna) {
                    $nuove[$colonna] = $testo;
                }
            }
            if ($nuove !== []) {
                DB::table($righe->from)->where('id', $riga->id)->update($nuove);
            }
        }

        return $ids;
    }

    /**
     * Toglie i nomi da queste righe del registro: le `$chiavi` dei valori prima e dopo si mascherano (o, con `$cancella`, si svuotano: il testo di una nota), e la motivazione,
     * che è testo libero, si maschera. Per gli oggetti in `$paypal` (id => true) la descrizione è `[controparte PayPal]`.
     *
     * @param  list<string>  $chiavi
     * @param  array<int, true>  $paypal
     * @return int le righe cambiate
     */
    private static function ripulisciRegistro(Builder $righe, array $chiavi, Closure $maschera, bool $cancella = false, array $paypal = []): int
    {
        $cambiate = 0;
        foreach ($righe->lockForUpdate()->get(['id', 'oggetto_id', 'prima', 'dopo', 'motivazione']) as $riga) {
            $nuova = [];
            if ($riga->motivazione !== null && ($motivazione = $maschera($riga->motivazione)) !== $riga->motivazione) {
                $nuova['motivazione'] = $motivazione;
            }
            foreach (['prima', 'dopo'] as $colonna) {
                $valori = $riga->$colonna === null ? null : json_decode($riga->$colonna, true);
                $cambiato = false;
                foreach ($chiavi as $chiave) {
                    if (is_array($valori) && is_string($valori[$chiave] ?? null)) {
                        $nuovo = match (true) {
                            $cancella => null,
                            $chiave === 'descrizione' && isset($paypal[$riga->oggetto_id]) => Mascheratore::CONTROPARTE_PAYPAL,
                            default => $maschera($valori[$chiave]),
                        };
                        $cambiato = $cambiato || $nuovo !== $valori[$chiave];
                        $valori[$chiave] = $nuovo;
                    }
                }
                if ($cambiato) {
                    $nuova[$colonna] = json_encode($valori, JSON_UNESCAPED_UNICODE);
                }
            }
            if ($nuova !== []) {
                DB::table('registro_modifiche')->where('id', $riga->id)->update($nuova);
                $cambiate++;
            }
        }

        return $cambiate;
    }

    private static function controlla(int $anno, bool $haMovimenti): void
    {
        if ($anno > self::ultimoScaduto()) {
            self::rifiuta("L'esercizio $anno non è ancora finito da ".self::ANNI.' anni.');
        }
        if (! $haMovimenti) {
            self::rifiuta("L'esercizio $anno non ha movimenti da anonimizzare.");
        }
    }

    private static function rifiuta(string $messaggio): never
    {
        throw ValidationException::withMessages(['anno' => $messaggio]);
    }

    /**
     * L'avviso (#27): il 1° gennaio, e se la conferma non arriva entro il 31 marzo ogni mese da aprile. Per ogni esercizio conta l'anno in cui è scaduto (il suo + 11:
     * il primo gennaio dopo i dieci anni): lo stesso gennaio, e poi tutti i mesi da aprile, anche febbraio e marzo degli anni dopo. L'email elenca tutti gli esercizi da anonimizzare.
     * shortcut: il compito parte il primo del mese; se il cron HTTP di Aruba taceva il 1° gennaio e riparte a febbraio, quell'avviso di gennaio è perso e il prossimo è ad aprile.
     * Da cambiare se pesa, con la data dell'ultimo avviso.
     *
     * @return int le email mandate
     */
    public static function avvisa(): int
    {
        $anni = self::daAnonimizzare();
        $anno = now()->year;
        $mese = now()->month;
        $scattato = collect($anni)->contains(fn (int $e) => $anno > $e + self::ANNI + 1 || ($anno === $e + self::ANNI + 1 && ($mese === 1 || $mese >= 4)));
        if (! $scattato || app(Prova::class)->attiva()) {
            return 0;
        }
        $inviate = 0;
        // Se nessun tesoriere è indicato (#70), il ruolo di nome Tesoriere: come `Passaggi` lo riconosce.
        $tesorieri = ($attuale = TesoriereInCarica::attuale()?->utente) ? collect([$attuale])
            : User::where('esterno', false)->whereHas('assegnazioniAttive', fn ($a) => $a->conConti()->whereHas('ruolo', fn ($r) => $r->where('nome', 'Tesoriere')))->get();
        $destinatari = $tesorieri->concat(User::amministratoriAttivi()->get())->unique('id')->filter(fn (User $u) => ! $u->emergenza && filled($u->email));
        foreach ($destinatari as $utente) {
            try {
                Mail::to($utente->email)->send(new AnonimizzazioneProposta($anni));
                $inviate++;
            } catch (Throwable $e) {
                report($e);
                RegistroErrori::registra('anonimizzazione.posta', 'L’avviso di anonimizzazione non è partito: '.RegistroErrori::descrivi($e));
            }
        }

        return $inviate;
    }
}
