{{-- Una nota dell'esercizio (#67): il testo del parere con autore e data, e i dati di partenza (mascherati) da aprire. Non si modifica: si archivia. Vuole $nota. --}}
<article class="nota-esercizio" data-merlo="nota-esercizio">
    <p class="nota">Parere dell’AI del {{ $nota->created_at->format('d/m/Y H:i') }}, chiesto da {{ $nota->autore->name }}@if ($nota->archiviata()) · archiviata il {{ $nota->archiviata_il->format('d/m/Y') }} da {{ $nota->archiviataDa->name }}@endif</p>
    <div style="white-space: pre-line">{{ $nota->testo }}</div>
    <details>
        <summary>Dati di partenza (quello che è stato mandato all’AI, mascherato)</summary>
        <pre>{{ json_encode($nota->dati_partenza, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
    </details>
    @can('chiedere_suggerimenti_ai')
        @unless ($nota->archiviata())
            <form method="POST" action="{{ route('note-esercizio.archivia', $nota) }}">
                @csrf
                <button type="submit" class="bottone-piccolo">Archivia</button>
            </form>
        @endunless
    @endcan
</article>
