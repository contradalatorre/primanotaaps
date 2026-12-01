{{-- Il suggerimento dell'AI su un movimento (#66): il pulsante, o l'errore dell'ultimo tentativo con «Riprova». Per i movimenti da classificare. --}}
@can('chiedere_suggerimenti_ai')
    @if ($movimento->stato === 'da_classificare' && \App\SuggerimentiAi::candidati(collect([$movimento]))->isNotEmpty())
        <form method="POST" action="{{ route('movimenti.ai', $movimento) }}" class="ai-movimento">
            @csrf
            @if (isset($movimento->proposta_ai['errore']))
                <p class="avviso" role="status">Suggerimento dell’AI non riuscito: {{ $movimento->proposta_ai['errore'] }} Classifica tu, oppure riprova.</p>
            @endif
            <button type="submit" class="bottone-piccolo">{{ isset($movimento->proposta_ai['errore']) ? 'Riprova' : 'Chiedi un suggerimento all’AI' }}</button>
            <span class="nota">Costo stimato {{ \App\Euro::formatta(\App\SuggerimentiAi::stima(collect([$movimento]))) }} €.</span>
        </form>
    @endif
@endcan
