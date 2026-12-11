<?php

namespace App\Consegne;

use App\Models\Assegnazione;
use App\Models\Conto;
use App\Models\Passaggio;
use App\Models\PassaggioElemento;
use App\Models\PassaggioRiserva;
use App\Models\RegistroModifica;
use App\Models\Ruolo;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Permesso;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gli stati del passaggio di consegne (#70, #28): avviato → consegnato → preso in carico, annullabile. Ogni cambio si fa in una transazione che blocca prima la riga del
 * passaggio e solo dopo rilegge i permessi di chi agisce (`unsetRelation`): una revoca arrivata nel frattempo vale. Le chiamate a Google (PDF sul drive) e la posta non stanno
 * qui dentro: partono dopo, da `Avvisi`.
 */
final class Passaggi
{
    private const SOLO_UNO = 'C’è già un passaggio di consegne in corso: si porta a termine o si annulla prima di avviarne un altro.';

    /**
     * Un Amministratore diverso dal nuovo tesoriere avvia il passaggio dal tesoriere in carica a `$nuovoId`. L'elenco degli elementi esterni riparte da quello dell'ultimo passaggio.
     *
     * @throws ValidationException sotto `nuovo_id`
     */
    public static function avvia(User $da, int $nuovoId): Passaggio
    {
        $passaggio = DB::transaction(function () use ($da, $nuovoId) {
            // Prima il blocco, poi i permessi riletti (REPEATABLE READ: la prima lettura senza blocco fisserebbe l'istantanea): il tesoriere in carica si legge a riga bloccata,
            // così due passaggi avviati insieme partono dallo stesso uscente e l'unicità di `in_corso` ne lascia passare uno.
            $uscente = TesoriereInCarica::orderByDesc('id')->lockForUpdate()->first();
            $da->unsetRelation('assegnazioniAttive');
            abort_unless($da->puo(Permesso::GestirePassaggioConsegne), 403);
            if ($nuovoId === $da->id) {
                throw self::rifiuta('nuovo_id', 'Un passaggio lo avvia un Amministratore diverso dal nuovo tesoriere: chiedi a un altro Amministratore o, se non ce n’è, entra con l’account di emergenza.');
            }
            $uscente ??= throw self::rifiuta('nuovo_id', 'Nessun tesoriere in carica: prima lo indichi, poi avvii il passaggio.');
            if ($uscente->user_id === $nuovoId) {
                throw self::rifiuta('nuovo_id', 'Il nuovo tesoriere è già il tesoriere in carica.');
            }
            if (! Tesoreria::candidati()->whereKey($nuovoId)->exists()) {
                throw self::rifiuta('nuovo_id', 'Il nuovo tesoriere è una persona dell’associazione con il suo account: non un esterno né l’account di emergenza.');
            }
            if (Passaggio::where('in_corso', 1)->exists()) {
                throw self::rifiuta('nuovo_id', self::SOLO_UNO);
            }

            // L'elenco riparte da quello dell'ultimo passaggio (nomi, non stati): l'Amministratore che ha aggiunto un elemento non lo rifà ogni volta.
            $ultimo = Passaggio::latest('id')->first();
            $nomi = $ultimo?->elementi->pluck('nome')->all() ?: Passaggio::ELEMENTI_PREDEFINITI;

            try {
                $passaggio = Passaggio::create(['uscente_id' => $uscente->user_id, 'nuovo_id' => $nuovoId, 'avviato_da' => $da->id, 'avviato_il' => now(), 'in_corso' => 1]);
            } catch (UniqueConstraintViolationException) {
                throw self::rifiuta('nuovo_id', self::SOLO_UNO);
            }
            foreach (array_values($nomi) as $ordine => $nome) {
                $passaggio->elementi()->save(new PassaggioElemento(['nome' => $nome, 'ordine' => $ordine]));
            }
            RegistroModifica::registra($da, $passaggio, 'avviato', null, ['uscente_id' => $passaggio->uscente_id, 'nuovo_id' => $nuovoId]);

            return $passaggio;
        });
        Avvisi::statoCambiato($passaggio, 'avviato');

        return $passaggio;
    }

    /**
     * Prima della presa in carico un Amministratore annulla il passaggio, con un motivo (#28).
     *
     * @throws ValidationException sotto `stato`
     */
    public static function annulla(User $da, Passaggio $passaggio, string $motivo): Passaggio
    {
        $passaggio = DB::transaction(function () use ($da, $passaggio, $motivo) {
            $passaggio = Passaggio::lockForUpdate()->findOrFail($passaggio->id);
            $da->unsetRelation('assegnazioniAttive');
            abort_unless(self::gestisce($da, $passaggio), 403);
            if (! $passaggio->inCorso()) {
                throw self::rifiuta('stato', 'Il passaggio è '.$passaggio->etichettaStato().': si annulla solo prima della presa in carico.');
            }
            $prima = $passaggio->stato;
            $passaggio->update(['stato' => 'annullato', 'in_corso' => null, 'annullato_il' => now(), 'annullato_da' => $da->id, 'motivo_annullamento' => $motivo]);
            RegistroModifica::registra($da, $passaggio, 'annullato', ['stato' => $prima], ['stato' => 'annullato'], $motivo);

            return $passaggio;
        });
        Avvisi::statoCambiato($passaggio, 'annullato');

        return $passaggio;
    }

    public const ESITI_USCENTE = ['tesoriere' => 'Resta Tesoriere, con una scadenza', 'consigliere' => 'Passa a Consigliere', 'nessuno' => 'Perde l’accesso'];

    /** La proposta di #28 per l'affiancamento: l'uscente resta Tesoriere per 30 giorni. */
    public const GIORNI_AFFIANCAMENTO = 30;

    /**
     * Cosa ne è dell'uscente alla presa in carico, lo sceglie un Amministratore finché il passaggio è in corso (#28): resta Tesoriere con una scadenza (un'assegnazione con
     * scadenza, senza meccanismi nuovi), passa a Consigliere o non ha più accesso. Si applica con la presa in carico, che senza questa scelta non si firma.
     *
     * @throws ValidationException sotto `esito` o `scade_il`
     */
    public static function scegliEsito(User $da, Passaggio $passaggio, string $esito, ?string $scadeIl): Passaggio
    {
        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $esito, $scadeIl) {
            abort_unless(self::gestisce($da, $passaggio), 403);
            if (! $passaggio->inCorso()) {
                throw self::rifiuta('esito', 'La scelta si fa finché il passaggio è in corso: dopo la presa in carico l’accesso dell’uscente si cambia dalla pagina degli utenti.');
            }
            if (! array_key_exists($esito, self::ESITI_USCENTE)) {
                throw self::rifiuta('esito', 'Scegli tra Tesoriere con scadenza, Consigliere o nessun accesso.');
            }
            $scadeIl = $esito === 'tesoriere' ? ($scadeIl ?: today()->addDays(self::GIORNI_AFFIANCAMENTO)->toDateString()) : null;
            if ($scadeIl !== null && $scadeIl < today()->toDateString()) {
                throw self::rifiuta('scade_il', 'La scadenza non può essere nel passato.');
            }
            self::ruoliDellEsito($esito); // meglio sapere subito se un ruolo è stato rinominato
            $prima = ['esito_uscente' => $passaggio->esito_uscente, 'uscente_scade_il' => $passaggio->uscente_scade_il?->toDateString()];
            $passaggio->update(['esito_uscente' => $esito, 'uscente_scade_il' => $scadeIl]);
            RegistroModifica::registra($da, $passaggio, 'esito_uscente', $prima, ['esito_uscente' => $esito, 'uscente_scade_il' => $scadeIl]);

            return $passaggio;
        });
    }

    /**
     * La firma del nuovo tesoriere: la presa in carico (#28). Con essa il tesoriere in carica cambia, la pagina si fissa nell'istantanea (con le riserve e la lettera) e l'uscente
     * ha l'accesso scelto dall'Amministratore. Serve che ogni cassa aperta abbia la conta congiunta o una riserva, e che l'Amministratore abbia scelto per l'uscente. Se togliere l'accesso
     * all'uscente lascerebbe il sistema senza Amministratori, la presa in carico non avviene (la guardia di `User::proteggendoUltimoAmministratore`). Il PDF sul drive e le email
     * partono dopo, e un loro errore non disfa nulla: l'istantanea è già nel database.
     *
     * @throws ValidationException sotto `stato`, `esito` o `conta`
     */
    public static function prendiInCarico(User $da, Passaggio $passaggio): Passaggio
    {
        $passaggio = self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da) {
            // Gli Amministratori si bloccano prima della prima lettura semplice (REPEATABLE READ): la guardia sull'ultimo di `applicaEsito` conta su una fotografia presa dopo.
            User::bloccaAmministratori();
            abort_unless(self::parte($da, $passaggio->nuovo_id), 403);
            if ($passaggio->stato !== 'consegnato') {
                throw self::rifiuta('stato', $passaggio->stato === 'avviato' ? 'L’uscente non ha ancora firmato la consegna.' : 'Il passaggio è '.$passaggio->etichettaStato().': la presa in carico si firma una volta sola, dopo la consegna.');
            }
            if ($passaggio->esito_uscente === null) {
                throw self::rifiuta('esito', 'Prima un Amministratore sceglie cosa ne è dell’uscente: resta Tesoriere con una scadenza, passa a Consigliere o perde l’accesso.');
            }
            $legate = $passaggio->riserve()->pluck('voce')->all();
            $mancano = self::casseSenzaConta($passaggio)->reject(fn (Conto $c) => in_array('conta:'.$c->id, $legate, true));
            if ($mancano->isNotEmpty()) {
                throw self::rifiuta('conta', 'Serve la conta di cassa congiunta alla data della consegna, o una riserva con il motivo, per: '.$mancano->pluck('nome')->join(', ').'.');
            }

            $passaggio->update(['stato' => 'preso_in_carico', 'in_corso' => null, 'preso_in_carico_il' => now()]);
            // L'istantanea prima di cambiare l'accesso dell'uscente: «chi ha accesso» è com'era al momento della firma.
            $passaggio->update(['istantanea' => Pagina::completa($passaggio)]);
            TesoriereInCarica::create(['user_id' => $passaggio->nuovo_id, 'dal' => now(), 'passaggio_id' => $passaggio->id]);
            self::applicaEsito($passaggio);
            RegistroModifica::registra($da, $passaggio, 'preso_in_carico', ['stato' => 'consegnato'], ['stato' => 'preso_in_carico', 'riserve' => $passaggio->riserve()->count(), 'esito_uscente' => $passaggio->esito_uscente]);

            return $passaggio;
        });
        Avvisi::statoCambiato($passaggio, 'preso_in_carico');

        return $passaggio;
    }

    /** @return array{0: ?Ruolo, 1: ?Ruolo} */
    private static function ruoliDellEsito(string $esito): array
    {
        $tesoriere = Ruolo::where('nome', 'Tesoriere')->first();
        $consigliere = Ruolo::where('nome', 'Consigliere')->first();
        // shortcut: i ruoli si riconoscono dal nome predefinito («Tesoriere», «Consigliere»); se l'Amministratore li ha rinominati la scelta si ferma con un messaggio e l'accesso si cambia dalla pagina degli utenti.
        if (($esito === 'tesoriere' && ! $tesoriere) || ($esito === 'consigliere' && ! $consigliere)) {
            throw self::rifiuta('esito', 'Il ruolo «'.($esito === 'tesoriere' ? 'Tesoriere' : 'Consigliere').'» non esiste più con questo nome: scegli un’altra via o cambia l’accesso dell’uscente dalla pagina degli utenti.');
        }

        return [$tesoriere, $consigliere];
    }

    private static function applicaEsito(Passaggio $passaggio): void
    {
        [$tesoriere, $consigliere] = self::ruoliDellEsito($passaggio->esito_uscente);
        $uscente = $passaggio->uscente_id;

        User::proteggendoUltimoAmministratore(function () use ($passaggio, $uscente, $tesoriere, $consigliere) {
            $sue = fn () => Assegnazione::where('user_id', $uscente);
            if ($passaggio->esito_uscente === 'nessuno') {
                $sue()->get()->each->delete();
            } elseif ($passaggio->esito_uscente === 'consigliere') {
                // Le assegnazioni da Tesoriere finiscono (sono quelle che danno la tesoreria); quelle di altri ruoli restano.
                $sue()->where('ruolo_id', $tesoriere?->id)->get()->each->delete();
                if (! $sue()->attive()->where('ruolo_id', $consigliere->id)->exists()) {
                    Assegnazione::create(['user_id' => $uscente, 'ruolo_id' => $consigliere->id, 'tutti_i_conti' => true]);
                }
            } else {
                // Tesoriere con scadenza: quelle da Tesoriere che durano oltre la scadenza si accorciano; se non ce n'è nessuna se ne dà una.
                $scadenza = $passaggio->uscente_scade_il->toDateString();
                $attive = $sue()->attive()->where('ruolo_id', $tesoriere->id)->get();
                foreach ($attive as $a) {
                    if ($a->scade_il === null || $a->scade_il->toDateString() > $scadenza) {
                        $a->update(['scade_il' => $scadenza]);
                    }
                }
                if ($attive->isEmpty()) {
                    Assegnazione::create(['user_id' => $uscente, 'ruolo_id' => $tesoriere->id, 'tutti_i_conti' => true, 'scade_il' => $scadenza]);
                }
            }
        });
    }

    /**
     * Il tesoriere in carica scioglie una riserva, con data e nota (#28): da quel momento non è più aperta, e smette di comparire nello stato del sistema e nei promemoria.
     * È quello di adesso, non per forza il nuovo di quel passaggio: dopo un secondo passaggio la riserva di prima non resta senza nessuno che possa scioglierla.
     *
     * @throws ValidationException sotto `riserva`
     */
    public static function sciogliRiserva(User $da, PassaggioRiserva $riserva, ?string $nota): PassaggioRiserva
    {
        $passaggio = Passaggio::findOrFail($riserva->passaggio_id);

        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $riserva, $nota) {
            // A riga bloccata, come `avvia`: una presa in carico che arriva insieme aspetta qui.
            abort_unless(self::inCarica($da, true) && $passaggio->stato === 'preso_in_carico', 403);
            $riserva = $passaggio->riserve()->lockForUpdate()->findOrFail($riserva->id);
            if ($riserva->sciolta_il !== null) {
                throw self::rifiuta('riserva', 'La riserva è già sciolta.');
            }
            $riserva->update(['sciolta_il' => now(), 'sciolta_da' => $da->id, 'nota_scioglimento' => filled($nota) ? trim($nota) : null]);
            RegistroModifica::registra($da, $passaggio, 'riserva_sciolta', ['voce' => $riserva->voce, 'sciolta' => false], ['voce' => $riserva->voce, 'sciolta' => true, 'nota' => $riserva->nota_scioglimento]);

            return $riserva;
        });
    }

    /** Le voci fisse della pagina a cui legare una riserva; a queste si aggiungono `conta:<conto>`, `conto:<conto>` e `elemento:<id>`. */
    public const VOCI = [
        'esercizi' => 'Stato degli esercizi', 'dubbi' => 'Dubbi e movimenti non confermati', 'backup' => 'Ultimo backup', 'accessi' => 'Chi ha accesso',
        'menzioni' => 'Menzioni aperte', 'ereditato' => 'Regole, manuale e preventivi', 'lettera' => 'Lettera di consegna',
    ];

    /** Il nome della voce di una riserva, per chi legge. */
    public static function etichettaVoce(string $voce, Passaggio $passaggio): string
    {
        [$tipo, $id] = array_pad(explode(':', $voce, 2), 2, null);

        return match ($tipo) {
            'conta' => 'Conta di cassa: '.(Conto::find($id)?->nome ?? 'cassa n. '.$id),
            'conto' => 'Conto: '.(Conto::find($id)?->nome ?? 'n. '.$id),
            'elemento' => 'Elemento esterno: '.($passaggio->elementi->firstWhere('id', (int) $id)?->nome ?? 'n. '.$id),
            default => self::VOCI[$voce] ?? $voce,
        };
    }

    /** Le casse contanti aperte senza una conta congiunta di questo passaggio. @return Collection<int, Conto> */
    public static function casseSenzaConta(Passaggio $passaggio): Collection
    {
        return Conto::aperti()->where('tipo', 'cassa')->orderBy('nome')->get()->filter(fn (Conto $c) => $passaggio->contaCongiunta($c) === null)->values();
    }

    /**
     * La firma dell'uscente: «ho consegnato quanto descritto» (#28). Se l'uscente non c'è più o non collabora la firma un Amministratore al suo posto (non il nuovo tesoriere),
     * e le parti che toccavano all'uscente e non sono fatte diventano riserve automatiche: le casse senza conta congiunta, gli elementi esterni ancora in sospeso, la lettera non scritta.
     * Con l'uscente ogni cassa aperta vuole la conta congiunta o una riserva motivata.
     *
     * @throws ValidationException sotto `stato` o `conta`
     */
    public static function consegna(User $da, Passaggio $passaggio, bool $alPostoDelUscente): Passaggio
    {
        $passaggio = self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $alPostoDelUscente) {
            if ($passaggio->stato !== 'avviato') {
                throw self::rifiuta('stato', 'Il passaggio è '.$passaggio->etichettaStato().': la consegna si firma una volta sola, quando è avviato.');
            }
            // L'uscente firma da sé, se ha ancora l'accesso; al suo posto firma solo un Amministratore che non è il nuovo tesoriere, e deve dirlo (non succede per un clic sbagliato).
            $senza = ! self::parte($da, $passaggio->uscente_id);
            abort_unless(! $senza || ($alPostoDelUscente && self::gestisce($da, $passaggio)), 403);

            $casse = self::casseSenzaConta($passaggio);
            $legate = $passaggio->riserve()->pluck('voce')->all();
            if (! $senza) {
                $mancano = $casse->reject(fn (Conto $c) => in_array('conta:'.$c->id, $legate, true));
                if ($mancano->isNotEmpty()) {
                    throw self::rifiuta('conta', 'Serve la conta di cassa congiunta alla data della consegna, o una riserva con il motivo, per: '.$mancano->pluck('nome')->join(', ').'.');
                }
            } else {
                $automatiche = $casse->map(fn (Conto $c) => ['conta:'.$c->id, 'Conta di cassa congiunta non fatta: consegna senza il tesoriere uscente.'])->all();
                foreach ($passaggio->elementi as $elemento) {
                    if ($elemento->stato === 'in_sospeso') {
                        $automatiche[] = ['elemento:'.$elemento->id, 'Elemento esterno «'.$elemento->nome.'» non segnato dall’uscente: consegna senza il tesoriere uscente.'];
                    }
                }
                if (blank($passaggio->lettera)) {
                    $automatiche[] = ['lettera', 'Lettera di consegna non scritta: consegna senza il tesoriere uscente.'];
                }
                foreach ($automatiche as [$voce, $testo]) {
                    if (! in_array($voce, $legate, true)) {
                        $passaggio->riserve()->create(['voce' => $voce, 'testo' => $testo, 'automatica' => true, 'creata_da' => $da->id]);
                    }
                }
            }

            $passaggio->update(['stato' => 'consegnato', 'consegnato_il' => now(), 'consegnato_da' => $da->id, 'senza_uscente' => $senza]);
            RegistroModifica::registra($da, $passaggio, 'consegnato', ['stato' => 'avviato'], ['stato' => 'consegnato', 'senza_uscente' => $senza]);

            return $passaggio;
        });
        Avvisi::statoCambiato($passaggio, 'consegnato');

        return $passaggio;
    }

    /**
     * Una riserva legata a una voce della pagina, con il suo testo. Prima della consegna la scrive l'uscente, solo per saltare la conta di una cassa (`conta:<id>`, con il motivo);
     * dopo la consegna, finché non ha firmato la presa in carico, la scrive il nuovo tesoriere, su qualunque voce.
     *
     * @throws ValidationException sotto `voce` o `testo`
     */
    public static function aggiungiRiserva(User $da, Passaggio $passaggio, string $voce, string $testo): PassaggioRiserva
    {
        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $voce, $testo) {
            $uscenteAvviato = $passaggio->stato === 'avviato' && self::parte($da, $passaggio->uscente_id);
            $nuovoConsegnato = $passaggio->stato === 'consegnato' && self::parte($da, $passaggio->nuovo_id);
            abort_unless($uscenteAvviato || $nuovoConsegnato, 403);
            $testo = trim($testo);
            if ($testo === '') {
                throw self::rifiuta('testo', 'Scrivi il motivo della riserva.');
            }
            if ($uscenteAvviato && ! str_starts_with($voce, 'conta:')) {
                throw self::rifiuta('voce', 'Prima della consegna l’uscente può solo saltare la conta di cassa congiunta, con una riserva motivata.');
            }
            if (! self::voceValida($voce, $passaggio)) {
                throw self::rifiuta('voce', 'Quella voce non è nella pagina del passaggio.');
            }
            $riserva = $passaggio->riserve()->create(['voce' => $voce, 'testo' => $testo, 'creata_da' => $da->id]);
            RegistroModifica::registra($da, $passaggio, 'riserva_aggiunta', null, ['voce' => $voce, 'testo' => $testo]);

            return $riserva;
        });
    }

    private static function voceValida(string $voce, Passaggio $passaggio): bool
    {
        [$tipo, $id] = array_pad(explode(':', $voce, 2), 2, null);

        return match ($tipo) {
            'conta' => Conto::aperti()->where('tipo', 'cassa')->whereKey($id)->exists(),
            'conto' => Conto::aperti()->whereKey($id)->exists(),
            'elemento' => $passaggio->elementi()->whereKey($id)->exists(),
            default => $id === null && array_key_exists($voce, self::VOCI),
        };
    }

    /** La lettera di consegna la scrive l'uscente, finché il passaggio è avviato: con la consegna firmata il testo è fermo. */
    public static function scriviLettera(User $da, Passaggio $passaggio, ?string $testo): Passaggio
    {
        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $testo) {
            abort_unless(self::parte($da, $passaggio->uscente_id), 403);
            if ($passaggio->stato !== 'avviato') {
                throw self::rifiuta('lettera', 'La lettera si scrive finché il passaggio è avviato: dopo la consegna il testo è fermo.');
            }
            $testo = filled($testo) ? trim($testo) : null;
            RegistroModifica::registra($da, $passaggio, 'lettera_scritta', ['lettera' => $passaggio->lettera], ['lettera' => $testo]);
            $passaggio->update(['lettera' => $testo]);

            return $passaggio;
        });
    }

    /** Chi segna lo stato di un elemento esterno: le parti e chi gestisce il passaggio; dopo la presa in carico il tesoriere in carica di adesso e chi gestisce, l'uscente non più. */
    public static function puoSegnare(User $utente, Passaggio $passaggio, bool $bloccando = false): bool
    {
        return match ($passaggio->stato) {
            'avviato', 'consegnato' => self::parte($utente, $passaggio->uscente_id) || self::parte($utente, $passaggio->nuovo_id) || $utente->puo(Permesso::GestirePassaggioConsegne),
            // A riga bloccata (`bloccando`, dentro `segnaElemento`) come `sciogliRiserva`: una presa in carico che arriva insieme aspetta qui.
            'preso_in_carico' => self::inCarica($utente, $bloccando) || $utente->puo(Permesso::GestirePassaggioConsegne),
            default => false,
        };
    }

    /** Il tesoriere in carica di adesso, se ha ancora l'accesso. */
    public static function inCarica(User $utente, bool $bloccando = false): bool
    {
        $riga = TesoriereInCarica::orderByDesc('id');
        if ($bloccando) {
            $riga->lockForUpdate();
        }

        return $riga->first()?->user_id === $utente->id && $utente->puo(Permesso::Vedere);
    }

    /** Chi è una delle parti e ha ancora l'accesso: una revoca arrivata dopo l'avvio vale (le assegnazioni si rileggono a riga bloccata, `sottoBlocco`). */
    public static function parte(User $utente, int $parteId): bool
    {
        return $utente->id === $parteId && $utente->puo(Permesso::Vedere);
    }

    /** Chi gestisce il passaggio: un Amministratore diverso dal nuovo tesoriere (#28), che non decide su ciò che firma. */
    public static function gestisce(User $utente, Passaggio $passaggio): bool
    {
        return $utente->id !== $passaggio->nuovo_id && $utente->puo(Permesso::GestirePassaggioConsegne);
    }

    /**
     * Passato, non serve o in sospeso, con chi l'ha segnato e una nota. Mai credenziali, codici o PIN: la pagina lo ricorda e qui non si può controllare.
     *
     * @throws ValidationException sotto `stato`
     */
    public static function segnaElemento(User $da, Passaggio $passaggio, int $elementoId, string $stato, ?string $nota): PassaggioElemento
    {
        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $elementoId, $stato, $nota) {
            abort_unless(self::puoSegnare($da, $passaggio, true), 403);
            if (! array_key_exists($stato, Passaggio::STATI_ELEMENTO)) {
                throw self::rifiuta('stato', 'Lo stato è passato, non serve o in sospeso.');
            }
            $elemento = $passaggio->elementi()->lockForUpdate()->findOrFail($elementoId);
            $prima = ['stato' => $elemento->stato, 'nota' => $elemento->nota];
            $dopo = ['stato' => $stato, 'nota' => filled($nota) ? trim($nota) : null];
            $elemento->update($dopo + ['segnato_da' => $da->id, 'segnato_il' => now()]);
            RegistroModifica::registra($da, $passaggio, 'elemento_segnato', ['elemento' => $elemento->nome] + $prima, ['elemento' => $elemento->nome] + $dopo);

            return $elemento;
        });
    }

    /** L'elenco degli elementi esterni lo cambia l'Amministratore, finché il passaggio è in corso. */
    public static function aggiungiElemento(User $da, Passaggio $passaggio, string $nome): PassaggioElemento
    {
        return self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $nome) {
            self::elencoModificabile($da, $passaggio);
            $elemento = $passaggio->elementi()->create(['nome' => trim($nome), 'ordine' => ($passaggio->elementi()->max('ordine') ?? -1) + 1]);
            RegistroModifica::registra($da, $passaggio, 'elemento_aggiunto', null, ['elemento' => $elemento->nome]);

            return $elemento;
        });
    }

    /** @throws ValidationException sotto `elemento` se una riserva è legata all'elemento: si scioglie prima */
    public static function togliElemento(User $da, Passaggio $passaggio, int $elementoId): void
    {
        self::sottoBlocco($da, $passaggio, function (Passaggio $passaggio) use ($da, $elementoId) {
            self::elencoModificabile($da, $passaggio);
            $elemento = $passaggio->elementi()->findOrFail($elementoId);
            if ($passaggio->riserve()->where('voce', 'elemento:'.$elemento->id)->exists()) {
                throw self::rifiuta('elemento', 'C’è una riserva legata a «'.$elemento->nome.'»: non si toglie dall’elenco.');
            }
            $elemento->delete();
            RegistroModifica::registra($da, $passaggio, 'elemento_tolto', ['elemento' => $elemento->nome], null);
        });
    }

    private static function elencoModificabile(User $da, Passaggio $passaggio): void
    {
        abort_unless(self::gestisce($da, $passaggio), 403);
        if (! $passaggio->inCorso()) {
            throw self::rifiuta('elemento', 'L’elenco degli elementi esterni si cambia finché il passaggio è in corso.');
        }
    }

    /**
     * Ogni cambio di stato o di dati del passaggio comincia da qui: la riga del passaggio si blocca per prima e solo dopo si rilegge chi agisce (una revoca arrivata
     * nel frattempo vale). I controlli di chi può fare cosa stanno nel lavoro, perché dipendono dallo stato letto a riga bloccata.
     *
     * @template T
     *
     * @param  callable(Passaggio): T  $lavoro
     * @return T
     */
    private static function sottoBlocco(User $da, Passaggio $passaggio, callable $lavoro): mixed
    {
        return DB::transaction(function () use ($da, $passaggio, $lavoro) {
            $bloccato = Passaggio::lockForUpdate()->findOrFail($passaggio->id);
            $da->unsetRelation('assegnazioniAttive');

            return $lavoro($bloccato);
        });
    }

    private static function rifiuta(string $campo, string $messaggio): ValidationException
    {
        return ValidationException::withMessages([$campo => $messaggio]);
    }
}
