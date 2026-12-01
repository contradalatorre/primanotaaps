<?php

namespace App\DatiPersonali;

use App\Mail\AnonimizzazioneProposta;
use App\Mascheratore;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Onboarding\Prova;
use App\Permesso;
use App\RegistroErrori;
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
     * Vale anche per gli eliminati. Non è una scrittura di movimenti nel senso di #60: l'esercizio depositato resta depositato e la sua istantanea (versione approvata e deposito) non si tocca,
     * perché non ha mai nomi di persone fisiche (#27, «Esportazioni»: Modello D, rendiconto e PDF di deposito non hanno un campo controparte) e le sue cifre sono ciò che la conservazione tiene.
     *
     * Dopo la conferma l'esercizio non si scrive più (`DatiEsercizio::controllaNonAnonimizzato`).
     * shortcut: il dizionario del mascheratore sono gli utenti (non c'è un'anagrafica dei soci) e non c'è un'anteprima. Da chiudere quando c'è l'anagrafica o se serve un'anteprima.
     *
     * Si blocca la riga dei dati e i movimenti dell'anno, e solo dopo si legge (REPEATABLE READ); il permesso dell'Amministratore si rilegge a riga bloccata (`gestire_utenti`).
     *
     * @return array{esercizio: int, movimenti: int, note_cancellate: int, righe_registro: int}
     *
     * @throws ValidationException sotto `anno`
     */
    public static function conferma(User $utente, int $anno): array
    {
        $movimenti = collect();
        $blocca = function () use ($anno, &$movimenti) {
            $movimenti = Movimento::withTrashed()->whereBetween('data', ["$anno-01-01", "$anno-12-31"])->orderBy('id')->lockForUpdate()->get(['id', 'descrizione', 'causale', 'motivazione_eliminazione']);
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
            foreach ($movimenti as $m) {
                DB::table('movimenti')->where('id', $m->id)->update(['descrizione' => $maschera($m->descrizione), 'causale' => $maschera($m->causale), 'motivazione_eliminazione' => $maschera($m->motivazione_eliminazione), 'updated_at' => now()]);
            }
            foreach (array_chunk($ids, 500) as $gruppo) {
                foreach (DB::table('giustificativi')->whereIn('movimento_id', $gruppo)->get(['id', 'riferimento']) as $g) {
                    DB::table('giustificativi')->where('id', $g->id)->update(['riferimento' => $maschera($g->riferimento)]);
                }
                foreach (DB::table('imputazioni')->whereIn('movimento_id', $gruppo)->whereNotNull('forzatura_motivazione')->get(['id', 'forzatura_motivazione']) as $i) {
                    DB::table('imputazioni')->where('id', $i->id)->update(['forzatura_motivazione' => $maschera($i->forzatura_motivazione)]);
                }
                foreach (DB::table('import_conflitti')->whereIn('movimento_id', $gruppo)->get(['id', 'riga']) as $c) {
                    $riga = json_decode($c->riga, true);
                    DB::table('import_conflitti')->where('id', $c->id)->update(['riga' => json_encode(array_merge($riga, array_map($maschera, array_intersect_key($riga, ['descrizione' => 1, 'causale' => 1]))), JSON_UNESCAPED_UNICODE)]);
                }
            }

            // Gli esempi di classificazione (#43, #63) non hanno movimento: si riconoscono dalla data. Il dizionario è quello di adesso, non quello di quando furono caricati.
            foreach (DB::table('esempi_classificazione')->whereBetween('data', ["$anno-01-01", "$anno-12-31"])->get(['id', 'descrizione', 'causale']) as $e) {
                DB::table('esempi_classificazione')->where('id', $e->id)->update(['descrizione' => $maschera($e->descrizione), 'causale' => $maschera($e->causale)]);
            }

            // Le note dell'esercizio (#67) copiano descrizioni, causali e nomi dei conti: il modello rifiuta ogni modifica, quindi si passa dalla tabella.
            foreach (DB::table('note_esercizio')->where('esercizio', $anno)->get(['id', 'testo', 'dati_partenza']) as $n) {
                $partenza = json_decode($n->dati_partenza, true);
                array_walk_recursive($partenza, function (&$valore) use ($maschera) {
                    $valore = is_string($valore) ? $maschera($valore) : $valore;
                });
                DB::table('note_esercizio')->where('id', $n->id)->update(['testo' => $maschera($n->testo), 'dati_partenza' => json_encode($partenza, JSON_UNESCAPED_UNICODE)]);
            }

            $note = [];
            foreach (array_chunk($ids, 500) as $gruppo) {
                array_push($note, ...DB::table('note')->where('oggetto_tipo', 'movimento')->whereIn('oggetto_id', $gruppo)->pluck('id')->all());
            }
            // Il registro delle modifiche è in sola aggiunta per ogni scrittura dell'app (il modello rifiuta update e delete); questa è l'unica eccezione, decisa in #27: si toglie il nome, non la riga.
            $righe = 0;
            foreach (array_chunk($ids, 500) as $gruppo) {
                $righe += self::ripulisciRegistro('movimento', $gruppo, ['descrizione', 'giustificativi'], $mascheratore, false);
            }
            foreach (array_chunk($note, 500) as $gruppo) {
                $righe += self::ripulisciRegistro('nota', $gruppo, ['testo'], $mascheratore, true);
                DB::table('note')->whereIn('id', $gruppo)->delete(); // le menzioni vanno con loro (chiave esterna a cascata)
            }

            $dati[$anno]->forceFill(['anonimizzato_il' => now(), 'anonimizzato_da' => $utente->id])->save();
            $esito = ['esercizio' => $anno, 'movimenti' => count($ids), 'note_cancellate' => count($note), 'righe_registro' => $righe];
            RegistroModifica::registra($utente, $dati[$anno], 'anonimizzazione', null, $esito);

            return $esito;
        }, Permesso::GestireUtenti, $blocca);
    }

    /**
     * Toglie i nomi dalle righe del registro di questi oggetti: le `$chiavi` dei valori prima e dopo si mascherano (o, con `$cancella`, si svuotano: il testo di una nota), e la motivazione,
     * che è testo libero, si maschera.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $chiavi
     * @return int le righe cambiate
     */
    private static function ripulisciRegistro(string $tipo, array $ids, array $chiavi, Mascheratore $mascheratore, bool $cancella): int
    {
        $cambiate = 0;
        foreach (DB::table('registro_modifiche')->where('oggetto_tipo', $tipo)->whereIn('oggetto_id', $ids)->get(['id', 'prima', 'dopo', 'motivazione']) as $riga) {
            $nuova = [];
            if ($riga->motivazione !== null && ($motivazione = $mascheratore->maschera($riga->motivazione)) !== $riga->motivazione) {
                $nuova['motivazione'] = $motivazione;
            }
            foreach (['prima', 'dopo'] as $colonna) {
                $valori = $riga->$colonna === null ? null : json_decode($riga->$colonna, true);
                $cambiato = false;
                foreach ($chiavi as $chiave) {
                    if (is_array($valori) && is_string($valori[$chiave] ?? null)) {
                        $nuovo = $cancella ? null : $mascheratore->maschera($valori[$chiave]);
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
