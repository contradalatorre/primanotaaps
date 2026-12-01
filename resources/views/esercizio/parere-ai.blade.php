{{-- Il parere dell'AI sui test (#67): il pulsante, se un test è vicino alla soglia o non rispettato, e le note dell'esercizio. Vuole $anno e $parere (impedimento, note); con $depositato niente pulsante per chiedere (archiviare una nota resta possibile: non tocca i dati depositati). --}}
@php($depositato ??= false)
<section data-merlo="parere-ai" id="parere-ai">
    <h2>Parere dell’AI sui test</h2>
    <p class="nota">Su richiesta, quando un test è vicino alla soglia o non rispettato. All’AI vanno i valori dei test, i totali, le forzature e i movimenti dubbi o di importo maggiore, mascherati (nomi e dati personali tolti), e degli altri esercizi solo i totali. Gli scenari sulle scelte da confermare con il commercialista li calcola l’app; l’AI li commenta e ordina i rischi. <strong>Non applica nulla</strong>: ogni riclassificazione passa dalla conferma di una persona.</p>

    @can('chiedere_suggerimenti_ai')
        @if (! $depositato && $parere['impedimento'] === null)
            <form method="POST" action="{{ route('parere-ai', $anno) }}" data-merlo="parere-ai-chiedi">
                @csrf
                <button type="submit" class="bottone">Chiedi un parere all’AI</button>
                <span class="nota">Costo stimato al massimo {{ \App\Euro::formatta(\App\Esercizio\ParereAi::stima()) }} €, dentro il tetto di spesa mensile. La risposta si salva qui sotto come nota dell’esercizio.</span>
            </form>
        @elseif (! $depositato)
            <p class="nota" data-merlo="parere-ai-impedimento">{{ $parere['impedimento'] }}</p>
        @endif
    @endcan

    @php($aperte = $parere['note']->reject->archiviata())
    @php($archiviate = $parere['note']->filter->archiviata())
    @forelse ($aperte as $nota)
        @include('esercizio.nota-esercizio', ['nota' => $nota])
    @empty
        <p class="nota">Nessuna nota dell’esercizio.</p>
    @endforelse

    @if ($archiviate->isNotEmpty())
        <details data-merlo="parere-ai-archiviate">
            <summary>Note archiviate ({{ $archiviate->count() }})</summary>
            @foreach ($archiviate as $nota)
                @include('esercizio.nota-esercizio', ['nota' => $nota])
            @endforeach
        </details>
    @endif
</section>
