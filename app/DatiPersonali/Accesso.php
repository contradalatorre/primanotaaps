<?php

namespace App\DatiPersonali;

use App\Models\Movimento;
use Illuminate\Database\Eloquent\Collection;

/**
 * Il diritto di accesso (#69, #27): i movimenti di una controparte, per rispondere a una richiesta. Il campo controparte non c'è: il nome sta nella descrizione dell'estratto
 * (e nella causale), quindi si cerca lì.
 */
final class Accesso
{
    /**
     * Le parole cercate si trovano tutte, in qualunque ordine («Giulia Bianchi» trova «BIANCHI GIULIA»), senza badare a maiuscole e accenti (la collazione del database); `%` e `_` sono lettere.
     * Anche gli eliminati: sono dati personali come gli altri.
     * shortcut: si cerca solo nei movimenti (descrizione e causale), non nei riferimenti dei giustificativi né nelle note; da allargare se una richiesta lo chiede.
     *
     * @return Collection<int, Movimento>
     */
    public static function cerca(string $testo): Collection
    {
        $parole = preg_split('/\s+/u', trim($testo), -1, PREG_SPLIT_NO_EMPTY);
        $query = Movimento::withTrashed()->with('conto', 'giustificativi')->orderBy('data')->orderBy('id');
        foreach ($parole as $parola) {
            $come = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $parola).'%';
            $query->where(fn ($q) => $q->where('descrizione', 'like', $come)->orWhere('causale', 'like', $come));
        }

        return $query->get();
    }
}
