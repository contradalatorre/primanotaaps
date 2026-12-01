<?php

namespace App\Http\Controllers;

use App\DatiPersonali\Accesso;
use App\DatiPersonali\Anonimizzazione;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** I dati personali (#69, #27), per chi ha `gestire_utenti` (l'Amministratore): l'anonimizzazione degli esercizi finiti da dieci anni e le richieste di accesso. */
class DatiPersonaliController extends Controller
{
    public function indice(Request $request)
    {
        $anni = Anonimizzazione::daAnonimizzare();
        $q = $request->validate(['q' => ['nullable', 'string', 'min:2', 'max:100']])['q'] ?? null;

        return view('dati-personali', [
            'q' => $q,
            'risultati' => filled($q) ? Accesso::cerca($q) : null,
            'anni' => $anni,
            'movimenti' => collect($anni)->mapWithKeys(fn (int $anno) => [$anno => Movimento::withTrashed()->whereBetween('data', ["$anno-01-01", "$anno-12-31"])->count()]),
            'fatti' => DatiEsercizio::with('anonimizzatoDa:id,name')->whereNotNull('anonimizzato_il')->orderBy('esercizio')->get(),
        ]);
    }

    public function anonimizza(Request $request, int $anno): RedirectResponse
    {
        $esito = Anonimizzazione::conferma($request->user(), $anno);

        return redirect()->route('dati-personali')->with('ok', "Esercizio $anno anonimizzato: {$esito['movimenti']} movimenti, {$esito['note_cancellate']} note cancellate, {$esito['righe_registro']} righe del registro ripulite.");
    }
}
