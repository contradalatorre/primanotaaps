<?php

namespace App\Consegne;

use App\Drive;
use App\DriveNonDisponibile;
use App\Esercizio\Pdf;
use App\Mail\PassaggioDiConsegne;
use App\Mail\PromemoriaPassaggio;
use App\Models\ImpostazioniAssociazione;
use App\Models\Passaggio;
use App\Models\PassaggioElemento;
use App\Models\PassaggioRiserva;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Onboarding\Prova;
use App\Permesso;
use App\RegistroErrori;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Cosa succede fuori dal database a ogni passaggio di stato (#70, #28): le email con la posta del Workspace, il PDF dell'istantanea sul drive condiviso, il riquadro «Da vedere»
 * e il promemoria mensile. Tutto parte dopo la transazione che cambia lo stato e non la fa mai fallire: la posta o il drive giù lasciano un errore nel registro (e nello stato
 * del sistema) e il passaggio va avanti. In prova (ADR 0003) non parte niente.
 */
final class Avvisi
{
    /** Per quanti giorni dopo la presa in carico o l'annullamento il «Da vedere» lo ricorda a chi non ha agito. */
    public const GIORNI_IN_EVIDENZA = 14;

    public static function statoCambiato(Passaggio $passaggio, string $evento): void
    {
        if (app(Prova::class)->attiva()) {
            return;
        }
        if ($evento === 'preso_in_carico') {
            self::caricaPdf($passaggio);
        }
        foreach (self::destinatari($passaggio, $evento) as $utente) {
            try {
                Mail::to($utente->email)->send(new PassaggioDiConsegne($passaggio, $evento));
            } catch (Throwable $e) {
                report($e); // la posta giù non ferma niente: gli altri destinatari e il passaggio restano
                RegistroErrori::registra('passaggio.posta', 'Una email del passaggio di consegne non è partita: '.RegistroErrori::descrivi($e));
            }
        }
    }

    /**
     * Chi riceve l'email, e chi vede il «Da vedere», a ogni passaggio di stato (#28): avvio, l'uscente e il nuovo; consegna firmata, il nuovo e gli Amministratori; presa in carico,
     * tutto il direttivo (e l'uscente anche se non ha più l'accesso); annullamento, l'uscente e il nuovo.
     *
     * @return Collection<int, User>
     */
    public static function destinatari(Passaggio $passaggio, string $evento): Collection
    {
        $parti = User::whereIn('id', [$passaggio->uscente_id, $passaggio->nuovo_id])->get();
        $utenti = match ($evento) {
            'consegnato' => User::whereKey($passaggio->nuovo_id)->get()->concat(User::amministratoriAttivi()->get()),
            'preso_in_carico' => $parti->concat(self::direttivo()),
            default => $parti,
        };

        return $utenti->unique('id')->filter(fn (User $u) => ! $u->emergenza && filled($u->email))->values();
    }

    /** Il direttivo: chi è dell'associazione e ha un'assegnazione in corso. Non gli esterni (il Lettore esterno ha il suo accesso, non la posta del direttivo). */
    private static function direttivo(): Collection
    {
        return User::where('esterno', false)->where('emergenza', false)->whereHas('assegnazioniAttive')->get();
    }

    /**
     * Il PDF della pagina fissata, nella cartella del drive condiviso usata per l'esportazione (#13). Un drive non configurato o giù non disfa la presa in carico: l'istantanea
     * è nel database e il PDF si scarica da lì; l'errore va nello stato del sistema e l'Amministratore riprova dalla pagina del passaggio.
     *
     * @return bool se il PDF è sul drive
     */
    public static function caricaPdf(Passaggio $passaggio): bool
    {
        $drive = app(Drive::class);
        $cartella = (string) config('services.drive.cartella_backup');
        try {
            if (! $drive->configurato() || $cartella === '') {
                throw new DriveNonDisponibile('Il drive condiviso non è configurato (credenziali del service account o cartella mancanti).');
            }
            $id = $drive->carica(self::nomeFile($passaggio), self::pdf($passaggio), 'application/pdf', $cartella);
            $passaggio->update(['drive_id' => $id]);

            return true;
        } catch (Throwable $e) {
            // Dei nostri errori il messaggio è sicuro; degli altri resta il dettaglio nel log e qui solo il punto.
            $nostro = $e instanceof DriveNonDisponibile;
            $nostro || report($e);
            RegistroErrori::registra('passaggio.drive', 'Il PDF del passaggio di consegne n. '.$passaggio->id.' non è sul drive condiviso: '.($nostro ? $e->getMessage() : RegistroErrori::descrivi($e)).' Si scarica dalla pagina del passaggio e si ricarica da lì.');

            return false;
        }
    }

    public static function nomeFile(Passaggio $passaggio): string
    {
        return 'passaggio-di-consegne-'.$passaggio->preso_in_carico_il->format('Y-m-d').'.pdf';
    }

    /** Il PDF dell'istantanea (mai della pagina di oggi): con lettera, riserve e nomi, non è un prospetto ufficiale e non ha il PDF/A. */
    public static function pdf(Passaggio $passaggio): string
    {
        $anno = $passaggio->preso_in_carico_il->year;
        $impostazioni = ImpostazioniAssociazione::per($anno)?->only(['denominazione']) ?? [];
        $intestazione = [
            ($impostazioni['denominazione'] ?? '') ?: 'Denominazione da inserire',
            'Passaggio di consegne della tesoreria',
            'Da '.$passaggio->istantanea['passaggio']['uscente'].' a '.$passaggio->istantanea['passaggio']['nuovo'].' · presa in carico il '.$passaggio->preso_in_carico_il->format('d/m/Y'),
        ];

        return Pdf::crea('Passaggio di consegne', $intestazione, Sezioni::da($passaggio->istantanea, $passaggio), 'Istantanea del passaggio di consegne alla presa in carico del '.$passaggio->preso_in_carico_il->format('d/m/Y H:i'));
    }

    /**
     * Il riquadro «Da vedere» per chi deve fare qualcosa o saperlo (#28), ricavato dallo stato dei passaggi: non c'è un «visto» da segnare, quindi un avviso sparisce quando lo stato cambia
     * e, per la presa in carico e l'annullamento, dopo `GIORNI_IN_EVIDENZA`.
     * shortcut: nessuna riga «vista» per persona (come le menzioni): chi non apre la home in quei giorni non lo vede; da rivedere se serve la certezza della lettura.
     *
     * @return Collection<int, array{testo: string, link: string}>
     */
    public static function daVedere(User $utente): Collection
    {
        $avvisi = collect();
        $amministratore = $utente->puo(Permesso::GestirePassaggioConsegne);
        $recente = now()->subDays(self::GIORNI_IN_EVIDENZA);
        foreach (Passaggio::with('uscente', 'nuovo')->where(fn ($q) => $q->where('in_corso', 1)->orWhere('preso_in_carico_il', '>=', $recente)->orWhere('annullato_il', '>=', $recente))->orderBy('id')->get() as $p) {
            $link = route('passaggio.mostra', $p);
            // Le parti contano finché hanno l'accesso (#96): una revoca non lascia leggere il nome dell'altro né il motivo dell'annullamento.
            $uscente = Passaggi::parte($utente, $p->uscente_id);
            $nuovo = Passaggi::parte($utente, $p->nuovo_id);
            $testo = match ($p->stato) {
                'avviato' => match (true) {
                    $uscente => 'È stato avviato il passaggio di consegne a '.$p->nuovo->name.': completa la pagina (conta di cassa, elementi esterni, lettera) e firma la consegna.',
                    $nuovo => 'È stato avviato il passaggio di consegne: '.$p->uscente->name.' completa la pagina e firma la consegna, poi tocca a te.',
                    default => null,
                },
                'consegnato' => match (true) {
                    $nuovo => 'La consegna è firmata'.($p->senza_uscente ? ' da un Amministratore, senza il tesoriere uscente' : '').': leggi la pagina e firma la presa in carico, con le tue riserve se ne hai.',
                    $amministratore => 'Consegna firmata'.($p->senza_uscente ? ' senza il tesoriere uscente' : '').'; ora firma la presa in carico '.$p->nuovo->name.($p->esito_uscente === null ? '. Scegli cosa ne è di '.$p->uscente->name.' dopo il passaggio.' : '.'),
                    default => null,
                },
                'preso_in_carico' => $p->preso_in_carico_il >= $recente && ($uscente || self::direttivo()->contains('id', $utente->id))
                    ? $p->nuovo->name.' ha preso in carico la tesoreria il '.$p->preso_in_carico_il->format('d/m/Y').': leggi l’istantanea del passaggio.' : null,
                'annullato' => ($uscente || $nuovo) && $p->annullato_il >= $recente ? 'Il passaggio di consegne è stato annullato: '.$p->motivo_annullamento : null,
                default => null,
            };
            if ($testo !== null) {
                $avvisi->push(['testo' => $testo, 'link' => $link]);
            }
        }

        return $avvisi;
    }

    /**
     * Il promemoria mensile (#28): finché dopo un passaggio restano riserve aperte o elementi esterni in sospeso, una email al tesoriere in carica e agli Amministratori.
     *
     * @return int le email mandate
     */
    public static function promemoria(): int
    {
        $riserve = self::riserveAperte()->count();
        $elementi = self::elementiInSospeso()->count();
        if ($riserve + $elementi === 0) {
            return 0;
        }
        $inviate = 0;
        $destinatari = collect([TesoriereInCarica::attuale()?->utente])->filter()->concat(User::amministratoriAttivi()->get())->unique('id')->filter(fn (User $u) => ! $u->emergenza && filled($u->email));
        foreach ($destinatari as $utente) {
            try {
                Mail::to($utente->email)->send(new PromemoriaPassaggio($riserve, $elementi));
                $inviate++;
            } catch (Throwable $e) {
                report($e);
                RegistroErrori::registra('passaggio.posta', 'Il promemoria sul passaggio di consegne non è partito: '.RegistroErrori::descrivi($e));
            }
        }

        return $inviate;
    }

    /** Le riserve ancora aperte dei passaggi conclusi: ciò che stato del sistema e promemoria contano. */
    public static function riserveAperte()
    {
        return PassaggioRiserva::aperte()->whereHas('passaggio', fn ($p) => $p->where('stato', 'preso_in_carico'))->with('passaggio.nuovo');
    }

    /** Gli elementi esterni ancora in sospeso dei passaggi conclusi. */
    public static function elementiInSospeso()
    {
        return PassaggioElemento::where('stato', 'in_sospeso')->whereHas('passaggio', fn ($p) => $p->where('stato', 'preso_in_carico'))->with('passaggio');
    }
}
