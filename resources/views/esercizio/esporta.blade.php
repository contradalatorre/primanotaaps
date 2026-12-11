{{-- Le esportazioni di un prospetto (#58). `$quale`: «modello-d» o «rendiconto». Il prospetto scaricato è quello che si vede, con la stessa scelta sulle proposte (non la vista `per=voce`: il file è sempre per area). Il foglio Dettaglio c'è solo nell'XLSX del Modello D. --}}
@php($query = $proposte ? ['proposte' => 1] : [])
<p class="nota" data-merlo="esporta-{{ $quale }}">
    Scarica:
    <a href="{{ route('esporta.'.$quale, ['anno' => $anno, 'formato' => 'pdf'] + $query) }}" class="link">PDF</a> ·
    <a href="{{ route('esporta.'.$quale, ['anno' => $anno, 'formato' => 'xlsx'] + $query) }}" class="link">XLSX{{ $quale === 'modello-d' ? ' con il foglio Dettaglio' : '' }}</a> ·
    <a href="{{ route('esporta.elenco', ['anno' => $anno, 'tipo' => 'imputazioni'] + $query) }}" class="link">CSV delle imputazioni</a> ·
    <a href="{{ route('esporta.elenco', ['anno' => $anno, 'tipo' => 'movimenti']) }}" class="link">CSV dei movimenti</a>
    @if (auth()->user()->scrive())
        <br>Senza nomi, da dare a chi li chiede (soci, commercialista):
        @if ($quale === 'modello-d')
            <a href="{{ route('esporta.modello-d', ['anno' => $anno, 'formato' => 'xlsx', 'senza_nomi' => 1] + $query) }}" class="link">XLSX con il foglio Dettaglio</a> ·
        @endif
        <a href="{{ route('esporta.elenco', ['anno' => $anno, 'tipo' => 'imputazioni', 'senza_nomi' => 1] + $query) }}" class="link">CSV delle imputazioni</a> ·
        <a href="{{ route('esporta.elenco', ['anno' => $anno, 'tipo' => 'movimenti', 'senza_nomi' => 1]) }}" class="link">CSV dei movimenti</a>
    @endif
</p>
