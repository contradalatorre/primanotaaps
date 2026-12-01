@extends('layouts.app')

@section('titolo', 'Dati personali')

@section('contenuto')
    <h1>Dati personali</h1>
    <p class="nota">L’anonimizzazione degli esercizi finiti da dieci anni e le richieste di accesso (GDPR). Il resto del trattamento (informativa, registro dei trattamenti, nomine) è una procedura dell’associazione.</p>

    <section aria-label="Anonimizzazione" id="anonimizzazione">
        <h2>Anonimizzazione</h2>
        <p class="nota">
            Tiene importi e classificazione, lascia la controparte al suo tipo («Socio», «Terzo»), maschera i nomi nelle descrizioni, cancella le note e toglie i nomi dal registro delle modifiche di quei movimenti.
            Non si può disfare. Le istantanee dei depositi non cambiano: non hanno nomi di persone. Un nome mai visto dal mascheratore, scritto senza una formula bancaria («DA», «A FAVORE DI»…), può restare in chiaro: ricontrolla le descrizioni dopo.
        </p>
        @forelse ($anni as $anno)
            <form method="POST" action="{{ route('anonimizzazione.conferma', $anno) }}" class="riga-assegnazione">
                @csrf
                <span><strong>Esercizio {{ $anno }}</strong> · {{ $movimenti[$anno] }} movimenti</span>
                <button type="submit" class="bottone">Anonimizza l’esercizio {{ $anno }}</button>
            </form>
        @empty
            <p class="vuoto">Nessun esercizio da anonimizzare: i più vecchi non sono ancora finiti da dieci anni.</p>
        @endforelse

        @if ($fatti->isNotEmpty())
            <h3>Già anonimizzati</h3>
            <ul>
                @foreach ($fatti as $riga)
                    <li>Esercizio {{ $riga->esercizio }}: il {{ $riga->anonimizzato_il->format('d/m/Y') }}@if ($riga->anonimizzatoDa) da {{ $riga->anonimizzatoDa->name }}@endif</li>
                @endforeach
            </ul>
        @endif
    </section>
@endsection
