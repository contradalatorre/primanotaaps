<?php

namespace App\Http\Controllers;

use App\Models\ImportEstratto;
use App\Models\Movimento;
use App\SuggerimentiAi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Chiedere un suggerimento all'AI (#66): per i movimenti senza proposta di un import, dopo la conferma di chi ha letto il costo stimato, o per un movimento solo.
 * Per chi ha `chiedere_suggerimenti_ai` (#16); le regole del servizio stanno in `App\SuggerimentiAi`.
 */
class SuggerimentiAiController extends Controller
{
    public function import(Request $request, ImportEstratto $import): RedirectResponse
    {
        abort_unless($import->stato === 'confermato', 404);
        $esito = SuggerimentiAi::chiedi($request->user(), $import->movimenti()->orderBy('id')->get());

        return redirect()->route('import.revisione', $import)->with('ok', SuggerimentiAi::racconta($esito));
    }

    public function movimento(Request $request, Movimento $movimento): RedirectResponse
    {
        abort_unless($movimento->classificabileDa($request->user()), 403);
        $esito = SuggerimentiAi::chiedi($request->user(), collect([$movimento]));

        return back()->with('ok', SuggerimentiAi::racconta($esito));
    }
}
