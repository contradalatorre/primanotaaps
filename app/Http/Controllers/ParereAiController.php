<?php

namespace App\Http\Controllers;

use App\Esercizio\ParereAi;
use App\Models\NotaEsercizio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Il parere dell'AI sui test dell'esercizio (#67): per chi ha `chiedere_suggerimenti_ai` (#16). Le regole stanno in `App\Esercizio\ParereAi`; qui solo la richiesta,
 * il controllo (rifatto sul server: il pulsante non basta) e l'archiviazione della nota.
 */
class ParereAiController extends Controller
{
    public function chiedi(Request $request, int $anno): RedirectResponse
    {
        // Il controllo dell'impedimento lo rifà `ParereAi::chiedi`, sotto il blocco: qui si legge solo l'esito.
        $esito = ParereAi::chiedi($request->user(), $anno);
        $indietro = redirect()->route('test-esercizio', $anno)->withFragment('parere-ai');

        return $esito['errore'] === null
            ? $indietro->with('ok', 'Parere dell’AI salvato come nota dell’esercizio: l’AI non ha applicato nulla.')
            : $indietro->withErrors(['parere' => $esito['errore'].' Puoi riprovare.']);
    }

    public function archivia(Request $request, NotaEsercizio $nota): RedirectResponse
    {
        ParereAi::archivia($request->user(), $nota);

        return redirect()->route('test-esercizio', $nota->esercizio)->withFragment('parere-ai')->with('ok', 'Nota archiviata.');
    }
}
