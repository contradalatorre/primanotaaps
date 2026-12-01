@extends('layouts.app')

@section('titolo', 'Dati personali')

@section('contenuto')
    <h1>Dati personali</h1>
    <p class="nota">L’anonimizzazione degli esercizi finiti da dieci anni e le richieste di accesso (GDPR). Il resto del trattamento (informativa, registro dei trattamenti, nomine) è una procedura dell’associazione.</p>

    <section aria-label="Anonimizzazione" id="anonimizzazione">
        <h2>Anonimizzazione</h2>
        <p class="nota">
            Tiene importi e classificazione, lascia la controparte al suo tipo («Socio», «Terzo»), maschera i nomi nelle descrizioni, cancella le note e toglie i nomi dal registro delle modifiche di quei movimenti.
            Non si può disfare. Le istantanee dei depositi non cambiano: non hanno nomi di persone. Un nome mai visto dal mascheratore, scritto senza una formula bancaria («DA», «A FAVORE DI»…), può restare in chiaro: ricontrolla prima le descrizioni dell’esercizio (un esercizio depositato, dopo, si corregge solo riaprendolo).
        </p>
        @forelse ($anni as $anno)
            <form method="POST" action="{{ route('anonimizzazione.conferma', $anno) }}" class="riga-assegnazione" onsubmit="return confirm('Anonimizzare l’esercizio {{ $anno }}? Non si può disfare.')">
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

    <section aria-label="Richieste di accesso" id="accesso">
        <h2>Richieste di accesso</h2>
        <p class="nota">
            Per rispondere a chi chiede i propri dati: cerca per nome della controparte (nella descrizione dei movimenti, in qualunque ordine, anche tra gli eliminati) ed esporta i suoi movimenti.
            L’esportazione ha i nomi e le note, va nel registro degli accessi e avvisa gli Amministratori. La richiesta in sé è una procedura dell’associazione: l’app non ha un modulo.
        </p>
        <form method="POST" action="{{ route('dati-personali.cerca') }}" class="modulo-in-riga">
            @csrf
            <label>Controparte
                <input type="search" name="q" value="{{ $q }}" minlength="2" maxlength="100" required>
            </label>
            <button type="submit" class="bottone">Cerca</button>
        </form>
        @error('q') <p class="errore" role="alert">{{ $message }}</p> @enderror

        @if ($risultati !== null)
            @if ($risultati->isEmpty())
                <p class="vuoto">Nessun movimento per «{{ $q }}».</p>
            @else
                <p>{{ $totale }} {{ $totale === 1 ? 'movimento' : 'movimenti' }} per «{{ $q }}».</p>
                <form method="POST" action="{{ route('dati-personali.csv') }}">
                    @csrf
                    <input type="hidden" name="q" value="{{ $q }}">
                    <button type="submit" class="bottone">Esporta (CSV)</button>
                </form>
                <p class="nota">La ricerca è per parole nella descrizione e può trovare omonimi: ricontrolla a mano il CSV prima di consegnarlo.</p>
                <div class="tabella-scorrevole">
                    <table class="tabella">
                        <thead>
                            <tr><th scope="col">Data</th><th scope="col">Conto</th><th scope="col">Descrizione</th><th scope="col">Importo</th><th scope="col">La controparte è</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($risultati as $m)
                                <tr>
                                    <td>{{ $m->data->format('d/m/Y') }}</td>
                                    <td>{{ $m->conto->nome }}</td>
                                    <td>{{ $m->descrizione }} @if ($m->trashed()) <span class="etichetta">eliminato</span> @endif</td>
                                    <td>{{ $m->verso === 'uscita' ? '−' : '' }}{{ \App\Euro::formatta($m->importo) }} €</td>
                                    <td>{{ \App\Models\Movimento::TIPI_CONTROPARTE[$m->tipo_controparte] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($totale > $risultati->count()) <p class="nota">Qui i primi {{ $risultati->count() }}: l’esportazione li ha tutti.</p> @endif
            @endif
        @endif
    </section>
@endsection
