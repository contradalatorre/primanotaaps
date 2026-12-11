<?php

namespace App\Consegne;

use App\Models\Passaggio;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Permesso;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Il tesoriere in carica (#70, glossario): chi risponde della tesoreria adesso. Cambia solo con un passaggio di consegne (`Passaggio`); al primo avvio lo indica l'Amministratore. */
final class Tesoreria
{
    /**
     * Chi legge le pagine del passaggio: come il registro, che il Lettore esterno vede solo se il suo ruolo ha il permesso (#28). Il Consigliere non ha quello del registro
     * ma ha la storia dei movimenti, e i passaggi conclusi sono in lettura anche per lui: o l'uno o l'altro. Chi gestisce il passaggio legge sempre.
     */
    public static function puoLeggere(User $utente, ?Passaggio $passaggio = null): bool
    {
        return $utente->puo(Permesso::VedereRegistroModifiche) || $utente->puo(Permesso::VedereStoriaMovimento) || $utente->puo(Permesso::GestirePassaggioConsegne)
            || ($passaggio?->inCorso() && (Passaggi::parte($utente, $passaggio->uscente_id) || Passaggi::parte($utente, $passaggio->nuovo_id))); // le parti leggono la loro pagina qualunque ruolo abbiano, ma solo finché il passaggio è in corso e hanno `Vedere` (una revoca vale, come per `Passaggi::parte`): dopo vale il permesso di tutti
    }

    /** Chi può essere tesoriere in carica: una persona dell'associazione che entra con il suo account, non un esterno né l'account di emergenza. */
    public static function candidati()
    {
        return User::where('esterno', false)->where('emergenza', false)->orderBy('name');
    }

    /**
     * Il primo avvio, senza passaggio. Una volta sola: dopo, il cambio è un passaggio di consegne (la riga `iniziale` è unica, anche per due richieste insieme).
     *
     * @throws ValidationException
     */
    public static function indica(User $da, int $userId): TesoriereInCarica
    {
        return DB::transaction(function () use ($da, $userId) {
            $da->unsetRelation('assegnazioniAttive');
            abort_unless($da->puo(Permesso::GestirePassaggioConsegne), 403);
            if (TesoriereInCarica::exists()) {
                throw ValidationException::withMessages(['user_id' => 'Il tesoriere in carica è già indicato: per cambiarlo si avvia un passaggio di consegne.']);
            }
            if (! self::candidati()->whereKey($userId)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Il tesoriere in carica è una persona dell’associazione con il suo account: non un esterno né l’account di emergenza.']);
            }

            try {
                $riga = TesoriereInCarica::create(['user_id' => $userId, 'dal' => now(), 'indicato_da' => $da->id, 'iniziale' => 1]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['user_id' => 'Il tesoriere in carica è già indicato: per cambiarlo si avvia un passaggio di consegne.']);
            }
            RegistroModifica::registra($da, $riga, 'indicato', null, ['user_id' => $userId, 'dal' => now()->toDateString()]);

            return $riga;
        });
    }
}
