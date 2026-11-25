<?php

namespace Tests;

/**
 * Il testo di un PDF di mPDF, per i test che vogliono sapere cosa c'è scritto davvero (il piede, il nome di chi ha predisposto): i flussi sono compressi e i font sono
 * sottoinsiemi con codifica Identity-H, dove il codice di ogni carattere è il suo Unicode in UTF-16BE (mPDF scrive un CIDToGIDMap). Niente dipendenze: si decomprimono i
 * flussi e si rileggono le stringhe dei comandi di testo (`Tj`, `TJ`). Il risultato è una riga per comando; un testo lungo può essere spezzato in più comandi.
 */
final class TestoDelPdf
{
    public static function estrai(string $pdf): string
    {
        $testo = '';
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $flussi);
        foreach ($flussi[1] as $flusso) {
            $contenuto = @gzuncompress($flusso);
            if ($contenuto === false || ! preg_match('/\bT[jJ]\b/', $contenuto)) {
                continue;
            }
            // Ogni comando è una stringa tra parentesi (`Tj`) o un array di stringhe e numeri di crenatura (`TJ`): le stringhe, in ordine, sono il testo.
            preg_match_all('/(\[(?:[^\]\\\\]|\\\\.)*\]|\((?:[^\\\\()]|\\\\.)*\))\s*T[jJ]/s', $contenuto, $comandi);
            foreach ($comandi[1] as $comando) {
                preg_match_all('/\(((?:[^\\\\()]|\\\\.)*)\)/s', $comando, $stringhe);
                $byte = implode('', array_map(self::senzaEscape(...), $stringhe[1]));
                $testo .= mb_convert_encoding($byte, 'UTF-8', 'UTF-16BE')."\n";
            }
        }

        return $testo;
    }

    private static function senzaEscape(string $stringa): string
    {
        $mappa = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"];

        return preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', fn (array $m) => ctype_digit($m[1]) ? chr(octdec($m[1]) & 0xFF) : ($mappa[$m[1]] ?? $m[1]), $stringa);
    }
}
