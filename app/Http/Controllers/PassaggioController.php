<?php

namespace App\Http\Controllers;

use App\Consegne\Avvisi;
use App\Consegne\Pagina;
use App\Consegne\Passaggi;
use App\Consegne\Tesoreria;
use App\Models\Passaggio;
use App\Models\PassaggioRiserva;
use App\Models\RegistroAccesso;
use App\Models\TesoriereInCarica;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Il passaggio di consegne (#70, #28). Si legge con il permesso di leggere il registro o la storia dei movimenti (Amministratore, Tesoriere e Consigliere di serie, il Lettore esterno
 * solo se il suo ruolo ne ha uno); avviare, annullare e firmare al posto dell'uscente sono di `gestire_passaggio_consegne`. Le firme sono azioni delicate: dietro `password.confirm:riautentica`.
 */
class PassaggioController extends Controller
{
    public function indice(Request $request)
    {
        abort_unless(Tesoreria::puoLeggere($request->user()), 403);
        $inCarica = TesoriereInCarica::attuale();

        return view('passaggio.indice', [
            'inCarica' => $inCarica,
            'candidati' => $request->user()->can('gestire_passaggio_consegne') ? Tesoreria::candidati()->when($inCarica, fn ($q) => $q->where('id', '!=', $inCarica->user_id))->get(['id', 'name']) : collect(),
            'passaggi' => Passaggio::with('uscente', 'nuovo')->orderByDesc('id')->get(),
        ]);
    }

    public function indica(Request $request): RedirectResponse
    {
        $dati = $request->validate(['user_id' => ['required', 'integer']]);
        Tesoreria::indica($request->user(), $dati['user_id']);

        return redirect()->route('passaggio')->with('ok', 'Tesoriere in carica indicato.');
    }

    public function avvia(Request $request): RedirectResponse
    {
        $dati = $request->validate(['nuovo_id' => ['required', 'integer']]);
        $passaggio = Passaggi::avvia($request->user(), $dati['nuovo_id']);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Passaggio di consegne avviato.');
    }

    public function mostra(Request $request, Passaggio $passaggio)
    {
        abort_unless(Tesoreria::puoLeggere($request->user(), $passaggio), 403);

        $utente = $request->user();
        $amministratore = Passaggi::gestisce($utente, $passaggio); // l'Amministratore diverso dal nuovo tesoriere (#28)
        $uscente = Passaggi::parte($utente, $passaggio->uscente_id);
        $nuovo = Passaggi::parte($utente, $passaggio->nuovo_id);
        $passaggio->load('uscente', 'nuovo', 'avviatoDa', 'elementi');
        // In corso la pagina è dal vivo; dopo la presa in carico è l'istantanea con le parti che cambiano riletta dal vivo; annullato non ha niente da mostrare.
        $p = match ($passaggio->stato) {
            'preso_in_carico' => array_replace($passaggio->istantanea, Pagina::situazione($passaggio)), 'annullato' => null, default => Pagina::completa($passaggio)
        };

        // Le voci a cui legare una riserva: l'uscente prima della consegna solo la conta di una cassa, il nuovo dopo la consegna ogni voce della pagina.
        $voci = match (true) {
            $passaggio->stato === 'avviato' && $uscente => Passaggi::casseSenzaConta($passaggio)->mapWithKeys(fn ($c) => ['conta:'.$c->id => 'Conta di cassa: '.$c->nome])->all(),
            $passaggio->stato === 'consegnato' && $nuovo => collect(Passaggi::VOCI)
                ->union(collect($p['conti'])->where('tipo', 'cassa')->mapWithKeys(fn ($c) => ['conta:'.$c['id'] => 'Conta di cassa: '.$c['nome']]))
                ->union(collect($p['conti'])->mapWithKeys(fn ($c) => ['conto:'.$c['id'] => 'Conto: '.$c['nome']]))
                ->union($passaggio->elementi->mapWithKeys(fn ($e) => ['elemento:'.$e->id => 'Elemento esterno: '.$e->nome]))->all(),
            default => [],
        };

        return view('passaggio.mostra', [
            'passaggio' => $passaggio,
            'p' => $p,
            'voci' => $voci,
            // Cosa può fare chi guarda, adesso: le stesse regole che `Passaggi` rilegge a riga bloccata quando si agisce.
            'azioni' => [
                'lettera' => $passaggio->stato === 'avviato' && $uscente,
                'conta' => $passaggio->stato === 'avviato' && $uscente,
                'segna' => Passaggi::puoSegnare($utente, $passaggio),
                'elenco' => $passaggio->inCorso() && $amministratore,
                'consegna' => $passaggio->stato === 'avviato' && $uscente,
                'consegna_al_posto' => $passaggio->stato === 'avviato' && $amministratore && ! $uscente && ! $nuovo,
                'presa' => $passaggio->stato === 'consegnato' && $nuovo,
                'esito' => $passaggio->inCorso() && $amministratore,
                'scioglie' => $passaggio->stato === 'preso_in_carico' && Passaggi::inCarica($utente),
                'annulla' => $passaggio->inCorso() && $amministratore,
                'drive' => $passaggio->stato === 'preso_in_carico' && $utente->can('gestire_passaggio_consegne') && $passaggio->drive_id === null,
            ],
        ]);
    }

    public function lettera(Request $request, Passaggio $passaggio): RedirectResponse
    {
        $dati = $request->validate(['lettera' => ['nullable', 'string', 'max:20000']]);
        Passaggi::scriviLettera($request->user(), $passaggio, $dati['lettera'] ?? null);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Lettera di consegna salvata.');
    }

    public function segnaElemento(Request $request, Passaggio $passaggio, int $elemento): RedirectResponse
    {
        $dati = $request->validate(['stato' => ['required', 'string'], 'nota' => ['nullable', 'string', 'max:1000']]);
        Passaggi::segnaElemento($request->user(), $passaggio, $elemento, $dati['stato'], $dati['nota'] ?? null);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Elemento aggiornato.');
    }

    public function aggiungiElemento(Request $request, Passaggio $passaggio): RedirectResponse
    {
        $dati = $request->validate(['nome' => ['required', 'string', 'max:120']]);
        Passaggi::aggiungiElemento($request->user(), $passaggio, $dati['nome']);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Elemento aggiunto all’elenco.');
    }

    public function togliElemento(Request $request, Passaggio $passaggio, int $elemento): RedirectResponse
    {
        Passaggi::togliElemento($request->user(), $passaggio, $elemento);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Elemento tolto dall’elenco.');
    }

    /** La firma dell'uscente, o di un Amministratore al suo posto (`al_posto_dell_uscente`). Azione delicata: `password.confirm:riautentica` nella rotta. */
    public function consegna(Request $request, Passaggio $passaggio): RedirectResponse
    {
        Passaggi::consegna($request->user(), $passaggio, $request->boolean('al_posto_dell_uscente'));

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Consegna firmata.');
    }

    public function prendiInCarico(Request $request, Passaggio $passaggio): RedirectResponse
    {
        Passaggi::prendiInCarico($request->user(), $passaggio);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Presa in carico firmata: sei il tesoriere in carica.');
    }

    public function esito(Request $request, Passaggio $passaggio): RedirectResponse
    {
        $dati = $request->validate(['esito' => ['required', 'string'], 'scade_il' => ['nullable', 'date_format:Y-m-d']]);
        Passaggi::scegliEsito($request->user(), $passaggio, $dati['esito'], $dati['scade_il'] ?? null);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Scelta registrata: si applica con la presa in carico.');
    }

    public function aggiungiRiserva(Request $request, Passaggio $passaggio): RedirectResponse
    {
        $dati = $request->validate(['voce' => ['required', 'string', 'max:60'], 'testo' => ['required', 'string', 'max:2000']], ['testo.required' => 'Scrivi il motivo della riserva.']);
        Passaggi::aggiungiRiserva($request->user(), $passaggio, $dati['voce'], $dati['testo']);

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Riserva aggiunta.');
    }

    public function sciogliRiserva(Request $request, PassaggioRiserva $riserva): RedirectResponse
    {
        $dati = $request->validate(['nota' => ['nullable', 'string', 'max:2000']]);
        Passaggi::sciogliRiserva($request->user(), $riserva, $dati['nota'] ?? null);

        return redirect()->route('passaggio.mostra', $riserva->passaggio_id)->with('ok', 'Riserva sciolta.');
    }

    /** Il PDF dell'istantanea, rifatto dall'istantanea salvata: si scarica anche se il drive non c'era. */
    public function istantanea(Request $request, Passaggio $passaggio)
    {
        abort_unless($passaggio->stato === 'preso_in_carico' && Tesoreria::puoLeggere($request->user(), $passaggio), 404);
        RegistroAccesso::registra('esportazione_passaggio_pdf', $request, $request->user()); // contiene chi ha accesso: come ogni esportazione (glossario)

        return response(Avvisi::pdf($passaggio), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Avvisi::nomeFile($passaggio).'"']);
    }

    /** Riprova a caricare il PDF sul drive condiviso, se alla presa in carico non è riuscito. */
    public function caricaSuDrive(Passaggio $passaggio): RedirectResponse
    {
        abort_unless($passaggio->stato === 'preso_in_carico', 404);
        if ($passaggio->drive_id !== null) {
            return redirect()->route('passaggio.mostra', $passaggio)->with('avviso', 'Il PDF è già sul drive condiviso.');
        }

        return redirect()->route('passaggio.mostra', $passaggio)->with(...Avvisi::caricaPdf($passaggio)
            ? ['ok', 'PDF caricato sul drive condiviso.'] : ['avviso', 'Il PDF non è sul drive: l’errore è nello stato del sistema.']);
    }

    public function annulla(Request $request, Passaggio $passaggio): RedirectResponse
    {
        $dati = $request->validate(['motivo' => ['required', 'string', 'max:2000']], ['motivo.required' => 'Scrivi il motivo dell’annullamento.']);
        Passaggi::annulla($request->user(), $passaggio, trim($dati['motivo']));

        return redirect()->route('passaggio.mostra', $passaggio)->with('ok', 'Passaggio annullato.');
    }
}
