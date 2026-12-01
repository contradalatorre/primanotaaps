<?php

namespace App;

use App\Import\Foglio;
use App\Import\Iban;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Il mascheratore unico (#27, #65): toglie i dati personali da un testo prima che esca dall'app (esempi di classificazione, AI di #66, anonimizzazione di #69).
 * Un modulo puro: il dizionario dei nomi lo passa il chiamante. Regole, in ordine: email, IBAN, codici fiscali, telefoni, nomi del dizionario (nome e cognome
 * in un ordine o nell'altro, senza badare a maiuscole e accenti), nomi dopo le formule bancarie («BONIFICO DA», «A FAVORE DI», «ORD», «MITT.»...). Enti e aziende passano in chiaro.
 * Un nome mai visto, scritto senza una formula, passa in chiaro: è il rischio residuo deciso in #27. Sul testo già mascherato non fa altro.
 */
final class Mascheratore
{
    /** Solo formule bancarie specifiche: un «da» nudo prenderebbe aziende e parole comuni («POS DA AMAZON», «PRELIEVO DA ATM»). Il punto e i due punti dopo ORD/MITT. sono facoltativi («ORD: …» nell'estratto); senza spazio dopo il punto («ORD.ROSSI») vale solo se segue una parola di almeno due lettere che non sia N, NR o una che chiude il nome: «ORD.N.123» e «ORD.ACQUISTO» sono ordini. */
    private const FORMULE = '(?<![\p{L}])(?i:a\s+favore\s+di|a\s+fav|ordinante|ord|mittente|mitt|benef|beneficiario|bonifico\s+da|per\s+conto\s+di)(?:\.(?:[:\s]++|(?=(?!(?i:n|nr|'.self::FINE_DEL_NOME.')(?![\p{L}]))\p{L}{2}))|(?![\p{L}])[:\s]+)';

    /** I titoli con il punto («SIG.», «DOTT.SSA»...): prefisso della persona, restano in chiaro. Senza il punto sono una parola come le altre. */
    private const TITOLO = '(?i:sig\.?ra\.?|dott\.?ssa\.?|prof\.?ssa\.?|(?:sig|dott|dr|prof|avv|ing|geom|rag|arch|cav|comm)\.)\s*';

    /** Un nome dopo una formula: parola con la maiuscola, iniziale con il punto, sigla a punti (S.n.c.), o un «[nome]» già messo dal dizionario (che gira prima delle formule): per la formula è una parola come le altre. */
    private const PAROLA = '\[nome\]|\p{Lu}(?:\.\p{L})+\.?|\p{Lu}\.|\p{Lu}[\p{L}\'’]+(?:-\p{Lu}[\p{L}\'’]+)*';

    /**
     * Una persona: fino a otto parole, con le particelle minuscole in mezzo («Maria Luisa de Rossi»).
     * shortcut: dalla nona parola in poi il nome resta in chiaro; nei testi tutto maiuscolo, senza parole che chiudono il nome, un limite più alto mangerebbe la causale e farebbe perdere gli esempi allo storico.
     */
    private const PERSONA = '(?:'.self::TITOLO.')?(?:'.self::PAROLA.')(?:\s+(?:(?:de|del|della|dei|degli|di|van|von|la|lo)\s+)?(?:'.self::PAROLA.')){0,7}';

    /**
     * Tra due persone: «E», «E/O», «&», «PER CONTO DI», trattino con gli spazi (senza spazi il trattino è nel cognome doppio), oppure virgola, barra, punto e virgola o trattino lungo anche senza spazi.
     * Non vale se segue un'altra formula, né se subito dopo un punto e virgola c'è un'etichetta (fino a tre parole e i due punti): «ORD: ROSSI MARIO;BENEF: BIANCHI LUCA», «;DATA VALUTA: …» sono due campi. Con gli altri separatori l'etichetta sta dopo la seconda persona («E BIANCHI LUCA CRO: 123»).
     * shortcut: restano fuori «+», «-BIANCHI» senza spazio prima, «(VERDI ANNA)» e un numero tra la formula e il nome («ORD: SOCIO 2026 ROSSI MARIO»): il nome che segue resta in chiaro, rischio residuo di #27; si aggiunge il formato che lo storico perde davvero.
     */
    private const SEPARATORE = '(?:\s++(?:[eE]\/[oO]|[eE&\-]|(?i:per\s+conto\s+di))\s++|\s*+[,\/–—]\s*+|\s*+;\s*+(?!(?:\p{L}+\.?\s+){0,2}\p{L}+\.?:))(?!'.self::FORMULE.')';

    /** Dove il nome finisce: parole che nei testi bancari seguono il nome, e non lo sono (nei testi tutto maiuscolo la maiuscola non le distingue dal nome). Una stringa con le parole separate da «|» perché entra anche nell'espressione di FORMULE. */
    private const FINE_DEL_NOME = 'per|socio|socia|soci|terzi|terzo|associati|associato|palio|bolletta|bollette|utenza|utenze|fornitura|energia|canone|assicurazione|polizza|imposta|tassa|multa|biglietto|biglietti|serata|pranzo|merenda|acquisto|ricarica|stipendio|causale|rif|riferimento|cro|trn|saldo|iban'
        .'|quota|quote|rimborso|contributo|sponsorizzazione|acconto|iscrizione|cena|affitto|compenso|pagamento|fattura|spese'
        .'|donazione|offerta|tessera|tesseramento|rata|anticipo|abbonamento|cauzione|caparra|ricevuta|lezione'
        .'|noleggio|servizio|servizi|lavori|lavoro|forniture|manutenzione|consulenza|trasporto|trasporti|prestazione|vendita|riparazione|installazione';

    /**
     * Forme societarie e del terzo settore: stanno in fondo al nome dell'ente («Panificio Rossi S.n.c.», «PASTICCERIA IL DOLCE FORNO SRL»), quindi salvano il pezzo in qualunque posizione compaiano (senza punti e maiuscole),
     * purché prima non ci sia una parola che chiude il nome (FINE_DEL_NOME) o un ente. Per #27 aziende ed enti passano in chiaro: «ROSSI MARIO SRL» è una ditta.
     * shortcut: «ROSSI MARIO AMICI DEL CUORE ONLUS» resta tutto in chiaro (è un'associazione, e un nome davanti alla sua forma non si distingue dal nome dell'ente); è il rischio dichiarato, si restringe se lo storico mostra nomi di persona persi così.
     */
    private const FORME_DELL_ENTE = ['srl', 'spa', 'snc', 'sas', 'sapa', 'aps', 'odv', 'ets', 'onlus'];

    /**
     * Parole di enti e aziende note: il pezzo passa in chiaro solo se una di loro lo apre, subito dopo la formula («ORD: GRUPPO PICCOLI», «A FAVORE DI PAYPAL»). Più avanti chiudono il nome
     * («ROSSI MARIO GRUPPO PICCOLI»: il nome si maschera, l'ente resta; #93). «di» resta tra le particelle: «Pro Loco di Siena» lo salva «pro», perché dopo «di» un luogo e un cognome
     * («Di Siena») si scrivono uguali e nei testi tutto maiuscolo anche «DI» lo è. Niente nomi di persona o cognomi comuni (italo, tim, leroy...).
     * shortcut: le aziende sono i fornitori più frequenti; si allunga l'elenco quando lo storico perde un esempio per un fornitore che manca.
     */
    private const ENTI = [
        'ssd', 'asd', 'coop', 'cooperativa', 'societa', 'associazione', 'comune', 'banca', 'ditta', 'studio', 'fondazione',
        'consorzio', 'parrocchia', 'contrada', 'loco', 'proloco', 'pro', 'circolo', 'club', 'gruppo', 'comitato', 'polisportiva', 'scuola', 'istituto', 'unione', 'misericordia',
        'confraternita', 'diocesi', 'ente', 'museo', 'teatro', 'hotel', 'ristorante', 'osteria', 'trattoria',
        'enel', 'eni', 'paypal', 'satispay', 'amazon', 'google', 'microsoft', 'vodafone', 'iliad', 'fastweb', 'telepass', 'aruba', 'siae', 'inps', 'poste', 'esselunga', 'conad',
        'ikea', 'unicredit', 'intesa', 'sorgenia', 'estra', 'publiacqua', 'acea', 'unipol', 'generali', 'trenitalia', 'ryanair', 'booking', 'airbnb', 'stripe',
    ];

    private const ACCENTI = ['a' => 'àáâäã', 'e' => 'èéêë', 'i' => 'ìíîï', 'o' => 'òóôöõ', 'u' => 'ùúûü'];

    /** @var list<string> le espressioni dei nomi del dizionario */
    private array $nomi = [];

    /** @param  iterable<string>  $nomi  nome e cognome di soci e controparti persone fisiche, come stanno nel dizionario di chi chiama */
    public function __construct(iterable $nomi = [])
    {
        foreach ($nomi as $nome) {
            $parti = preg_split('/\s+/u', trim((string) $nome), -1, PREG_SPLIT_NO_EMPTY);
            if ($parti) {
                $this->nomi[] = $this->espressione($parti);
            }
        }
    }

    /**
     * Il mascheratore con il dizionario dell'app: i nomi degli utenti.
     * shortcut: l'app non ha ancora un'anagrafica dei soci né un elenco di controparti persone fisiche (la ricerca per controparte è di #69): finché non c'è, il dizionario
     * sono gli utenti e il resto lo fanno le formule bancarie. Quando arriva l'anagrafica, i suoi nomi si aggiungono qui, e qui soltanto.
     */
    public static function degliUtenti(): self
    {
        return new self(User::pluck('name'));
    }

    public function maschera(string $testo): string
    {
        $testo = preg_replace(Foglio::EMAIL, '[email]', Iban::maschera($testo));
        $testo = preg_replace('/(?<![\p{L}\d])[A-Z]{2}\d{2}[A-Z0-9]{11,30}(?![\p{L}\d])/iu', '[IBAN]', $testo); // un IBAN con una cifra sbagliata non l'ha preso `Iban`
        $testo = preg_replace('/(?<![\p{L}\d])[A-Z]{6}\d{2}[A-EHLMPR-T]\d{2}[A-Z]\d{3}[A-Z](?![\p{L}\d])/iu', '[codice fiscale]', $testo);
        $testo = preg_replace('/(?<![\p{L}\d])(?:(?:\+|00)39[ .-]?)?(?:3\d{2}[ .-]?\d{3}[ .-]?\d{3,4}|0\d{1,3}[ .-]?\d{5,8})(?![\p{L}\d])/u', '[telefono]', $testo);
        foreach ($this->nomi as $nome) {
            $testo = preg_replace($nome, '[nome]', $testo);
        }

        // Dopo la formula una persona, o più persone unite da «E», «&», virgola o barra («ROSSI MARIO E BIANCHI LUCA», «ROSSI MARIO/BIANCHI LUCA»).
        return preg_replace_callback('/('.self::FORMULE.')('.self::PERSONA.'(?:'.self::SEPARATORE.self::PERSONA.')*)/u', function (array $m) {
            $persone = preg_split('/('.self::SEPARATORE.')/u', $m[2], -1, PREG_SPLIT_DELIM_CAPTURE);

            return $m[1].implode('', array_map(fn (string $p, int $i) => $i % 2 === 0 ? $this->dopoLaFormula($p, $i === 0) : $p, $persone, array_keys($persone)));
        }, $testo);
    }

    /** Tutti gli ordini dei token. @return list<list<string>> */
    private static function permutazioni(array $v): array
    {
        if (count($v) <= 1) {
            return [$v];
        }
        $tutte = [];
        foreach ($v as $i => $x) {
            $resto = $v;
            unset($resto[$i]);
            foreach (self::permutazioni(array_values($resto)) as $p) {
                $tutte[] = [$x, ...$p];
            }
        }

        return $tutte;
    }

    /** @param  list<string>  $parti */
    private function espressione(array $parti): string
    {
        $parti = array_map(fn (string $p) => implode('', array_map(function (string $c) {
            $c = Str::lower($c);

            return match (true) {
                $c === "'" => '[\'’]',
                isset(self::ACCENTI[$c]) => '['.$c.self::ACCENTI[$c].']',
                default => preg_quote($c, '/'),
            };
        }, mb_str_split(Str::ascii(str_replace('’', "'", $p))))), $parti);
        // In qualunque ordine («Bianchi Giulia», «ROSSI MARIA GRAZIA»). shortcut: oltre cinque token (120 ordini) solo diritto e rovesciato.
        $versi = array_map(fn (array $p) => implode('\s+', $p), count($parti) <= 5 ? self::permutazioni($parti) : [$parti, array_reverse($parti)]);

        return '/(?<![\p{L}\d])(?:'.implode('|', $versi).')(?![\p{L}\d])/iu';
    }

    /**
     * I primi nomi di `$candidato`, fino a una parola che chiude il nome, diventano `[nome]`; se un ente apre il pezzo (o una forma societaria sta prima di ogni parola che chiude il nome) non cambia niente.
     * Per la prima persona dopo la formula le parole di causale in testa restano e il nome è quello che segue («ORD: SOCIO ROSSI MARIO»); per le altre («ROSSI MARIO, QUOTA SOCIALE») una causale in testa
     * vuol dire che non è una persona.
     * shortcut: un cognome uguale a una parola di causale, dopo il nome («MARIO CENA»), resta in chiaro; è il rischio residuo deciso in #27.
     * shortcut: per le persone dopo la prima una causale in testa lascia in chiaro il nome che segue («ORD: ROSSI MARIO / QUOTA ROSSI ANNA»): senza un elenco dei nomi non si distingue da «ROSSI MARIO, QUOTA SOCIALE»; si risolve con l'anagrafica dei soci (vedi `degliUtenti`).
     */
    private function dopoLaFormula(string $candidato, bool $primaPersona = false): string
    {
        if (preg_match('/^'.self::TITOLO.'/u', $candidato, $titolo) && $titolo[0] !== '') {
            return $titolo[0].$this->dopoLaFormula(substr($candidato, strlen($titolo[0])), $primaPersona);
        }
        $pezzi = preg_split('/(\s+)/u', $candidato, -1, PREG_SPLIT_DELIM_CAPTURE);
        $testa = '';
        $nome = [];
        $fine = count($pezzi);
        foreach ($pezzi as $i => $pezzo) {
            if ($i % 2 === 0) {
                $parola = mb_strtolower(str_replace('.', '', Str::ascii($pezzo)));
                if (in_array($parola, self::FORME_DELL_ENTE, true) || ($i === 0 && in_array($parola, self::ENTI, true))) {
                    return $candidato;
                }
                if (in_array($parola, explode('|', self::FINE_DEL_NOME), true) || in_array($parola, self::ENTI, true) || in_array($parola, self::FORME_DELL_ENTE, true)) {
                    if ($nome === [] && $primaPersona) {
                        $testa .= $pezzo;

                        continue;
                    }
                    $fine = $i;
                    break;
                }
            }
            if ($nome === [] && $i % 2 === 1) {
                $testa .= $pezzo;
            } else {
                $nome[] = $pezzo;
            }
        }
        $resto = implode('', array_slice($pezzi, $fine));
        $nome = rtrim(implode('', $nome));

        return $nome === '' ? $candidato : $testa.'[nome]'.($resto === '' ? '' : ' '.ltrim($resto));
    }
}
