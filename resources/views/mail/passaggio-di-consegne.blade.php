{{-- Testo semplice: `{!! !!}`, perché `{{ }}` trasformerebbe gli apostrofi in entità. Né la lettera né le riserve vanno mai qui. --}}
@php($uscente = $passaggio->uscente->name)
@php($nuovo = $passaggio->nuovo->name)
@switch($evento)
@case('avviato')
{!! 'È stato avviato un passaggio di consegne della tesoreria: da '.$uscente.' a '.$nuovo.'.' !!}

{!! $uscente !!} completa la pagina (conta di cassa, elementi esterni, lettera di consegna) e firma la consegna; poi {!! $nuovo !!} firma la presa in carico.
@break
@case('consegnato')
{!! 'La consegna è firmata'.($passaggio->senza_uscente ? ' da un Amministratore, senza il tesoriere uscente' : ' da '.$uscente).'.' !!}

Tocca a {!! $nuovo !!}: leggere la pagina e firmare la presa in carico, con le sue riserve se ne ha.
@break
@case('preso_in_carico')
{!! $nuovo.' ha preso in carico la tesoreria il '.$passaggio->preso_in_carico_il->format('d/m/Y').' (da '.$uscente.').' !!}

L'istantanea del passaggio, con la lettera di consegna e le riserve, è nella pagina qui sotto e in PDF sul drive condiviso.
@break
@case('annullato')
Il passaggio di consegne da {!! $uscente !!} a {!! $nuovo !!} è stato annullato.
@break
@endswitch

{!! route('passaggio.mostra', $passaggio) !!}
