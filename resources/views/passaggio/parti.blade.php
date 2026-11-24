{{-- Le parti del passaggio (#70, #28) che sono dell'uscente e del nuovo: casse, lettera, elementi esterni. `$p` da `Pagina::completa` o dall'istantanea; `$azioni` dice cosa si può fare adesso (mai nell'istantanea). --}}
@php
    $data = fn (?string $d, string $formato = 'd/m/Y') => $d === null ? '–' : \Illuminate\Support\Carbon::parse($d)->format($formato);
    $euro = fn (int $c) => \App\Euro::formatta($c).' €';
@endphp

{{-- Le casse contanti: la conta congiunta è obbligatoria per ogni cassa aperta, salvo una riserva motivata (#28). --}}
<section aria-label="Conta di cassa congiunta" id="casse">
    <h2>Conta di cassa congiunta</h2>
    @php($casse = collect($p['conti'])->where('tipo', 'cassa'))
    @forelse ($casse as $cassa)
        <p>
            <strong>{{ $cassa['nome'] }}</strong>: saldo dell’app {{ $euro($cassa['saldo']) }}.
            @if ($cassa['conta'])
                Contata il {{ $data($cassa['conta']['data']) }} da {{ $cassa['conta']['da'] }} e {{ $cassa['conta']['con'] }}: {{ $euro($cassa['conta']['contanti']) }}
                @if ($cassa['conta']['differenza'] !== 0) (differenza {{ $euro($cassa['conta']['differenza']) }}) @endif
                @unless ($cassa['conta']['quadra']) <span class="avviso" role="status">Oggi la conta non concorda più con il saldo dell’app.</span> @endunless
            @else
                <span class="avviso" role="status">Nessuna conta congiunta di questo passaggio.</span>
                @if (! empty($azioni['conta']))
                    <a href="{{ route('conti.conte', $cassa['id']) }}" class="link">Fai la conta insieme al nuovo tesoriere</a>
                @endif
            @endif
        </p>
    @empty
        <p class="vuoto">Nessuna cassa contanti aperta.</p>
    @endforelse
</section>

<section aria-label="Lettera di consegna" id="lettera">
    <h2>Lettera di consegna</h2>
    @if (! empty($azioni['lettera']))
        <form method="POST" action="{{ route('passaggio.lettera', $passaggio) }}" class="modulo">
            @csrf
            @method('PUT')
            <label>Per chi arriva dopo: perché esistono le regole, cosa tenere d’occhio
                <textarea name="lettera" rows="8" maxlength="20000">{{ old('lettera', $p['lettera']) }}</textarea>
            </label>
            @error('lettera') <p class="errore" role="alert">{{ $message }}</p> @enderror
            <button type="submit" class="bottone">Salva la lettera</button>
        </form>
    @elseif ($p['lettera'])
        <p class="testo-nota">{{ $p['lettera'] }}</p>
    @else
        <p class="vuoto">Nessuna lettera di consegna.</p>
    @endif
</section>

<section aria-label="Elementi esterni" id="elementi">
    <h2>Elementi esterni</h2>
    <p class="avviso" role="note">Qui non si scrivono mai password, codici o PIN: l’app registra solo se l’elemento è passato, non serve o è in sospeso. Lo scopo principale è togliere gli accessi al tesoriere uscente.</p>
    <ul class="schede">
        @foreach ($p['elementi'] as $elemento)
            <li class="scheda" id="elemento-{{ $elemento['id'] }}">
                <p><strong>{{ $elemento['nome'] }}</strong>: {{ \App\Models\Passaggio::STATI_ELEMENTO[$elemento['stato']] }}
                    @if ($elemento['segnato_da']) <span class="nota">(segnato da {{ $elemento['segnato_da'] }} il {{ $data($elemento['segnato_il']) }})</span> @endif
                </p>
                @if ($elemento['nota']) <p class="testo-nota">{{ $elemento['nota'] }}</p> @endif
                @if (! empty($azioni['segna']))
                    <form method="POST" action="{{ route('passaggio.elemento.segna', [$passaggio, $elemento['id']]) }}" class="modulo-in-riga">
                        @csrf
                        @method('PUT')
                        <label>Stato
                            <select name="stato">
                                @foreach (\App\Models\Passaggio::STATI_ELEMENTO as $valore => $etichetta)
                                    <option value="{{ $valore }}" @selected($elemento['stato'] === $valore)>{{ $etichetta }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Nota <input type="text" name="nota" maxlength="1000" value="{{ $elemento['nota'] }}"></label>
                        <button type="submit" class="bottone-piccolo">Salva</button>
                    </form>
                @endif
                @if (! empty($azioni['elenco']))
                    <form method="POST" action="{{ route('passaggio.elemento.togli', [$passaggio, $elemento['id']]) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="bottone-piccolo">Togli dall’elenco</button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
    @if (! empty($azioni['elenco']))
        <form method="POST" action="{{ route('passaggio.elemento.aggiungi', $passaggio) }}" class="modulo-in-riga">
            @csrf
            <label>Nuovo elemento <input type="text" name="nome" maxlength="120" required></label>
            <button type="submit" class="bottone-piccolo">Aggiungi</button>
        </form>
    @endif
    @error('elemento') <p class="errore" role="alert">{{ $message }}</p> @enderror
</section>
