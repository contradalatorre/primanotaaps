@extends('layouts.app')

@section('titolo', 'Passaggio di consegne')

@section('contenuto')
    <h1>Passaggio di consegne</h1>

    <section aria-label="Tesoriere in carica" id="tesoriere-in-carica">
        <h2>Tesoriere in carica</h2>
        @if ($inCarica)
            <p><strong>{{ $inCarica->utente->name }}</strong>, dal {{ $inCarica->dal->format('d/m/Y') }}. Compare come «predisposto da» nel piè di pagina dei prospetti in PDF.</p>
        @else
            <p class="vuoto">Nessun tesoriere in carica.</p>
            @can('gestire_passaggio_consegne')
                <p class="nota">Lo indichi una volta sola, al primo avvio. Poi la tesoreria cambia mano solo con un passaggio di consegne.</p>
                <form method="POST" action="{{ route('tesoriere.indica') }}" class="modulo modulo-stretto">
                    @csrf
                    <label>Tesoriere in carica
                        <select name="user_id" required>
                            <option value="">Scegli una persona</option>
                            @foreach ($candidati as $persona)
                                <option value="{{ $persona->id }}" @selected(old('user_id') == $persona->id)>{{ $persona->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('user_id') <p class="errore" role="alert">{{ $message }}</p> @enderror
                    <button type="submit" class="bottone">Indica il tesoriere in carica</button>
                </form>
            @endcan
        @endif
    </section>

    @if ($inCarica)
        <section aria-label="Passaggi" id="passaggi">
            <h2>Passaggi di consegne</h2>
            @can('gestire_passaggio_consegne')
                @unless ($passaggi->contains(fn ($p) => $p->inCorso()))
                    <form method="POST" action="{{ route('passaggio.avvia') }}" class="modulo modulo-stretto">
                        @csrf
                        <p class="nota">Lo avvia un Amministratore diverso dal nuovo tesoriere, in qualunque data. L’uscente è il tesoriere in carica.</p>
                        <label>Nuovo tesoriere
                            <select name="nuovo_id" required>
                                <option value="">Scegli una persona</option>
                                @foreach ($candidati as $persona)
                                    <option value="{{ $persona->id }}" @selected(old('nuovo_id') == $persona->id)>{{ $persona->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        @error('nuovo_id') <p class="errore" role="alert">{{ $message }}</p> @enderror
                        <button type="submit" class="bottone">Avvia il passaggio di consegne</button>
                    </form>
                @endunless
            @endcan
            <ul class="schede">
                @forelse ($passaggi as $passaggio)
                    <li class="scheda">
                        <p>
                            <a href="{{ route('passaggio.mostra', $passaggio) }}" class="link">{{ $passaggio->uscente->name }} → {{ $passaggio->nuovo->name }}</a>
                            <span class="etichetta">{{ $passaggio->etichettaStato() }}</span>
                            <span class="nota">avviato il {{ $passaggio->avviato_il->format('d/m/Y') }}</span>
                        </p>
                    </li>
                @empty
                    <li class="vuoto">Nessun passaggio finora.</li>
                @endforelse
            </ul>
        </section>
    @endif
@endsection
