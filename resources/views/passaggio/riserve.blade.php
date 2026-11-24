{{-- Le riserve (#70, #28): legate a una voce della pagina, aperte finché il nuovo tesoriere non le scioglie, con data e nota. `$riserve` da `Pagina::situazione`. --}}
<section aria-label="Riserve" id="riserve">
    <h2>Riserve <span class="nota">{{ collect($riserve)->whereNull('sciolta_il')->count() }} aperte</span></h2>
    <ul class="schede">
        @forelse ($riserve as $riserva)
            <li class="scheda" id="riserva-{{ $riserva['id'] }}">
                <p>
                    <strong>{{ \App\Consegne\Passaggi::etichettaVoce($riserva['voce'], $passaggio) }}</strong>
                    @if ($riserva['automatica']) <span class="etichetta">automatica</span> @endif
                    @if ($riserva['sciolta_il']) <span class="etichetta">sciolta il {{ \Illuminate\Support\Carbon::parse($riserva['sciolta_il'])->format('d/m/Y') }}</span> @else <span class="etichetta">aperta</span> @endif
                </p>
                <p class="testo-nota">{{ $riserva['testo'] }}</p>
                <p class="nota">Di {{ $riserva['da'] }}@if ($riserva['nota_scioglimento']). Nota allo scioglimento: {{ $riserva['nota_scioglimento'] }}@endif</p>
                @if ($azioni['scioglie'] && ! $riserva['sciolta_il'])
                    <form method="POST" action="{{ route('passaggio.riserva.scioglie', $riserva['id']) }}" class="modulo-in-riga">
                        @csrf
                        <label>Nota <input type="text" name="nota" maxlength="2000"></label>
                        <button type="submit" class="bottone-piccolo">Sciogli la riserva</button>
                    </form>
                @endif
            </li>
        @empty
            <li class="vuoto">Nessuna riserva.</li>
        @endforelse
    </ul>
    @if ($voci !== [])
        <form method="POST" action="{{ route('passaggio.riserva.aggiungi', $passaggio) }}" class="modulo modulo-stretto">
            @csrf
            <label>Voce della pagina
                <select name="voce" required>
                    @foreach ($voci as $valore => $etichetta) <option value="{{ $valore }}">{{ $etichetta }}</option> @endforeach
                </select>
            </label>
            <label>Riserva, con il motivo <textarea name="testo" rows="2" maxlength="2000" required></textarea></label>
            <button type="submit" class="bottone">Aggiungi la riserva</button>
        </form>
    @endif
</section>
