<?php

namespace App\DatiPersonali;

use App\Mail\AnonimizzazioneProposta;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Onboarding\Prova;
use App\RegistroErrori;
use Illuminate\Support\Facades\Mail;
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
        $destinatari = collect([TesoriereInCarica::attuale()?->utente])->filter()->concat(User::amministratoriAttivi()->get())->unique('id')->filter(fn (User $u) => ! $u->emergenza && filled($u->email));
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
