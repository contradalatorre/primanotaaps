<?php

namespace App\Http\Controllers;

use App\Esercizio\Annotazione;
use App\Esercizio\Deposito;
use App\Esercizio\Differenze;
use App\Esercizio\ParereAi;
use App\Esercizio\Secondarieta;
use App\Esercizio\Verifiche;
use App\Models\DatiEsercizio;
use App\Models\NotaEsercizio;
use App\Models\RegistroModifica;
use App\Models\VersioneEsercizio;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * La pagina «Test dell'esercizio» (#53): sempre «provvisoria», calcolata dal vivo, con la spiegazione su tre livelli. La vede
 * chi ha `vedere`; confermare il criterio di secondarietà è di chi gestisce i dati dell'esercizio.
 */
class VerificheController extends Controller
{
    public function indice(): RedirectResponse
    {
        return redirect()->route('test-esercizio', today()->year);
    }

    public function mostra(Request $request, int $anno)
    {
        // Depositato (#60): gli esiti dell'istantanea, non un ricalcolo.
        if ($salvata = Deposito::salvata($anno)) {
            return view('esercizio.test-depositato', [
                'anno' => $anno, 'esiti' => Differenze::impronta($salvata['prospetti'])['esiti'],
                'parere' => ['impedimento' => null, 'note' => NotaEsercizio::dellEsercizio($anno)->with('autore', 'archiviataDa')->get()], // le note restano leggibili, senza pulsanti
            ]);
        }
        $proposte = $request->boolean('proposte');
        $test = Verifiche::pagina($anno, $proposte);
        $dati = $test['s']['dati'];
        $proposta = Annotazione::testo($anno, $test['s'], $dati->criterio_riparto);

        return view('esercizio.test', [
            'anno' => $anno,
            'proposte' => $proposte,
            's' => $test['s'],
            'catena' => $test['catena'],
            'soglie' => $test['soglie'],
            'confronto' => $test['confronto'],
            'annotazione' => ['proposta' => $proposta, 'salvata' => $dati->annotazione_in_calce, 'testo' => $dati->annotazione_in_calce ?? $proposta],
            'parere' => [
                // Il parere si calcola sulle sole imputazioni confermate: con l'interruttore delle proposte il pulsante guarda lo stesso test che guarda la richiesta.
                'impedimento' => ParereAi::impedimento($anno, $proposte ? Verifiche::pagina($anno) : $test),
                'note' => NotaEsercizio::dellEsercizio($anno)->with('autore', 'archiviataDa')->get(),
            ],
            'inAttesa' => Verifiche::inAttesa($anno),
            'inAttesaPrecedente' => $test['inAttesa'],
            'aggiornatoAl' => now(),
        ]);
    }

    /**
     * L'annotazione in calce (#54): il testo che il Tesoriere scrive al posto di quello precompilato dagli esiti. Il testo uguale al proposto
     * (o vuoto, o «ripristina») non si fissa: l'annotazione segue i dati finché nessuno la corregge. I ritorni a capo del browser sono CRLF.
     */
    public function annotazione(Request $request, int $anno): RedirectResponse
    {
        $campi = $request->validate(['testo' => ['nullable', 'string', 'max:5000'], 'ripristina' => ['nullable', 'boolean']]);
        $testo = $request->boolean('ripristina') ? '' : trim(str_replace(["\r\n", "\r"], "\n", $campi['testo'] ?? ''));

        $proposte = $request->boolean('proposte'); // l'interruttore della pagina da cui si salva: il testo proposto era calcolato con quella scelta

        DatiEsercizio::sottoBlocco($request->user(), $anno, function (DatiEsercizio $dati) use ($request, $anno, $testo, $proposte) {
            DatiEsercizio::controllaNonAnonimizzato([$anno], 'stato'); // un esercizio anonimizzato non riceve nomi nuovi (#69, #94)
            // Il PDF di deposito non porta l'annotazione: dopo il deposito non si scrive più (#60).
            if ($dati->stato === 'depositato') {
                throw ValidationException::withMessages(['stato' => "L'esercizio $anno è depositato: l'annotazione in calce non si cambia più."]);
            }
            $prima = $dati->istantanea();
            // La proposta si calcola a riga bloccata, con i dati appena riletti.
            $proposta = Annotazione::testo($anno, Verifiche::secondarieta($anno, $proposte), $dati->criterio_riparto);
            $dati->update(['annotazione_in_calce' => $testo === '' || $testo === $proposta ? null : $testo]);
            if ($dati->istantanea() !== $prima) {
                RegistroModifica::registra($request->user(), $dati, 'modificato', $prima, $dati->istantanea());
            }
        });

        return redirect()->route('test-esercizio', ['anno' => $anno] + ($proposte ? ['proposte' => 1] : []))->with('ok', 'Annotazione in calce salvata.');
    }

    public function confermaCriterio(Request $request, int $anno): RedirectResponse
    {
        $criterio = $request->validate(['criterio' => ['required', Rule::in(['a', 'b'])]])['criterio'];

        // Anche l'esercizio prima è bloccato (in ordine di anno): il rientro viene dalla sua versione approvata, che una riapertura concorrente può togliere.
        DatiEsercizio::sottoBlocchi($request->user(), [$anno - 1, $anno], function (array $tutti) use ($request, $criterio, $anno) {
            $dati = $tutti[$anno];
            // Il criterio si fissa con la prima approvazione (#59) e non cambia più, nemmeno dopo una riapertura: cambiarlo cancellerebbe il rientro (art. 4 DM 107/2021).
            if ($dati->approvato() || VersioneEsercizio::where('esercizio', $anno)->exists()) {
                throw ValidationException::withMessages(['criterio' => "L'esercizio $anno è stato approvato: il criterio di secondarietà è fissato."]);
            }
            $rientro = Verifiche::rientro($anno);
            if ($rientro !== null && $rientro['criterio'] !== $criterio) {
                throw ValidationException::withMessages(['criterio' => "Dopo la secondarietà non rispettata dell'esercizio ".($anno - 1).' si usa lo stesso criterio ('.$rientro['criterio'].'), con la soglia ridotta.']);
            }
            $prima = $dati->istantanea();
            $dati->update(['criterio_secondarieta' => $criterio]);
            if ($dati->istantanea() !== $prima) {
                RegistroModifica::registra($request->user(), $dati, 'modificato', $prima, $dati->istantanea());
            }
        });

        return redirect()->route('test-esercizio', $anno)->with('ok', 'Criterio di secondarietà confermato: il '.Secondarieta::SOGLIE[$criterio].'% (criterio '.$criterio.').');
    }
}
