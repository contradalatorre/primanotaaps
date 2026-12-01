<?php

namespace App\Http\Controllers;

use App\DatiPersonali\Accesso;
use App\DatiPersonali\Anonimizzazione;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** I dati personali (#69, #27), per chi ha `gestire_utenti` (l'Amministratore): l'anonimizzazione degli esercizi finiti da dieci anni e le richieste di accesso. */
class DatiPersonaliController extends Controller
{
    public function indice()
    {
        return $this->pagina();
    }

    /** La ricerca è una POST (il nome non sta nell'indirizzo) e risponde con la pagina stessa, non con un reindirizzamento. */
    public function cerca(Request $request)
    {
        $q = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q'];
        $query = Accesso::cerca($q);

        return $this->pagina($q, $query->count(), $query->with('conto')->limit(Accesso::MOSTRATI)->get());
    }

    private function pagina(?string $q = null, int $totale = 0, ?Collection $risultati = null)
    {
        $anni = Anonimizzazione::daAnonimizzare();

        return view('dati-personali', [
            'q' => $q,
            'totale' => $totale,
            'risultati' => $risultati,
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
