{{-- La pagina del passaggio (#70, #28) da `Pagina::completa`: dal vivo finché il passaggio è in corso, dall'istantanea dopo la presa in carico. Solo lettura: i moduli stanno in `mostra`. --}}
@php
    $data = fn (?string $d, string $formato = 'd/m/Y') => $d === null ? '–' : \Illuminate\Support\Carbon::parse($d)->format($formato);
    $euro = fn (int $c) => \App\Euro::formatta($c).' €';
@endphp

<section aria-label="Stato degli esercizi" id="esercizi">
    <h2>Stato degli esercizi</h2>
    <p class="nota">Gli esercizi aperti o non ancora approvati passano al nuovo tesoriere, che li porta all’approvazione.</p>
    <ul class="schede">
        @forelse ($p['esercizi'] as $esercizio)
            <li class="scheda">
                <p><strong>Esercizio {{ $esercizio['anno'] }}</strong>: {{ $esercizio['stato'] }}, {{ $esercizio['non_confermati'] }} movimenti da confermare.</p>
                @foreach ($esercizio['confermati'] as $c)
                    <p class="nota">{{ $c['persona'] }} ha confermato {{ $c['movimenti'] }} movimenti dal {{ $data($c['dal']) }} al {{ $data($c['al']) }}.</p>
                @endforeach
            </li>
        @empty
            <li class="vuoto">Nessun movimento registrato.</li>
        @endforelse
    </ul>
</section>

<section aria-label="Conti" id="conti-consegna">
    <h2>Conti: riconciliazione ed estratti</h2>
    <div class="tabella-scorrevole">
        <table class="tabella">
            <thead><tr><th scope="col">Conto</th><th scope="col">Riconciliato fino al</th><th scope="col">Ultimo estratto importato</th></tr></thead>
            <tbody>
                @foreach ($p['conti'] as $conto)
                    <tr>
                        <th scope="row">{{ $conto['nome'] }}</th>
                        <td>{{ $data($conto['riconciliato_fino_al']) }}</td>
                        <td>
                            @if ($conto['tipo'] === 'cassa')
                                <span class="nota">cassa contanti, senza estratti</span>
                            @else
                                fino al {{ $data($conto['ultimo_estratto_al']) }}
                                @if ($conto['estratto_vecchio'])
                                    <span class="avviso" role="status">Attenzione: {{ $conto['ultimo_estratto_al'] ? 'l’ultimo estratto ha più di '.\App\Consegne\Pagina::GIORNI_ESTRATTO.' giorni' : 'nessun estratto importato' }}. Non blocca la firma.</span>
                                @endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<section aria-label="Dubbi e movimenti non confermati" id="dubbi">
    <h2>Dubbi e movimenti non confermati</h2>
    <p>{{ $p['dubbi']['in_dubbio'] }} movimenti in dubbio, {{ $p['dubbi']['da_confermare'] }} non ancora confermati, {{ $p['menzioni_aperte'] }} menzioni ancora da vedere.</p>
</section>

<section aria-label="Backup" id="backup-consegna">
    <h2>Ultimo backup</h2>
    @if ($p['backup'])
        <p>{{ $data($p['backup']['il'], 'd/m/Y H:i') }} ({{ $p['backup']['tipo'] }}), sul drive condiviso come <code>{{ $p['backup']['file'] }}</code>.</p>
    @else
        <p class="vuoto">Nessun backup riuscito finora.</p>
    @endif
</section>

<section aria-label="Chi ha accesso" id="accessi">
    <h2>Chi ha accesso</h2>
    <div class="tabella-scorrevole">
        <table class="tabella">
            <thead><tr><th scope="col">Persona</th><th scope="col">Ruolo</th><th scope="col">Ambito</th><th scope="col">Scade il</th></tr></thead>
            <tbody>
                @foreach ($p['accessi'] as $accesso)
                    <tr><th scope="row">{{ $accesso['persona'] }}</th><td>{{ $accesso['ruolo'] }}</td><td>{{ $accesso['ambito'] }}</td><td>{{ $accesso['scade_il'] ? $data($accesso['scade_il']) : '—' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<section aria-label="Regole, manuale e preventivi" id="ereditato">
    <h2>Regole, manuale e preventivi ereditati</h2>
    <p>{{ $p['ereditato']['regole'] }} regole, {{ $p['ereditato']['sezioni_manuale'] }} sezioni del manuale di classificazione, preventivi dell’esercizio {{ $p['ereditato']['esercizio_preventivi'] }} per {{ $p['ereditato']['iniziative_con_preventivo'] }} iniziative.</p>
    @foreach (['ultime_modifiche_regole' => 'Ultime modifiche alle regole', 'ultime_modifiche_manuale' => 'Ultime modifiche al manuale'] as $chiave => $titolo)
        @if ($p['ereditato'][$chiave])
            <p class="nota">{{ $titolo }}: {{ collect($p['ereditato'][$chiave])->map(fn ($m) => $m['persona'].', '.$data($m['il']).' ('.$m['azione'].')')->join('; ') }}.</p>
        @endif
    @endforeach
    <p class="nota">Rivederli non è un obbligo per firmare.</p>
</section>

<section aria-label="Percorso Tesoriere" id="onboarding-consegna">
    <h2>I timbri del nuovo tesoriere</h2>
    <p>{{ $p['onboarding']['timbri'] }} timbri.
        @if ($p['onboarding']['mancanti'])
            Mancano le missioni del percorso Tesoriere: {{ implode(', ', $p['onboarding']['mancanti']) }}. Si possono fare dal menu Impara; non sono obbligatorie per firmare.
        @endif
    </p>
</section>
