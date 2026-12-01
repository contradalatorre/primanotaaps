<?php

namespace App\Http\Controllers;

use App\Euro;
use App\Models\ImpostazioniAssociazione;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Le impostazioni dell'associazione (#51, storia 135): denominazione, codice fiscale, numero RUNTS e affiliazione a una rete
 * nazionale (art. 85 c. 4). Valgono da un esercizio in poi: salvare per l'esercizio N scrive la riga «dal N» e non tocca i precedenti.
 * Per chi ha `gestire_impostazioni` (#16); ogni modifica va nel registro.
 */
class ImpostazioniController extends Controller
{
    public function index()
    {
        return view('impostazioni', ['righe' => ImpostazioniAssociazione::orderByDesc('dal_esercizio')->get(), 'anno' => today()->year]);
    }

    public function salva(Request $request): RedirectResponse
    {
        $dati = $request->validate([
            'dal_esercizio' => ['required', 'integer', 'between:2020,2100'],
            'denominazione' => ['required', 'string', 'max:255'],
            'codice_fiscale' => ['nullable', 'string', 'max:16'],
            'numero_runts' => ['nullable', 'string', 'max:255'],
            'soglia_vicino' => ['nullable', 'integer', 'between:1,99'], // oltre questa percentuale del limite un test è «vicino alla soglia» (#53)
            'ai_tetto_mensile' => ['nullable', 'string', 'max:30'], // in euro, come lo scrive chi compila: si salva in centesimi (#66)
        ]);
        $dati['affiliazione_rete'] = $request->boolean('affiliazione_rete');
        $dati['ai_automatico'] = $request->boolean('ai_automatico'); // spento di serie; lo accende chi ha `gestire_impostazioni` (#66)
        if (($dati['ai_tetto_mensile'] ?? null) === null) {
            unset($dati['ai_tetto_mensile']);
        } elseif (($centesimi = Euro::daTesto($dati['ai_tetto_mensile'])) === null || $centesimi < 0) {
            throw ValidationException::withMessages(['ai_tetto_mensile' => 'Scrivi il tetto in euro, con al più due decimali (es. 5 o 12,50).']);
        } else {
            $dati['ai_tetto_mensile'] = $centesimi;
        }
        if (($dati['soglia_vicino'] ?? null) === null) {
            unset($dati['soglia_vicino']); // non indicata: resta quella che c'è (o l'80% di partenza)
        }

        ImpostazioniAssociazione::scrivi($request->user(), $dati);

        return redirect()->route('impostazioni')->with('ok', 'Impostazioni salvate, valgono dall’esercizio '.$dati['dal_esercizio'].' in poi.');
    }
}
