<?php

namespace App\Esercizio;

use Illuminate\Support\Facades\File;
use Mpdf\Container\SimpleContainer;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Un prospetto in PDF con mPDF (#58, #18): intestazione dell'associazione e dicitura «provvisorio» in alto a ogni pagina, piè di pagina con la data
 * di generazione, la versione dell'esercizio e il numero di pagina. «Provvisorio» sta nell'intestazione e non in filigrana: il PDF/A non ammette trasparenze.
 *
 * `crea` fa il PDF provvisorio, che non è PDF/A: così non lo si deposita per sbaglio. `deposito` fa quello da depositare al RUNTS (#60): PDF/A-1b, con l'indice in prima pagina.
 */
final class Pdf
{
    /**
     * @param  list<string>  $intestazione  la prima riga è la denominazione, in grassetto
     * @param  list<array>  $sezioni  di `Tabelle`
     * @param  ?list<array{titolo: string, sezioni: list<array>}>  $documenti  il PDF di deposito: un documento dopo l'altro, con l'indice in prima pagina; al posto di `$sezioni`
     * @return array{intestazione: string, corpo: string, piede: string} l'HTML delle tre parti: è ciò che mPDF stampa
     */
    public static function html(string $titolo, array $intestazione, array $sezioni, string $piede, ?array $documenti = null): array
    {
        return [
            'intestazione' => '<div style="font-family: dejavusans; font-size: 9pt; border-bottom: 0.3mm solid #111;">'
                .implode('', array_map(fn (string $riga, int $i) => '<div'.($i === 0 ? ' style="font-weight: bold; font-size: 11pt;"' : '').'>'.e(self::testo($riga)).'</div>', $intestazione, array_keys($intestazione))).'</div>',
            'corpo' => view('esportazione.pdf', compact('titolo', 'sezioni', 'documenti'))->render(),
            // {PAGENO} e {nbpg} li sostituisce mPDF.
            'piede' => '<div style="font-family: dejavusans; font-size: 8pt; border-top: 0.3mm solid #111; text-align: center;">'.e(self::testo($piede)).' · Pagina {PAGENO} di {nbpg}</div>',
        ];
    }

    /**
     * Un testo scritto da una persona (denominazione, nome di un'iniziativa, descrizione) com'è per mPDF: lui sostituisce `{PAGENO}`, `{nbpg}`, `{nb}` e `{DATE …}` in tutto il documento,
     * anche dentro il testo libero. Uno spazio di larghezza zero dopo ogni «{» li spezza senza cambiare ciò che si legge (#91). Da usare dove il testo libero entra nell'HTML, prima di `e()`.
     */
    public static function testo(string $testo): string
    {
        return str_replace('{', "{\u{200B}", $testo);
    }

    /** @param  bool  $largo  pagina in orizzontale: il rendiconto ha una colonna per conto */
    public static function crea(string $titolo, array $intestazione, array $sezioni, string $piede, bool $largo = false): string
    {
        return self::scrivi($titolo, self::html($titolo, $intestazione, $sezioni, $piede), $largo, false);
    }

    /** Il PDF/A-1b da depositare: Modello D, e in seguito gli allegati, uno dopo l'altro; l'indice in prima pagina. */
    public static function deposito(string $titolo, array $intestazione, array $documenti, string $piede): string
    {
        return self::scrivi($titolo, self::html($titolo, $intestazione, [], $piede, $documenti), false, true);
    }

    /**
     * L'mPDF configurato: solo i file locali e nessuna rete. `whitelistStreamWrappers` solo `file` ferma gli indirizzi con uno schema (`http(s)://`, #90); non ferma un `//host/x`, che passa
     * il controllo (nessun `://`) e poi `Path::relativeToAbsolutePath` riscrive in `http://host/x`: la difesa alla radice è il client HTTP che rifiuta ogni richiesta (`PdfSenzaRete`, #91). In più nessun testo libero arriva a mPDF come HTML (`e()` nelle viste).
     * Senza `PDFAauto`: se qualcosa non è conforme (trasparenze, font non incorporati) mPDF si ferma e non produce un PDF che sembra PDF/A e non lo è.
     */
    public static function mpdf(bool $largo, bool $pdfa): Mpdf
    {
        // mPDF scrive i file temporanei in storage/: ADR 0001, nessuna cartella scrivibile fuori dallo spazio dell'app.
        $temporanea = storage_path('app/mpdf');
        File::ensureDirectoryExists($temporanea);

        return new Mpdf(
            ['mode' => 'utf-8', 'tempDir' => $temporanea, 'whitelistStreamWrappers' => ['file'], 'orientation' => $largo ? 'L' : 'P', 'margin_top' => 34, 'margin_bottom' => 18, 'margin_header' => 8, 'margin_footer' => 8, 'PDFA' => $pdfa],
            new SimpleContainer(['httpClient' => new PdfSenzaRete]),
        );
    }

    private static function scrivi(string $titolo, array $html, bool $largo, bool $pdfa): string
    {
        $pdf = self::mpdf($largo, $pdfa);
        $pdf->SetTitle($titolo); // il titolo vero: senza il `<title>` nell'HTML, che mPDF rilegge già escapato («Fiera &amp; C.»), nessuno lo sovrascrive (#91)
        $pdf->SetHTMLHeader($html['intestazione']);
        $pdf->SetHTMLFooter($html['piede']);
        $pdf->WriteHTML($html['corpo']);

        $contenuto = $pdf->Output('', Destination::STRING_RETURN);

        return $pdfa ? PdfA::conCidSet($contenuto) : $contenuto;
    }
}
