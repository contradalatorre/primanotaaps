<?php

namespace Tests\Unit;

use App\Mascheratore;
use App\Storico;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Il mascheratore unico (#65, #27): dizionario dei nomi, formule bancarie, IBAN, email, codici fiscali, telefoni. Nomi e dati inventati. */
class MascheratoreTest extends TestCase
{
    private const NOMI = ['Giulia Bianchi', 'Niccolò D’Amico', 'Tina Verdi', 'Maria Grazia Rossi'];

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
        yield 'BONIFICO DA più nome in maiuscolo' => ['BONIFICO DA ROSSI MARIO PER CENA', 'BONIFICO DA [nome] PER CENA'];
        yield 'bonifico da più nome' => ['Bonifico da Mario Rossi', 'Bonifico da [nome]'];
        yield 'ORD: come nell’estratto Crédit Agricole' => ['GIROCONTO/BONIFICO;ORD: MARIO ESEMPIO SALDO QUOTA', 'GIROCONTO/BONIFICO;ORD: [nome] SALDO QUOTA'];
        yield 'ORD con lo spazio' => ['ORD MARIO ESEMPIO SALDO QUOTA', 'ORD [nome] SALDO QUOTA'];
        yield 'ORD con il punto' => ['ORD. MARIO ESEMPIO SALDO QUOTA', 'ORD. [nome] SALDO QUOTA'];
        yield 'MITT.' => ['MITT. MARIO ESEMPIO quota', 'MITT. [nome] quota'];
        yield 'cognome con particella e due nomi' => ['BONIFICO DA DEL VECCHIO MARIA GRAZIA', 'BONIFICO DA [nome]'];
        yield 'due nomi e cognome con particella' => ['BONIFICO DA MARIA LUISA DE ROSSI', 'BONIFICO DA [nome]'];
        yield 'particella minuscola' => ['Bonifico da Maria Luisa de Rossi per cena', 'Bonifico da [nome] per cena'];
        yield 'due persone unite da E' => ['BONIFICO DA ROSSI MARIO E BIANCHI LUCA', 'BONIFICO DA [nome] E [nome]'];
        yield 'persona del dizionario e un altro dopo E' => ['BONIFICO DA BIANCHI GIULIA E ROSSI MARIO', 'BONIFICO DA [nome] E [nome]'];
        yield 'persona del dizionario e un secondo nome' => ['BONIFICO DA BIANCHI GIULIA MARIA', 'BONIFICO DA [nome]'];
        yield 'una persona del dizionario e due altre' => ['BONIFICO DA GIULIA BIANCHI E ROSSI MARIO E VERDI ANNA', 'BONIFICO DA [nome] E [nome] E [nome]'];
        yield 'tre persone unite da E e &' => ['BONIFICO DA ROSSI MARIO E BIANCHI LUCA & VERDI ANNA', 'BONIFICO DA [nome] E [nome] & [nome]'];
        yield 'cinque parole di nome' => ['Bonifico da Maria Luisa Anna de Rossi Neri per cena', 'Bonifico da [nome] per cena'];
        yield 'causale dopo il nome, tutto maiuscolo' => ['BONIFICO DA ROSSI MARIO QUOTA SOCIALE', 'BONIFICO DA [nome] QUOTA SOCIALE'];
        yield 'rimborso dopo il nome' => ['BONIFICO A FAVORE DI ROSSI MARIO RIMBORSO SPESE CENA', 'BONIFICO A FAVORE DI [nome] RIMBORSO SPESE CENA'];
        yield 'cena dopo il nome' => ['ORD. NERI LUCA CENA SOCIALE', 'ORD. [nome] CENA SOCIALE'];
        yield 'un cognome che è anche una parola di ente' => ['BONIFICO DA CROCE MARIO', 'BONIFICO DA [nome]'];
        yield 'un cognome che è anche una parola di causale' => ['BONIFICO DA CORSO LUCA PER CENA', 'BONIFICO DA [nome] PER CENA'];
        yield 'un cognome che è anche una parola di causale, dopo il nome' => ['BONIFICO DA LUCA CORSO PER CENA', 'BONIFICO DA [nome] PER CENA'];
        yield 'un ente con un luogo' => ['Bonifico da Pro Loco di Siena', 'Bonifico da Pro Loco di Siena'];
        yield 'una persona e un ente' => ['BONIFICO DA ROSSI MARIO E ACME SRL', 'BONIFICO DA [nome] E ACME SRL'];

        // un ente salva il pezzo solo se comincia subito dopo la formula (#93): altrimenti il nome che lo precede si maschera e l'ente resta
        yield 'un nome prima di un gruppo' => ['ORD: ROSSI MARIO GRUPPO PICCOLI', 'ORD: [nome] GRUPPO PICCOLI'];
        yield 'un nome prima di un teatro' => ['BONIFICO A FAVORE DI NERI LUCA TEATRO', 'BONIFICO A FAVORE DI [nome] TEATRO'];
        yield 'un socio della contrada' => ['BONIFICO DA ROSSI MARIO SOCIO CONTRADA', 'BONIFICO DA [nome] SOCIO CONTRADA'];
        yield 'un nome prima di un comitato' => ['MITT. VERDI ANNA COMITATO FESTA', 'MITT. [nome] COMITATO FESTA'];
        yield 'un circolo dopo il nome' => ['ORD: NERI LUCA CIRCOLO ARCI', 'ORD: [nome] CIRCOLO ARCI'];
        yield 'una scuola dopo il nome' => ['Bonifico da Anna Gialli Scuola Primaria', 'Bonifico da [nome] Scuola Primaria'];
        yield 'un ente subito dopo la formula salva anche il nome' => ['ORD: GRUPPO PICCOLI ROSSI MARIO', 'ORD: GRUPPO PICCOLI ROSSI MARIO'];
        yield 'una forma societaria vicino alla formula salva il pezzo (aziende e enti passano in chiaro, #27)' => ['ORD: ACME ROSSI SRL', 'ORD: ACME ROSSI SRL'];
        // una forma societaria in qualunque posizione salva il pezzo, se prima non c'è una parola che chiude il nome (#93, revisione 1)
        yield 'una azienda di quattro parole' => ['ORD: PASTICCERIA IL DOLCE FORNO SRL', 'ORD: PASTICCERIA IL DOLCE FORNO SRL'];
        yield 'una azienda con una particella' => ['ORD: LA BOTTEGA DEL PANE SRL', 'ORD: LA BOTTEGA DEL PANE SRL'];
        yield 'una associazione di quattro parole' => ['ORD: AMICI DEL CUORE ONLUS', 'ORD: AMICI DEL CUORE ONLUS'];
        yield 'una ditta con un luogo' => ['ORD: FRATELLI ROSSI DI SIENA SRL', 'ORD: FRATELLI ROSSI DI SIENA SRL'];
        yield 'una forma societaria dopo una parola di causale non salva il nome' => ['ORD: ROSSI MARIO SOCIO ACME SRL', 'ORD: [nome] SOCIO ACME SRL'];
        // shortcut dichiarato nel mascheratore: un nome seguito dalla forma di un ente (ditta, associazione) resta in chiaro
        yield 'rischio dichiarato: un nome davanti a un’associazione resta in chiaro' => ['BONIFICO DA ROSSI MARIO AMICI DEL CUORE ONLUS', 'BONIFICO DA ROSSI MARIO AMICI DEL CUORE ONLUS'];
        yield 'coop in fondo non salva il nome' => ['BONIFICO DA ROSSI MARIO AMICI DEL CUORE COOP', 'BONIFICO DA [nome] COOP'];
        yield 'un cognome che è anche una festa, per primo' => ['BONIFICO DA FESTA MARIO', 'BONIFICO DA [nome]'];
        yield 'un cognome che è anche una festa, per secondo' => ['BONIFICO DA MARIO FESTA', 'BONIFICO DA [nome]'];
        yield 'una azienda nota in maiuscolo' => ['ORD: ENEL ENERGIA BOLLETTA', 'ORD: ENEL ENERGIA BOLLETTA'];
        yield 'una azienda nota con parentesi' => ['BONIFICO A FAVORE DI PAYPAL (EUROPE)', 'BONIFICO A FAVORE DI PAYPAL (EUROPE)'];
        yield 'una parola di causale: il palio' => ['BONIFICO DA ROSSI MARIO PALIO 2026', 'BONIFICO DA [nome] PALIO 2026'];
        yield 'una parola di causale: la bolletta' => ['BONIFICO A FAVORE DI NERI LUCA BOLLETTA GAS', 'BONIFICO A FAVORE DI [nome] BOLLETTA GAS'];

        // una parola di causale o un cognome che è una parola di causale subito dopo la formula non salva il nome che segue (#93, revisione)
        yield 'una causale prima del nome' => ['ORD: SOCIO ROSSI MARIO', 'ORD: SOCIO [nome]'];
        yield 'per prima del nome' => ['ORD: PER ROSSI MARIO', 'ORD: PER [nome]'];
        yield 'un cognome che è una parola di causale, per primo' => ['BONIFICO DA CENA LUCA', 'BONIFICO DA CENA [nome]'];
        yield 'due causali prima del nome' => ['A FAVORE DI QUOTA SOCIO ROSSI MARIO', 'A FAVORE DI QUOTA SOCIO [nome]'];
        yield 'solo causali dopo la formula' => ['ORD: SOCIO CONTRADA', 'ORD: SOCIO CONTRADA'];
        yield 'cognome doppio col trattino' => ['ORD: ROSSI-VERDI MARIA', 'ORD: [nome]'];
        yield 'due persone con il trattino' => ['MITT. ROSSI MARIO - BIANCHI LUCA', 'MITT. [nome] - [nome]'];

        // più persone, anche con virgola o barra, e nomi lunghi (#93)
        yield 'due persone con la virgola' => ['MITT. ROSSI MARIO, VERDI ANNA', 'MITT. [nome], [nome]'];
        yield 'due persone con la barra' => ['ORD: ROSSI MARIO/BIANCHI LUCA', 'ORD: [nome]/[nome]'];
        yield 'due persone con la barra e spazi' => ['ORD: ROSSI MARIO / NERI LUCA SALDO QUOTA', 'ORD: [nome] / [nome] SALDO QUOTA'];
        yield 'una virgola prima di una causale' => ['ORD: ROSSI MARIO, QUOTA SOCIALE', 'ORD: [nome], QUOTA SOCIALE'];
        yield 'sei parole di nome' => ['ORD: ROSSI MARIA LUISA ANNA GRAZIA CHIARA SALDO', 'ORD: [nome] SALDO'];
        yield 'otto parole di nome' => ['ORD: ROSSI MARIA LUISA ANNA GRAZIA CHIARA GIULIA ELENA', 'ORD: [nome]'];

        // i titoli con il punto non spezzano la persona (#93, revisione 1)
        yield 'titolo: SIG.' => ['ORD: SIG. ROSSI MARIO', 'ORD: SIG. [nome]'];
        yield 'titolo: SIG.RA' => ['ORD: SIG.RA ROSSI MARIA', 'ORD: SIG.RA [nome]'];
        yield 'titolo: DOTT.' => ['ORD: DOTT. ROSSI MARIO', 'ORD: DOTT. [nome]'];
        yield 'titolo: DOTT.SSA' => ['ORD: DOTT.SSA ROSSI MARIA', 'ORD: DOTT.SSA [nome]'];
        yield 'titolo: AVV.' => ['MITT. AVV. NERI LUCA', 'MITT. AVV. [nome]'];
        yield 'titolo: ING.' => ['ORD: ING. NERI LUCA SALDO QUOTA', 'ORD: ING. [nome] SALDO QUOTA'];
        yield 'titolo: GEOM.' => ['ORD: GEOM. NERI LUCA', 'ORD: GEOM. [nome]'];
        yield 'titolo: RAG.' => ['ORD: RAG. NERI LUCA', 'ORD: RAG. [nome]'];
        yield 'titolo: Prof. in minuscolo e senza spazio' => ['Bonifico da Prof.Neri Luca', 'Bonifico da Prof.[nome]'];
        yield 'titolo: sulla seconda persona' => ['ORD: ROSSI MARIO E DOTT. BIANCHI LUCA', 'ORD: [nome] E DOTT. [nome]'];
        yield 'un titolo senza punto è una parola come le altre' => ['ORD: SIG ROSSI MARIO', 'ORD: [nome]'];

        // altri separatori e formule (#93, revisione 1)
        yield 'due persone con il punto e virgola' => ['ORD: ROSSI MARIO; BIANCHI LUCA', 'ORD: [nome]; [nome]'];
        yield 'un campo con una formula dopo il punto e virgola' => ['ORD: ROSSI MARIO;BENEF: BIANCHI LUCA', 'ORD: [nome];BENEF: [nome]'];
        yield 'un campo con un’etichetta qualunque dopo il punto e virgola' => ['ORD: ROSSI MARIO;DATA VALUTA: 28/04', 'ORD: [nome];DATA VALUTA: 28/04'];
        yield 'un campo con un’etichetta di una parola' => ['ORD: ROSSI MARIO;INFO: SALDO', 'ORD: [nome];INFO: SALDO'];
        yield 'una causale prima di una ditta' => ['ORD: QUOTA ACME SRL', 'ORD: QUOTA ACME SRL'];
        yield 'due persone con il trattino lungo' => ['ORD: ROSSI MARIO – BIANCHI LUCA', 'ORD: [nome] – [nome]'];
        yield 'due persone con E/O' => ['ORD: ROSSI MARIO E/O BIANCHI LUCA', 'ORD: [nome] E/O [nome]'];
        yield 'PER CONTO DI come formula' => ['BONIFICO PER CONTO DI VERDI ANNA', 'BONIFICO PER CONTO DI [nome]'];
        yield 'PER CONTO DI dopo un nome' => ['ORD: ROSSI MARIO PER CONTO DI VERDI ANNA', 'ORD: [nome] PER CONTO DI [nome]'];
        yield 'ORD. senza spazio' => ['ORD.ROSSI MARIO', 'ORD.[nome]'];
        yield 'MITT. senza spazio' => ['MITT.ROSSI MARIO SALDO', 'MITT.[nome] SALDO'];

        // revisione 2 (#93): l'etichetta con i due punti ferma una persona solo subito dopo il punto e virgola
        yield 'seconda persona e CRO: con E' => ['ORD: ROSSI MARIO E BIANCHI LUCA CRO: 123', 'ORD: [nome] E [nome] CRO: 123'];
        yield 'seconda persona e TRN: con la virgola' => ['ORD: ROSSI MARIO, BIANCHI LUCA TRN: 0123', 'ORD: [nome], [nome] TRN: 0123'];
        yield 'seconda persona e RIF: con la barra' => ['ORD: ROSSI MARIO/BIANCHI LUCA RIF: 77', 'ORD: [nome]/[nome] RIF: 77'];
        yield 'seconda persona e CAUSALE:' => ['BONIFICO DA ROSSI MARIO E BIANCHI ANNA CAUSALE: QUOTA', 'BONIFICO DA [nome] E [nome] CAUSALE: QUOTA'];
        yield 'seconda persona con particella e i due punti' => ['ORD: ROSSI MARIO E DE LUCA ANNA: SALDO', 'ORD: [nome] E [nome]: SALDO'];
        yield 'etichetta dopo il punto e virgola con lo spazio' => ['ORD: ROSSI MARIO; DATA VALUTA: 28/04', 'ORD: [nome]; DATA VALUTA: 28/04'];

        // revisione 2 (#93): parole di prestazione chiudono il nome
        yield 'NOLEGGIO dopo il nome' => ['ORD: ROSSI MARIO NOLEGGIO ACME SRL', 'ORD: [nome] NOLEGGIO ACME SRL'];
        yield 'SERVIZIO dopo il nome' => ['ORD: ROSSI MARIO SERVIZIO ACME SRL', 'ORD: [nome] SERVIZIO ACME SRL'];
        yield 'LAVORI dopo il nome' => ['ORD: ROSSI MARIO LAVORI ACME SRL', 'ORD: [nome] LAVORI ACME SRL'];

        // revisione 2 (#93): ORD. nel senso di ordine, TERZI
        yield 'ORD.N. è un ordine' => ['SALDO ORD.N.123 ACME', 'SALDO ORD.N.123 ACME'];
        yield 'RIF. ORD.N. è un ordine' => ['RIF. ORD.N. 4521 FORNITURA', 'RIF. ORD.N. 4521 FORNITURA'];
        yield 'ORD.ACQUISTO è un ordine' => ['PAGAMENTO ORD.ACQUISTO MATERIALE EDILE', 'PAGAMENTO ORD.ACQUISTO MATERIALE EDILE'];
        yield 'ORD.NR è un ordine' => ['ORD.NR.55 SALDO', 'ORD.NR.55 SALDO'];
        yield 'PER CONTO DI TERZI' => ['BONIFICO PER CONTO DI TERZI', 'BONIFICO PER CONTO DI TERZI'];

        // TERZI è anche un cognome: si salva solo dopo «PER CONTO DI» (#94)
        yield 'un cognome Terzi dopo E' => ['BONIFICO DA ROSSI MARIO E TERZI ANNA', 'BONIFICO DA [nome] E [nome]'];
        yield 'un cognome Terzi subito dopo la formula' => ['ORD: TERZI MARIO', 'ORD: [nome]'];
        yield 'un cognome Merenda dopo E' => ['ORD: ROSSI MARIO E MERENDA ANNA', 'ORD: [nome] E [nome]'];
        yield 'PER CONTO DI TERZI dopo un nome' => ['ORD: ROSSI MARIO PER CONTO DI TERZI', 'ORD: [nome] PER CONTO DI TERZI'];
        yield 'PER CONTO DI TERZI, poi una causale' => ['BONIFICO PER CONTO DI TERZI SALDO QUOTA', 'BONIFICO PER CONTO DI TERZI SALDO QUOTA'];

        // dopo il punto e virgola, un nome di due parole e un’etichetta di una parola (#94)
        yield 'due persone con il punto e virgola e CRO: in fondo' => ['ORD: ROSSI MARIO;BIANCHI LUCA CRO: 123', 'ORD: [nome];[nome] CRO: 123'];
        yield 'due persone con il punto e virgola e TRN: in fondo' => ['ORD: ROSSI MARIO; NERI LUCA TRN: 77', 'ORD: [nome]; [nome] TRN: 77'];

        // asd e ssd in fondo, e una parola di causale dentro il nome di un ente (#94)
        yield 'ASD in fondo salva l’ente' => ['A FAVORE DI VIRTUS SIENA ASD', 'A FAVORE DI VIRTUS SIENA ASD'];
        yield 'SSD in fondo salva l’ente' => ['BONIFICO DA POLISPORTIVA TORRE SSD', 'BONIFICO DA POLISPORTIVA TORRE SSD'];
        yield 'una parola di causale dentro un ente con la sua forma' => ['ORD: AMICI DEL PALIO APS', 'ORD: AMICI DEL PALIO APS'];
        yield 'soci dentro un ente con la sua forma' => ['BONIFICO DA AMICI DEI SOCI ODV', 'BONIFICO DA AMICI DEI SOCI ODV'];

        // giro 1 di revisione (#94): una forma dell’ente in fondo non annulla PALIO, SOCI e ASSOCIATI dopo un nome di persona
        yield 'un nome prima di PALIO APS' => ['ORD: ROSSI MARIO PALIO APS', 'ORD: [nome] PALIO APS'];
        yield 'un nome prima di SOCI ASD' => ['ORD: ROSSI MARIO SOCI ASD', 'ORD: [nome] SOCI ASD'];
        yield 'un nome prima di ASSOCIATI ODV' => ['BONIFICO DA ROSSI MARIO ASSOCIATI ODV', 'BONIFICO DA [nome] ASSOCIATI ODV'];
        yield 'un cognome con De, poi PALIO APS' => ['ORD: DE LUCA ANNA PALIO APS', 'ORD: [nome] PALIO APS'];
        yield 'un cognome con Di, poi SOCI ASD' => ['ORD: DI STEFANO MARIO SOCI ASD', 'ORD: [nome] SOCI ASD'];
        yield 'rischio dichiarato: un nome davanti alla forma dell’ente' => ['BONIFICO DA ROSSI MARIO ASD', 'BONIFICO DA ROSSI MARIO ASD'];

        // giro 1 di revisione (#94): un campo di tre parole dopo il punto e virgola è un’etichetta, salvo che finisca con CRO, TRN, RIF, ID
        yield 'etichetta di tre parole che finisce con una causale, dopo un ente' => ['ORD: ACME SRL;TIPO DI PAGAMENTO: SEPA', 'ORD: ACME SRL;TIPO DI PAGAMENTO: SEPA'];
        yield 'etichetta di tre parole che finisce con RIFERIMENTO, dopo un nome' => ['ORD: ROSSI MARIO; NUMERO DI RIFERIMENTO: 123', 'ORD: [nome]; NUMERO DI RIFERIMENTO: 123'];
        yield 'nome e ID: dopo il punto e virgola' => ['ORD: ROSSI MARIO;BIANCHI LUCA ID: 9', 'ORD: [nome];[nome] ID: 9'];

        // giro 1 di revisione (#94): dopo ORD. o MITT. senza spazio una causale in testa non nasconde il nome che segue
        yield 'ORD.SOCIO e un nome' => ['ORD.SOCIO ROSSI MARIO', 'ORD.SOCIO [nome]'];
        yield 'MITT.QUOTA e un nome' => ['MITT.QUOTA ROSSI MARIO', 'MITT.QUOTA [nome]'];
        yield 'ORD.MATERIALE non è un nome' => ['ORD.MATERIALE EDILE', 'ORD.MATERIALE EDILE'];
        yield 'ORD.MERCE non è un nome' => ['PAGAMENTO ORD.MERCE ACME', 'PAGAMENTO ORD.MERCE ACME'];

        // giro 1 di revisione (#94): TERZI da solo, non seguito da un nome proprio, non è un nome
        yield 'SOCI E TERZI' => ['BONIFICO DA SOCI E TERZI', 'BONIFICO DA SOCI E TERZI'];
        yield 'un nome e TERZI' => ['ORD: ROSSI MARIO E TERZI', 'ORD: [nome] E TERZI'];
        yield 'un nome e TERZI, poi una causale' => ['ORD: ROSSI MARIO E TERZI SALDO', 'ORD: [nome] E TERZI SALDO'];
        yield 'E TERZI ANNA resta un nome' => ['ORD: ROSSI MARIO E TERZI ANNA', 'ORD: [nome] E [nome]'];

        // giro 2 di revisione (#94): materiale, merci, prodotti... non chiudono il nome davanti a una forma societaria
        yield 'EDIL MATERIALI SRL è un’azienda' => ['ORD: EDIL MATERIALI SRL', 'ORD: EDIL MATERIALI SRL'];
        yield 'ACME PRODOTTI SRL è un’azienda' => ['ORD: ACME PRODOTTI SRL', 'ORD: ACME PRODOTTI SRL'];
        yield 'CENTRO MERCI SPA è un’azienda' => ['BONIFICO DA CENTRO MERCI SPA', 'BONIFICO DA CENTRO MERCI SPA'];
        yield 'ORD.PRODOTTI non è un nome' => ['ORD.PRODOTTI EDILI', 'ORD.PRODOTTI EDILI'];
        yield 'ORD.ARTICOLI non è un nome' => ['ORD.ARTICOLI VARI', 'ORD.ARTICOLI VARI'];

        // giro 2 di revisione (#94): un'etichetta di tre parole ha una particella in mezzo o comincia con una parola comune; altrimenti è un nome e la sua etichetta
        yield 'NUMERO ORDINE ID: è un’etichetta' => ['ORD: ROSSI MARIO;NUMERO ORDINE ID: 7', 'ORD: [nome];NUMERO ORDINE ID: 7'];
        yield 'due persone con il punto e virgola e CAUSALE: in fondo' => ['ORD: ROSSI MARIO;BIANCHI LUCA CAUSALE: QUOTA', 'ORD: [nome];[nome] CAUSALE: QUOTA'];
        yield 'nome con particella e CRO: dopo il punto e virgola' => ['ORD: ROSSI MARIO;ROSSI DE LUCA CRO: 1', 'ORD: [nome];[nome] CRO: 1'];
        yield 'etichetta con particella dopo un nome' => ['ORD: ROSSI MARIO;TIPO DI PAGAMENTO: SEPA', 'ORD: [nome];TIPO DI PAGAMENTO: SEPA'];

        // rischi dichiarati con uno shortcut nel mascheratore: restano in chiaro
        yield 'rischio dichiarato: una causale prima di una seconda persona' => ['ORD: ROSSI MARIO / QUOTA ROSSI ANNA', 'ORD: [nome] / QUOTA ROSSI ANNA'];
        yield 'rischio dichiarato: una parola di prestazione fuori elenco, prima di una ditta' => ['ORD: ROSSI MARIO IMPIANTO ACME SRL', 'ORD: ROSSI MARIO IMPIANTO ACME SRL'];
        yield 'rischio dichiarato: il più' => ['ORD: ROSSI MARIO + BIANCHI LUCA', 'ORD: [nome] + BIANCHI LUCA'];
        yield 'rischio dichiarato: un numero prima del nome' => ['ORD: SOCIO 2026 ROSSI MARIO', 'ORD: SOCIO 2026 ROSSI MARIO'];

        // il «da» nudo non è una formula: aziende e parole comuni restano (#65, revisione)
        yield 'POS da un’azienda' => ['PAGAMENTO POS DA AMAZON EU', 'PAGAMENTO POS DA AMAZON EU'];
        yield 'prelievo' => ['PRELIEVO DA ATM', 'PRELIEVO DA ATM'];
        yield 'fattura da un fornitore' => ['Fattura da Enel Energia', 'Fattura da Enel Energia'];
        yield 'giroconto da un conto' => ['GIROCONTO DA CONTO DEPOSITO', 'GIROCONTO DA CONTO DEPOSITO'];
        yield 'un nome dopo il da nudo, senza formula, resta' => ['Quota da Mario Rossi', 'Quota da Mario Rossi'];

        // il dizionario, in qualunque ordine dei token
        yield 'cognome e nome, altro testo' => ['Pagato da Verdi Tina', 'Pagato da [nome]'];
        yield 'tre token, ordine misto' => ['ROSSI MARIA GRAZIA saldo', '[nome] saldo'];
        yield 'tre token, altro ordine misto' => ['Grazia Rossi Maria', '[nome]'];
        yield 'tre token, ordine diritto' => ['Maria Grazia Rossi', '[nome]'];
        yield 'a favore di' => ['BONIFICO A FAVORE DI LUCA NERI', 'BONIFICO A FAVORE DI [nome]'];
        yield 'ORD. con iniziale' => ['ORD. G. BIANCHI quota', 'ORD. [nome] quota'];
        yield 'ordinante' => ['Ordinante: Anna Gialli', 'Ordinante: [nome]'];
        yield 'da più parola minuscola resta' => ['Pagamento da parte del cliente', 'Pagamento da parte del cliente'];
        yield 'un ente dopo la formula passa in chiaro' => ['BONIFICO A FAVORE DI ACME SRL', 'BONIFICO A FAVORE DI ACME SRL'];
        yield 'un ente con punti' => ['Bonifico da Panificio Rossi S.n.c.', 'Bonifico da Panificio Rossi S.n.c.'];
        yield 'una associazione passa in chiaro' => ['Bonifico da ASD Palio Sport', 'Bonifico da ASD Palio Sport'];
        yield 'il comune passa in chiaro' => ['BONIFICO DA COMUNE DI SIENA', 'BONIFICO DA COMUNE DI SIENA'];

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

    /** La migrazione (#93) riapplica il mascheratore a testi già mascherati: il risultato non deve cambiare. */
    #[DataProvider('casi')]
    public function test_maschera_il_gia_mascherato_non_cambia_niente(string $testo, string $atteso): void
    {
        $this->assertSame($atteso, (new Mascheratore(self::NOMI))->maschera($atteso));
    }

    public function test_senza_dizionario_restano_formule_e_dati_fissi(): void
    {
        $m = new Mascheratore;

        $this->assertSame('Quota di Giulia Bianchi', $m->maschera('Quota di Giulia Bianchi'));
        $this->assertSame('bonifico da [nome] [email]', $m->maschera('bonifico da Mario Rossi mario@example.org'));
    }

    public function test_e_idempotente(): void
    {
        $m = new Mascheratore(self::NOMI);
        $una = $m->maschera('BONIFICO DA ROSSI MARIO E BIANCHI LUCA tel 333 1234567 Giulia Bianchi x@example.org');

        $this->assertSame($una, $m->maschera($una));

        $due = $m->maschera('ORD: ROSSI MARIO/BIANCHI LUCA, VERDI ANNA GRUPPO PICCOLI SOCIO CONTRADA');
        $this->assertSame('ORD: [nome]/[nome], [nome] GRUPPO PICCOLI SOCIO CONTRADA', $due);
        $this->assertSame($due, $m->maschera($due));
    }

    /** Un utente con un nome di molte parole non deve far scoppiare il pattern (#94): i token si cercano uno a uno, in qualunque ordine. */
    public function test_un_nome_di_cinque_o_sei_parole_si_maschera_in_qualunque_ordine_e_non_lancia(): void
    {
        $m = new Mascheratore(['Maria Giovanna Antonietta Rossi Bianchi', 'Anna Maria Luisa Chiara Elena Neri']);

        $this->assertSame('Pagato da [nome] per cena', $m->maschera('Pagato da Maria Giovanna Antonietta Rossi Bianchi per cena'));
        $this->assertSame('Pagato da [nome]', $m->maschera('Pagato da BIANCHI ROSSI ANTONIETTA MARIA GIOVANNA'));
        $this->assertSame('[nome] e [nome]', $m->maschera('neri elena chiara luisa maria anna e Bianchi Rossi Maria Antonietta Giovanna'));
        $this->assertSame('Neri Elena Chiara Luisa Maria', $m->maschera('Neri Elena Chiara Luisa Maria'), 'manca un token: non è il nome');
        $this->assertSame('Maria Giovanna Antonietta Rossi', $m->maschera('Maria Giovanna Antonietta Rossi'), 'manca un token: non è il nome');
        $this->assertSame('Rossi', $m->maschera('Rossi'));
        $this->assertSame('x [nome] y', $m->maschera('x Giovanna Maria Antonietta Bianchi Rossi y'));
    }

    /** Un testo con migliaia di parole del nome di seguito supera lo stack JIT di PCRE se la ripetizione non ha limiti: si maschera, non si perde (#94). */
    public function test_migliaia_di_parole_del_nome_di_seguito_si_mascherano_e_non_si_omettono(): void
    {
        $m = new Mascheratore(['Mario Rossi']);

        $this->assertSame(str_repeat('[nome] ', 60000).'saldo', $m->maschera(str_repeat('ROSSI MARIO ', 60000).'saldo'));
    }

    public function test_un_nome_con_token_ripetuti_o_un_nome_dentro_un_altro_si_maschera_per_intero(): void
    {
        $m = new Mascheratore(['Maria Rossi']);

        $this->assertSame('[nome] Rossi', $m->maschera('Maria Rossi Rossi'));
        $this->assertSame('Maria [nome]', $m->maschera('Maria Maria Rossi'));
        $this->assertSame('[nome] [nome]', $m->maschera('Maria Rossi Rossi Maria'));
        $this->assertSame('Maria Marianna Rossi', $m->maschera('Maria Marianna Rossi'));
    }

    public function test_un_nome_con_caratteri_speciali_nel_dizionario_non_rompe_la_ricerca(): void
    {
        $m = new Mascheratore(['A.B. (Test) [x]', '', ' ']);

        $this->assertSame('ok [nome]', $m->maschera('ok A.B. (Test) [x]'));
    }

    /** Gli esempi già caricati si mascherano con la migrazione: il confronto dello storico (#43) non deve peggiorare. */
    #[DataProvider('descrizioniChePassanoIntatte')]
    public function test_il_mascheramento_non_toglie_allo_storico_il_confronto(string $descrizione): void
    {
        $mascherata = (new Mascheratore(self::NOMI))->maschera($descrizione);

        $this->assertSame($descrizione, $mascherata);
        $this->assertGreaterThanOrEqual(Storico::SOGLIA_STESSA_CAUSALE, Storico::somiglianza(Storico::parole($mascherata), Storico::parole($descrizione)));
    }

    /** @return iterable<string, array{string}> */
    public static function descrizioniChePassanoIntatte(): iterable
    {
        yield 'POS' => ['PAGAMENTO POS DA AMAZON EU'];
        yield 'prelievo' => ['PRELIEVO DA ATM'];
        yield 'fattura' => ['Fattura da Enel Energia'];
        yield 'giroconto' => ['GIROCONTO DA CONTO DEPOSITO'];
    }

    public function test_un_nome_mascherato_non_conta_come_parola_per_lo_storico(): void
    {
        $this->assertSame(['rimborso' => true, 'benzina' => true], Storico::parole('Rimborso benzina a [nome] [IBAN]'));
    }
}
