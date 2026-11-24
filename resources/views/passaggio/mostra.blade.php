@extends('layouts.app')

@section('titolo', 'Passaggio di consegne')

@section('contenuto')
    <p><a href="{{ route('passaggio') }}" class="link">← Passaggio di consegne</a></p>
    <h1>Passaggio di consegne: {{ $passaggio->uscente->name }} → {{ $passaggio->nuovo->name }}</h1>
    <p>
        Stato: <strong>{{ $passaggio->etichettaStato() }}</strong>.
        Avviato il {{ $passaggio->avviato_il->format('d/m/Y') }} da {{ $passaggio->avviatoDa->name }}.
        @if ($passaggio->senza_uscente)
            <strong>Consegna senza il tesoriere uscente</strong>: l’ha firmata un Amministratore al suo posto, e le parti che toccavano all’uscente sono riserve automatiche.
        @endif
        @if ($passaggio->stato === 'annullato')
            Annullato il {{ $passaggio->annullato_il->format('d/m/Y') }}: {{ $passaggio->motivo_annullamento }}
        @endif
    </p>
    @if ($passaggio->esito_uscente)
        <p>Per l’uscente alla presa in carico: <strong>{{ \App\Consegne\Passaggi::ESITI_USCENTE[$passaggio->esito_uscente] }}</strong>@if ($passaggio->uscente_scade_il) fino al {{ $passaggio->uscente_scade_il->format('d/m/Y') }}@endif.</p>
    @endif
    @foreach (['stato', 'esito', 'conta', 'scade_il', 'riserva', 'voce', 'testo'] as $campo)
        @error($campo) <p class="errore" role="alert">{{ $message }}</p> @enderror
    @endforeach

    @if ($passaggio->stato === 'preso_in_carico')
        <section aria-label="Istantanea" id="istantanea">
            <h2>Istantanea</h2>
            <p>La pagina qui sotto è com’era alla presa in carico, il {{ $passaggio->preso_in_carico_il->format('d/m/Y H:i') }}; gli elementi esterni e le riserve sono quelli di oggi.
                <a href="{{ route('passaggio.istantanea', $passaggio) }}" class="link">Scarica il PDF</a>
                @if ($passaggio->drive_id) · salvato anche sul drive condiviso. @else · <span class="avviso" role="status">non è ancora sul drive condiviso.</span> @endif
            </p>
            @if ($azioni['drive'])
                <form method="POST" action="{{ route('passaggio.drive', $passaggio) }}">
                    @csrf
                    <button type="submit" class="bottone-piccolo">Riprova a caricare il PDF sul drive</button>
                </form>
            @endif
        </section>
    @endif

    @if ($p)
        @include('passaggio.pagina', ['p' => $p])
        @include('passaggio.parti', ['p' => $p])
        @include('passaggio.riserve', ['riserve' => $p['riserve']])
    @endif

    @if ($azioni['esito'])
        <section aria-label="Cosa ne è dell’uscente" id="esito">
            <h2>Cosa ne è di {{ $passaggio->uscente->name }} dopo il passaggio</h2>
            <p class="nota">Lo sceglie un Amministratore e si applica alla presa in carico, che senza questa scelta non si firma.</p>
            <form method="POST" action="{{ route('passaggio.esito', $passaggio) }}" class="modulo modulo-stretto">
                @csrf
                @foreach (\App\Consegne\Passaggi::ESITI_USCENTE as $valore => $etichetta)
                    <label class="spunta"><input type="radio" name="esito" value="{{ $valore }}" @checked(old('esito', $passaggio->esito_uscente) === $valore) required> <span>{{ $etichetta }}</span></label>
                @endforeach
                <label>Se resta Tesoriere, fino al <input type="date" name="scade_il" value="{{ old('scade_il', $passaggio->uscente_scade_il?->toDateString() ?? today()->addDays(\App\Consegne\Passaggi::GIORNI_AFFIANCAMENTO)->toDateString()) }}"></label>
                <button type="submit" class="bottone">Salva la scelta</button>
            </form>
        </section>
    @endif

    @if ($azioni['consegna'] || $azioni['consegna_al_posto'])
        <section aria-label="Firma della consegna" id="firma-consegna">
            <h2>Firma la consegna</h2>
            <form method="POST" action="{{ route('passaggio.consegna', $passaggio) }}" class="modulo modulo-stretto">
                @csrf
                @if ($azioni['consegna'])
                    <p>Firmando dichiari: «ho consegnato quanto descritto». Per ogni cassa aperta serve la conta di cassa congiunta, o una riserva con il motivo. Se l’ultimo accesso Google ha più di un’ora ti verrà chiesto di rifarlo.</p>
                    <button type="submit" class="bottone">Firma la consegna</button>
                @else
                    <p>Se {{ $passaggio->uscente->name }} non c’è più o non collabora puoi firmare al suo posto: le parti che toccavano a lui (conte di cassa, elementi esterni ancora in sospeso, lettera) diventano riserve automatiche.</p>
                    <label class="spunta"><input type="checkbox" name="al_posto_dell_uscente" value="1" required> <span>Firmo al posto del tesoriere uscente</span></label>
                    <button type="submit" class="bottone">Firma al suo posto</button>
                @endif
            </form>
        </section>
    @endif

    @if ($azioni['presa'])
        <section aria-label="Presa in carico" id="presa-in-carico">
            <h2>Firma la presa in carico</h2>
            <p>Dopo la firma sei il tesoriere in carica. Le riserve che hai scritto restano aperte finché non le sciogli. Se l’ultimo accesso Google ha più di un’ora ti verrà chiesto di rifarlo.</p>
            @if ($passaggio->esito_uscente === null)
                <p class="avviso" role="status">Prima un Amministratore deve scegliere cosa ne è di {{ $passaggio->uscente->name }}.</p>
            @endif
            <form method="POST" action="{{ route('passaggio.presa', $passaggio) }}">
                @csrf
                <button type="submit" class="bottone">Firma la presa in carico</button>
            </form>
        </section>
    @endif

    @can('gestire_passaggio_consegne')
        @if ($passaggio->inCorso())
            <section aria-label="Annullamento" id="annullamento">
                <h2>Annulla il passaggio</h2>
                <form method="POST" action="{{ route('passaggio.annulla', $passaggio) }}" class="modulo modulo-stretto">
                    @csrf
                    <label>Motivo <textarea name="motivo" rows="2" maxlength="2000" required>{{ old('motivo') }}</textarea></label>
                    @error('motivo') <p class="errore" role="alert">{{ $message }}</p> @enderror
                    <button type="submit" class="bottone">Annulla il passaggio</button>
                </form>
            </section>
        @endif
    @endcan
@endsection
