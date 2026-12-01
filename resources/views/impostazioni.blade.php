@extends('layouts.app')

@section('titolo', 'Impostazioni dell’associazione')

@section('contenuto')
    <h1>Impostazioni dell’associazione</h1>
    <p class="nota">Valgono da un esercizio in poi: una modifica «dal {{ $anno }}» non cambia il Modello D degli esercizi precedenti. Compaiono nell’intestazione dei prospetti.</p>

    <form method="POST" action="{{ route('impostazioni.salva') }}" class="modulo modulo-stretto" data-merlo="impostazioni-modulo">
        @csrf
        @method('PUT')
        @php($attuale = $righe->first(fn ($r) => $r->dal_esercizio <= $anno))
        <label>Valide dall’esercizio <input type="number" name="dal_esercizio" min="2020" max="2100" value="{{ old('dal_esercizio', $anno) }}" required></label>
        <label>Denominazione <input type="text" name="denominazione" maxlength="255" value="{{ old('denominazione', $attuale?->denominazione) }}" required></label>
        <label>Codice fiscale <input type="text" name="codice_fiscale" maxlength="16" value="{{ old('codice_fiscale', $attuale?->codice_fiscale) }}"></label>
        <label>Numero RUNTS <input type="text" name="numero_runts" maxlength="255" value="{{ old('numero_runts', $attuale?->numero_runts) }}"></label>
        <label class="spunta"><input type="checkbox" name="affiliazione_rete" value="1" @checked(old('affiliazione_rete', $attuale?->affiliazione_rete))> <span>Affiliata a una rete nazionale con finalità assistenziali riconosciute (art. 85 c. 4 CTS)</span></label>
        <label>Un test è «vicino alla soglia» oltre il (% del limite) <input type="number" name="soglia_vicino" min="1" max="99" value="{{ old('soglia_vicino', $attuale?->soglia_vicino ?? \App\Esercizio\Verifiche::SOGLIA_VICINO_DI_PARTENZA) }}"></label>
        <fieldset>
            <legend>Suggerimenti dell’AI</legend>
            <label class="spunta"><input type="checkbox" name="ai_automatico" value="1" @checked(old('ai_automatico', $attuale?->ai_automatico))> <span>Chiedi i suggerimenti all’AI da sola dopo ogni import (spenta di serie: di solito si chiede dalla revisione, dopo aver letto il costo)</span></label>
            <label>Tetto di spesa mensile (€) <input type="text" inputmode="decimal" name="ai_tetto_mensile" value="{{ old('ai_tetto_mensile', \App\Euro::formatta($attuale?->ai_tetto_mensile ?? \App\SuggerimentiAi::tetto())) }}"></label>
            @error('ai_tetto_mensile') <p class="avviso" role="alert">{{ $message }}</p> @enderror
            <p class="nota">Speso questo mese: {{ \App\Euro::formatta(\App\SuggerimentiAi::spesoNelMese()) }} €. Raggiunto il tetto, l’AI non si chiama più fino al mese dopo; regole, storico e revisione continuano a funzionare.</p>
        </fieldset>
        <button type="submit" class="bottone">Salva</button>
    </form>

    <h2>Impostazioni in vigore</h2>
    <ul class="schede">
        @foreach ($righe as $riga)
            <li class="scheda">
                <strong>Dal {{ $riga->dal_esercizio }}</strong>
                <dl class="dati">
                    <div><dt>Denominazione</dt><dd>{{ $riga->denominazione }}</dd></div>
                    <div><dt>Codice fiscale</dt><dd>{{ $riga->codice_fiscale ?? 'da inserire' }}</dd></div>
                    <div><dt>Numero RUNTS</dt><dd>{{ $riga->numero_runts ?? 'da inserire' }}</dd></div>
                    <div><dt>Affiliazione a una rete nazionale</dt><dd>{{ $riga->affiliazione_rete ? 'sì' : 'no' }}</dd></div>
                    <div><dt>«Vicino alla soglia» oltre il</dt><dd>{{ $riga->soglia_vicino }}% del limite</dd></div>
                    <div><dt>AI dopo ogni import</dt><dd>{{ $riga->ai_automatico ? 'accesa' : 'spenta' }}, tetto di {{ \App\Euro::formatta($riga->ai_tetto_mensile) }} € al mese</dd></div>
                </dl>
            </li>
        @endforeach
    </ul>
@endsection
