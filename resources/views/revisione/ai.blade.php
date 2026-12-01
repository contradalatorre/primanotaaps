{{-- Dopo un import: quanti movimenti sono senza proposta e quanto costerebbe chiedere all'AI (#66). L'AI si chiama solo se chi legge conferma. --}}
@can('chiedere_suggerimenti_ai')
    @php($senzaProposta = $revisione->senzaProposta())
    @if ($senzaProposta->isNotEmpty())
        <section class="scheda" aria-labelledby="chiedi-ai" data-merlo="chiedi-ai">
            <h2 id="chiedi-ai">Suggerimenti dell’AI</h2>
            <form method="POST" action="{{ route('import.ai', $import) }}">
                @csrf
                <p>
                    {{ $senzaProposta->count() }} {{ $senzaProposta->count() === 1 ? 'movimento senza proposta' : 'movimenti senza proposta' }}: chiedere un suggerimento all’AI?
                    Costo stimato {{ \App\Euro::formatta(\App\SuggerimentiAi::stima($senzaProposta)) }} €@if ($senzaProposta->count() > \App\SuggerimentiAi::MASSIMO) (per i primi {{ \App\SuggerimentiAi::MASSIMO }}; poi si chiede ancora)@endif.
                    <button type="submit" class="bottone-piccolo">Chiedi all’AI</button>
                </p>
                <p class="nota">Ogni proposta si conferma una per una. Senza AI, o se la chiamata non riesce, regole, storico e revisione funzionano lo stesso.</p>
            </form>
        </section>
    @endif
@endcan
