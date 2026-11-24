<?php

namespace App\Consegne;

use App\Euro;
use App\Models\Passaggio;
use Illuminate\Support\Carbon;

/**
 * L'istantanea del passaggio come sezioni `{titolo, colonne, righe}` per il PDF (le stesse di `App\Esercizio\Tabelle`, che il PDF dei prospetti sa stampare). Un modulo puro:
 * solo testi dall'istantanea, mai dati di oggi. A differenza dei prospetti ufficiali qui i nomi di persona ci sono (chi ha confermato, chi ha accesso): è un documento interno.
 */
final class Sezioni
{
    /** @return list<array{titolo: string, colonne: list<string>, righe: list<array{celle: list<string>, grassetto: bool}>}> */
    public static function da(array $p, Passaggio $passaggio): array
    {
        $data = fn (?string $d, string $formato = 'd/m/Y') => $d === null ? '–' : Carbon::parse($d)->format($formato);
        $euro = fn (int $c) => Euro::formatta($c).' €';
        $riga = fn (string ...$celle) => ['celle' => $celle, 'grassetto' => false];
        $testo = fn (string $t) => ['celle' => [$t], 'grassetto' => false];
        $q = $p['passaggio'];

        $sezioni = [['titolo' => 'Il passaggio', 'colonne' => [], 'righe' => [
            $testo('Tesoriere uscente: '.$q['uscente'].' · nuovo tesoriere: '.$q['nuovo']),
            $testo('Avviato il '.$data($q['avviato_il']).' da '.$q['avviato_da']),
            $testo('Consegna firmata il '.$data($q['consegnato_il']).' da '.($q['consegnato_da'] ?? '–').($q['senza_uscente'] ? ' (consegna senza il tesoriere uscente)' : '')),
            $testo('Presa in carico il '.$data($q['preso_in_carico_il'], 'd/m/Y H:i').' da '.$q['nuovo']),
            $testo('Per l’uscente: '.Passaggi::ESITI_USCENTE[$passaggio->esito_uscente].($passaggio->uscente_scade_il ? ' fino al '.$passaggio->uscente_scade_il->format('d/m/Y') : '')),
        ]]];

        $sezioni[] = ['titolo' => 'Stato degli esercizi', 'colonne' => [], 'righe' => collect($p['esercizi'])->flatMap(fn ($e) => [
            $testo('Esercizio '.$e['anno'].': '.$e['stato'].', '.$e['non_confermati'].' movimenti da confermare'),
            ...array_map(fn ($c) => $testo('  '.$c['persona'].' ha confermato '.$c['movimenti'].' movimenti dal '.$data($c['dal']).' al '.$data($c['al'])), $e['confermati']),
        ])->all()];

        $sezioni[] = ['titolo' => 'Conti', 'colonne' => ['Conto', 'Riconciliato fino al', 'Ultimo estratto / conta congiunta'], 'righe' => array_map(fn ($c) => $riga(
            $c['nome'],
            $data($c['riconciliato_fino_al']),
            $c['tipo'] === 'cassa'
                ? ($c['conta'] ? 'Conta del '.$data($c['conta']['data']).' di '.$c['conta']['da'].' e '.$c['conta']['con'].': '.$euro($c['conta']['contanti']) : 'nessuna conta congiunta (saldo '.$euro($c['saldo']).')')
                : 'estratto fino al '.$data($c['ultimo_estratto_al']).($c['estratto_vecchio'] ? ' (attenzione: oltre '.Pagina::GIORNI_ESTRATTO.' giorni)' : ''),
        ), $p['conti'])];

        $sezioni[] = ['titolo' => 'Dubbi, menzioni e backup', 'colonne' => [], 'righe' => [
            $testo($p['dubbi']['in_dubbio'].' movimenti in dubbio, '.$p['dubbi']['da_confermare'].' non ancora confermati, '.$p['menzioni_aperte'].' menzioni ancora da vedere'),
            $testo($p['backup'] ? 'Ultimo backup: '.$data($p['backup']['il'], 'd/m/Y H:i').' ('.$p['backup']['tipo'].')' : 'Nessun backup riuscito finora'),
        ]];

        $sezioni[] = ['titolo' => 'Chi ha accesso', 'colonne' => ['Persona', 'Ruolo', 'Ambito', 'Scade il'], 'righe' => array_map(fn ($a) => $riga($a['persona'], $a['ruolo'], $a['ambito'], $a['scade_il'] ? $data($a['scade_il']) : '—'), $p['accessi'])];

        $e = $p['ereditato'];
        $sezioni[] = ['titolo' => 'Regole, manuale e preventivi ereditati', 'colonne' => [], 'righe' => [
            $testo($e['regole'].' regole, '.$e['sezioni_manuale'].' sezioni del manuale, preventivi '.$e['esercizio_preventivi'].' per '.$e['iniziative_con_preventivo'].' iniziative'),
        ]];

        $sezioni[] = ['titolo' => 'Lettera di consegna', 'colonne' => [], 'righe' => [$testo($p['lettera'] ?: 'Nessuna lettera di consegna.')]];

        $sezioni[] = ['titolo' => 'Elementi esterni', 'colonne' => ['Elemento', 'Stato', 'Nota'], 'righe' => array_map(fn ($x) => $riga($x['nome'], Passaggio::STATI_ELEMENTO[$x['stato']], $x['nota'] ?? ''), $p['elementi'])];

        $sezioni[] = ['titolo' => 'Riserve del nuovo tesoriere', 'colonne' => ['Voce', 'Riserva', 'Di'], 'righe' => $p['riserve'] === [] ? [$testo('Nessuna riserva.')]
            : array_map(fn ($r) => $riga(Passaggi::etichettaVoce($r['voce'], $passaggio), $r['testo'], $r['automatica'] ? 'automatica' : $r['da']), $p['riserve'])];

        return $sezioni;
    }
}
