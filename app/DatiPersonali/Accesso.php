<?php

namespace App\DatiPersonali;

use App\Models\Movimento;
use Illuminate\Database\Eloquent\Builder;

/**
 * Il diritto di accesso (#69, #27): i movimenti di una controparte, per rispondere a una richiesta. Il campo controparte non c'è: il nome sta nella descrizione dell'estratto
 * quindi si cerca lì (la causale è un codice della banca, non un nome).
 */
final class Accesso
{
    /** Le righe che la pagina mostra: l'esportazione le ha tutte. */
    public const MOSTRATI = 200;

    /**
     * Le parole cercate si trovano tutte, in qualunque ordine («Giulia Bianchi» trova «BIANCHI GIULIA»), senza badare a maiuscole e accenti (la collazione del database); `%` e `_` sono lettere.
     * Anche gli eliminati: sono dati personali come gli altri.
     * shortcut: si cerca solo nei movimenti (descrizione), non nei riferimenti dei giustificativi né nelle note; da allargare se una richiesta lo chiede.
     *
     * Restituisce la query, senza relazioni: la pagina ne carica 200 e conta il resto, il CSV le carica tutte.
     *
     * @return Builder<Movimento>
     */
    public static function cerca(string $testo): Builder
    {
        $parole = preg_split('/\s+/u', trim($testo), -1, PREG_SPLIT_NO_EMPTY);
        $query = Movimento::withTrashed()->orderBy('data')->orderBy('id');
        foreach ($parole as $parola) {
            $come = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $parola).'%';
            $query->where('descrizione', 'like', $come);
        }

        return $query;
    }
}
