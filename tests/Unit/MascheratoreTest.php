<?php

namespace Tests\Unit;

use App\Mascheratore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Il mascheratore unico (#65, #27): dizionario dei nomi, formule bancarie, IBAN, email, codici fiscali, telefoni. Nomi e dati inventati. */
class MascheratoreTest extends TestCase
{
    private const NOMI = ['Giulia Bianchi', 'Niccolò D’Amico', 'Tina Verdi'];

    /** @return iterable<string, array{string, string}> */
    public static function casi(): iterable
    {
        // dizionario
        yield 'nome del dizionario' => ['Quota di Giulia Bianchi per la cena', 'Quota di [nome] per la cena'];
        yield 'maiuscole e minuscole' => ['QUOTA GIULIA BIANCHI', 'QUOTA [nome]'];
        yield 'cognome e nome' => ['Bianchi Giulia saldo cena', '[nome] saldo cena'];
        yield 'con più spazi' => ['Giulia   Bianchi', '[nome]'];
        yield 'accento omesso' => ['NICCOLO D\'AMICO', '[nome]'];
        yield 'apostrofo tipografico' => ['Niccolò D’Amico', '[nome]'];
        yield 'un nome dentro una parola più lunga resta' => ['Giulia Bianchina', 'Giulia Bianchina'];
        yield 'un nome del dizionario due volte' => ['Tina Verdi e Tina Verdi', '[nome] e [nome]'];
        yield 'solo il cognome non basta' => ['Fornitore Verdi', 'Fornitore Verdi'];

        // formule bancarie
        yield 'DA più nome in maiuscolo' => ['BONIFICO DA ROSSI MARIO PER CENA', 'BONIFICO DA [nome] PER CENA'];
        yield 'da più nome' => ['Bonifico da Mario Rossi', 'Bonifico da [nome]'];
        yield 'a favore di' => ['BONIFICO A FAVORE DI LUCA NERI', 'BONIFICO A FAVORE DI [nome]'];
        yield 'ORD. con iniziale' => ['ORD. G. BIANCHI quota', 'ORD. [nome] quota'];
        yield 'ordinante' => ['Ordinante: Anna Gialli', 'Ordinante: [nome]'];
        yield 'da più parola minuscola resta' => ['Pagamento da parte del cliente', 'Pagamento da parte del cliente'];
        yield 'un ente dopo la formula passa in chiaro' => ['BONIFICO A FAVORE DI ACME SRL', 'BONIFICO A FAVORE DI ACME SRL'];
        yield 'un ente con punti' => ['Bonifico da Panificio Rossi S.n.c.', 'Bonifico da Panificio Rossi S.n.c.'];
        yield 'una associazione passa in chiaro' => ['Da ASD Palio Sport', 'Da ASD Palio Sport'];
        yield 'il comune passa in chiaro' => ['DA COMUNE DI SIENA', 'DA COMUNE DI SIENA'];

        // dati fissi
        yield 'email' => ['Pagamento di mario.rossi@example.org per cena', 'Pagamento di [email] per cena'];
        yield 'IBAN valido' => ['Rimborso a IT60X0542811101000000123456', 'Rimborso a '.str_repeat('*', 23).'3456'];
        yield 'IBAN con una cifra sbagliata' => ['Rimborso a IT60X0542811101000000123457', 'Rimborso a [IBAN]'];
        yield 'codice fiscale' => ['CF RSSMRA80A01H501U socio', 'CF [codice fiscale] socio'];
        yield 'codice fiscale minuscolo' => ['cf rssmra80a01h501u', 'cf [codice fiscale]'];
        yield 'cellulare' => ['Chiamare 333 1234567 per ritiro', 'Chiamare [telefono] per ritiro'];
        yield 'cellulare con prefisso' => ['tel +39 333-123-4567', 'tel [telefono]'];
        yield 'fisso' => ['Tel. 0577 123456', 'Tel. [telefono]'];
        yield 'un importo non è un telefono' => ['Fattura 2026/12 di 1.250,00 euro', 'Fattura 2026/12 di 1.250,00 euro'];

        // niente da togliere
        yield 'un testo senza dati personali' => ['Incasso serata cena della Torre', 'Incasso serata cena della Torre'];
        yield 'vuoto' => ['', ''];
    }

    #[DataProvider('casi')]
    public function test_maschera(string $testo, string $atteso): void
    {
        $this->assertSame($atteso, (new Mascheratore(self::NOMI))->maschera($testo));
    }

    public function test_senza_dizionario_restano_formule_e_dati_fissi(): void
    {
        $m = new Mascheratore;

        $this->assertSame('Quota di Giulia Bianchi', $m->maschera('Quota di Giulia Bianchi'));
        $this->assertSame('da [nome] [email]', $m->maschera('da Mario Rossi mario@example.org'));
    }

    public function test_e_idempotente(): void
    {
        $m = new Mascheratore(self::NOMI);
        $una = $m->maschera('BONIFICO DA ROSSI MARIO tel 333 1234567 Giulia Bianchi x@example.org');

        $this->assertSame($una, $m->maschera($una));
    }

    public function test_un_nome_con_caratteri_speciali_nel_dizionario_non_rompe_la_ricerca(): void
    {
        $m = new Mascheratore(['A.B. (Test) [x]', '', ' ']);

        $this->assertSame('ok [nome]', $m->maschera('ok A.B. (Test) [x]'));
    }
}
