<?php

namespace App;

use App\Import\Foglio;
use App\Import\Iban;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Il mascheratore unico (#27, #65): toglie i dati personali da un testo prima che esca dall'app (esempi di classificazione, AI di #66, anonimizzazione di #69).
 * Un modulo puro: il dizionario dei nomi lo passa il chiamante. Regole, in ordine: email, IBAN, codici fiscali, telefoni, nomi del dizionario (nome e cognome
 * in un ordine o nell'altro, senza badare a maiuscole e accenti), nomi dopo le formule bancarie («BONIFICO DA», «A FAVORE DI», «ORD», «MITT.»...). Enti e aziende passano in chiaro.
 * Un nome mai visto, scritto senza una formula, passa in chiaro: è il rischio residuo deciso in #27. Sul testo già mascherato non fa altro.
 */
final class Mascheratore
{
    /** Solo formule bancarie specifiche: un «da» nudo prenderebbe aziende e parole comuni («POS DA AMAZON», «PRELIEVO DA ATM»). Il punto e i due punti dopo ORD/MITT. sono facoltativi («ORD: …» nell'estratto); senza spazio dopo il punto («ORD.ROSSI») vale solo se segue una parola di almeno due lettere che non sia N, NR, una che chiude il nome o un oggetto d'ordine (OGGETTI_D_ORDINE): «ORD.N.123» e «ORD.ACQUISTO» sono ordini. Fanno eccezione le causali che stanno in testa davanti a una persona (CAUSALI_IN_TESTA: «ORD.SOCIO ROSSI MARIO», «MITT.QUOTA ROSSI MARIO»). */
    private const FORMULE = '(?<![\p{L}])(?i:a\s+favore\s+di|a\s+fav|ordinante|ord|mittente|mitt|benef|beneficiario|bonifico\s+da|per\s+conto\s+di)(?:\.(?:[:\s]++|(?=(?!(?i:n|nr|'.self::FINE_DEL_NOME.'|'.self::OGGETTI_D_ORDINE.')(?![\p{L}]))\p{L}{2}|(?i:'.self::CAUSALI_IN_TESTA.')(?![\p{L}])))|(?![\p{L}])[:\s]+)';

    /** Parole di FINE_DEL_NOME che, subito dopo «ORD.» o «MITT.» senza spazio, sono la causale in testa e non un oggetto d'ordine («ORD.MATERIALE EDILE»): il nome che segue si maschera. */
    private const CAUSALI_IN_TESTA = 'socio|socia|soci|associato|associati|quota|quote|rimborso|contributo|donazione|offerta|iscrizione|tessera|tesseramento|abbonamento|acconto|saldo|anticipo|rata|compenso|pagamento|causale';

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
    private const SEPARATORE = '(?:\s++(?:[eE]\/[oO]|[eE&\-]|(?i:per\s+conto\s+di))\s++|\s*+[,\/–—]\s*+|\s*+;\s*+(?!'.self::ETICHETTA.'))(?!'.self::FORMULE.')';

    /**
     * Un campo che comincia dopo il punto e virgola: fino a tre parole e i due punti. Con tre parole è un'etichetta se in mezzo c'è una particella («;TIPO DI PAGAMENTO:», «;NUMERO DI RIFERIMENTO:»)
     * o se comincia con una parola comune delle etichette («;NUMERO ORDINE ID:»); altrimenti sono un nome di due parole e la sua etichetta («;BIANCHI LUCA CRO: 123», «;BIANCHI LUCA CAUSALE: QUOTA»).
     * Con la particella in mezzo, se l'ultima è CRO, TRN, RIF o ID vince il nome («;ROSSI DE LUCA CRO: 1»).
     * shortcut: un'etichetta di tre parole senza particella e che non comincia con una parola di ETICHETTE_COMUNI («;IMPORTO ORIGINALE DIVISA:» sì, «;CAMBIO APPLICATO FISSO:» no) è letta come nome e etichetta e il suo inizio si maschera; si allunga ETICHETTE_COMUNI se lo storico ne mostra.
     */
    private const ETICHETTA = '\p{L}+\.?:|\p{L}+\.?\s+\p{L}+\.?:|\p{L}+\.?\s+(?i:di|de|del|della|dello|dei|degli|delle)\s+(?!(?i:cro|trn|rif|id)(?![\p{L}]))\p{L}+\.?:|(?i:'.self::ETICHETTE_COMUNI.')(?![\p{L}])\.?\s+\p{L}+\.?\s+\p{L}+\.?:';

    /** Le parole con cui comincia un'etichetta di tre parole che non ha la particella in mezzo. */
    private const ETICHETTE_COMUNI = 'numero|nr|codice|ordine|pratica|data|tipo|importo|identificativo|operazione|transazione|riferimento|causale|pagamento';

    /** Dove il nome finisce: parole che nei testi bancari seguono il nome, e non lo sono (nei testi tutto maiuscolo la maiuscola non le distingue dal nome). Una stringa con le parole separate da «|» perché entra anche nell'espressione di FORMULE. */
    private const FINE_DEL_NOME = 'per|socio|socia|soci|associati|associato|palio|bolletta|bollette|utenza|utenze|fornitura|energia|canone|assicurazione|polizza|imposta|tassa|multa|biglietto|biglietti|serata|pranzo|acquisto|ricarica|stipendio|causale|rif|riferimento|cro|trn|id|saldo|iban'
        .'|quota|quote|rimborso|contributo|sponsorizzazione|acconto|iscrizione|cena|affitto|compenso|pagamento|fattura|spese'
        .'|donazione|offerta|tessera|tesseramento|rata|anticipo|abbonamento|cauzione|caparra|ricevuta|lezione'
        .'|noleggio|servizio|servizi|lavori|lavoro|forniture|manutenzione|consulenza|trasporto|trasporti|prestazione|vendita|riparazione|installazione';

    /**
     * Cosa si ordina («ORD.MATERIALE EDILE», «ORD.MERCE ACME»): dopo «ORD.» o «MITT.» senza spazio sono l'oggetto, non un nome. Non stanno in FINE_DEL_NOME: davanti a una forma societaria
     * sono il nome di un'azienda («EDIL MATERIALI SRL», «CENTRO MERCI SPA») e non devono chiuderlo.
     */
    private const OGGETTI_D_ORDINE = 'materiale|materiali|merce|merci|prodotti|articoli';

    /**
     * Forme societarie e del terzo settore: stanno in fondo al nome dell'ente («Panificio Rossi S.n.c.», «PASTICCERIA IL DOLCE FORNO SRL»), quindi salvano il pezzo in qualunque posizione compaiano (senza punti e maiuscole),
     * purché prima non ci sia una parola che chiude il nome (FINE_DEL_NOME, tranne NEL_NOME_DELL_ENTE) o un ente. «asd» e «ssd» sono forme come le altre: stanno in fondo. Per #27 aziende ed enti passano in chiaro: «ROSSI MARIO SRL» è una ditta.
     * shortcut: «ROSSI MARIO AMICI DEL CUORE ONLUS» resta tutto in chiaro (è un'associazione, e un nome davanti alla sua forma non si distingue dal nome dell'ente); è il rischio dichiarato, si restringe se lo storico mostra nomi di persona persi così.
     */
    private const FORME_DELL_ENTE = ['srl', 'spa', 'snc', 'sas', 'sapa', 'aps', 'odv', 'ets', 'onlus', 'asd', 'ssd'];

    /** Parole di FINE_DEL_NOME che stanno anche dentro il nome di un ente («Amici del Palio APS»): non chiudono il nome se più avanti c'è una forma dell'ente. */
    private const NEL_NOME_DELL_ENTE = ['palio', 'soci', 'associati'];

    /**
     * Parole di enti e aziende note: il pezzo passa in chiaro solo se una di loro lo apre, subito dopo la formula («ORD: GRUPPO PICCOLI», «A FAVORE DI PAYPAL»). Più avanti chiudono il nome
     * («ROSSI MARIO GRUPPO PICCOLI»: il nome si maschera, l'ente resta; #93). «di» resta tra le particelle: «Pro Loco di Siena» lo salva «pro», perché dopo «di» un luogo e un cognome
     * («Di Siena») si scrivono uguali e nei testi tutto maiuscolo anche «DI» lo è. Niente nomi di persona o cognomi comuni (italo, tim, leroy...).
     * shortcut: le aziende sono i fornitori più frequenti; si allunga l'elenco quando lo storico perde un esempio per un fornitore che manca.
     */
    private const ENTI = [
        'coop', 'cooperativa', 'societa', 'associazione', 'comune', 'banca', 'ditta', 'studio', 'fondazione',
        'consorzio', 'parrocchia', 'contrada', 'loco', 'proloco', 'pro', 'circolo', 'club', 'gruppo', 'comitato', 'polisportiva', 'scuola', 'istituto', 'unione', 'misericordia',
        'confraternita', 'diocesi', 'ente', 'museo', 'teatro', 'hotel', 'ristorante', 'osteria', 'trattoria',
        'enel', 'eni', 'paypal', 'satispay', 'amazon', 'google', 'microsoft', 'vodafone', 'iliad', 'fastweb', 'telepass', 'aruba', 'siae', 'inps', 'poste', 'esselunga', 'conad',
        'ikea', 'unicredit', 'intesa', 'sorgenia', 'estra', 'publiacqua', 'acea', 'unipol', 'generali', 'trenitalia', 'ryanair', 'booking', 'airbnb', 'stripe',
    ];

    private const ACCENTI = ['a' => 'àáâäã', 'e' => 'èéêë', 'i' => 'ìíîï', 'o' => 'òóôöõ', 'u' => 'ùúûü'];

    /** Al posto di un testo che il mascheratore non è riuscito a controllare (errore di PCRE): meglio omesso che in chiaro. Non contiene niente da mascherare, quindi un secondo passaggio lo lascia com'è. */
    public const TESTO_OMESSO = '[testo omesso]';

    /** Su un conto PayPal la descrizione è il nome di chi paga: dove una persona non deve uscire (AI di #66, anonimizzazione di #69) si scrive questo, anche per chi non è nel dizionario. */
    public const CONTROPARTE_PAYPAL = '[controparte PayPal]';

    /** @var list<array{0: string, 1: list<string>}> per ogni nome del dizionario: l'espressione che cerca una sequenza di sue parole e le sue parole, normalizzate e in ordine */
    private array $nomi = [];

    /** @param  iterable<string>  $nomi  nome e cognome di soci e controparti persone fisiche, come stanno nel dizionario di chi chiama */
    public function __construct(iterable $nomi = [])
    {
        foreach ($nomi as $nome) {
            $parti = preg_split('/\s+/u', trim((string) $nome), -1, PREG_SPLIT_NO_EMPTY);
            if ($parti) {
                $this->nomi[] = [$this->espressione($parti), self::chiavi($parti)];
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

    /**
     * Se PCRE fallisce (stack JIT, limiti) il testo non esce: al suo posto `TESTO_OMESSO`, e l'errore va nel registro degli errori (senza il testo). Un errore di PCRE non si ignora mai in silenzio:
     * `preg_*` restituisce null e il resto del codice lo prenderebbe per una stringa vuota o lascerebbe passare il testo com'era.
     */
    public function maschera(string $testo): string
    {
        try {
            return $this->applica($testo);
        } catch (Throwable $e) {
            $causa = $e instanceof RuntimeException ? $e->getMessage() : RegistroErrori::descrivi($e);
            try {
                RegistroErrori::registra('mascheratore', "Un testo non si è potuto mascherare ed è stato omesso: $causa");
            } catch (Throwable) {
                // chi mascherava, anche fuori dall'app (test di unità), non si ferma per il registro
            }

            return self::TESTO_OMESSO;
        }
    }

    private function applica(string $testo): string
    {
        $testo = self::ok(preg_replace(Foglio::EMAIL, '[email]', Iban::maschera($testo)));
        $testo = self::ok(preg_replace('/(?<![\p{L}\d])[A-Z]{2}\d{2}[A-Z0-9]{11,30}(?![\p{L}\d])/iu', '[IBAN]', $testo)); // un IBAN con una cifra sbagliata non l'ha preso `Iban`
        $testo = self::ok(preg_replace('/(?<![\p{L}\d])[A-Z]{6}\d{2}[A-EHLMPR-T]\d{2}[A-Z]\d{3}[A-Z](?![\p{L}\d])/iu', '[codice fiscale]', $testo));
        $testo = self::ok(preg_replace('/(?<![\p{L}\d])(?:(?:\+|00)39[ .-]?)?(?:3\d{2}[ .-]?\d{3}[ .-]?\d{3,4}|0\d{1,3}[ .-]?\d{5,8})(?![\p{L}\d])/u', '[telefono]', $testo));
        foreach ($this->nomi as [$espressione, $chiavi]) {
            $testo = self::ok(preg_replace_callback($espressione, fn (array $m) => self::mascheraSequenza($m[0], $chiavi), $testo));
        }

        // Dopo la formula una persona, o più persone unite da «E», «&», virgola o barra («ROSSI MARIO E BIANCHI LUCA», «ROSSI MARIO/BIANCHI LUCA»).
        return self::ok(preg_replace_callback('/('.self::FORMULE.')('.self::PERSONA.'(?:'.self::SEPARATORE.self::PERSONA.')*)/u', function (array $m) {
            $persone = self::ok(preg_split('/('.self::SEPARATORE.')/u', $m[2], -1, PREG_SPLIT_DELIM_CAPTURE));

            return $m[1].implode('', array_map(
                fn (string $p, int $i) => $i % 2 === 0 ? $this->dopoLaFormula($p, $i === 0, (bool) self::ok(preg_match('/per\s+conto\s+di\s*$/i', $i === 0 ? $m[1] : $persone[$i - 1]))) : $p,
                $persone, array_keys($persone),
            ));
        }, $testo));
    }

    /** @throws RuntimeException se PCRE ha fallito (le funzioni `preg_*` restituiscono null o false) */
    private static function ok(mixed $risultato): mixed
    {
        return $risultato === null || $risultato === false ? throw new RuntimeException('PCRE: '.preg_last_error_msg()) : $risultato;
    }

    /**
     * Una sequenza di parole del nome (trovata dall'espressione del dizionario, in qualunque ordine e con altre parole dello stesso nome ripetute): le finestre di tante parole quante ne ha il nome
     * che hanno le sue stesse parole diventano `[nome]`, il resto resta. Senza permutazioni: un nome di sei parole non fa esplodere il pattern.
     *
     * @param  list<string>  $chiavi  le parole del nome, normalizzate e ordinate
     */
    private static function mascheraSequenza(string $sequenza, array $chiavi): string
    {
        $pezzi = self::ok(preg_split('/(\s+)/u', $sequenza, -1, PREG_SPLIT_DELIM_CAPTURE)); // parola, spazio, parola...
        $parole = intdiv(count($pezzi) + 1, 2);
        $n = count($chiavi);
        $fuori = '';
        for ($i = 0; $i < $parole;) {
            $finestra = $i + $n <= $parole ? self::chiavi(array_map(fn (int $j) => $pezzi[2 * $j], range($i, $i + $n - 1))) : null;
            if ($finestra === $chiavi) {
                $fuori .= '[nome]'.($pezzi[2 * ($i + $n - 1) + 1] ?? '');
                $i += $n;
            } else {
                $fuori .= $pezzi[2 * $i].($pezzi[2 * $i + 1] ?? '');
                $i++;
            }
        }

        return $fuori;
    }

    /**
     * Le parole come si confrontano: senza accenti, in minuscolo, con l'apostrofo dritto; in ordine alfabetico, per confrontare i nomi in qualunque ordine.
     *
     * @param  list<string>  $parole
     * @return list<string>
     */
    private static function chiavi(array $parole): array
    {
        $chiavi = array_map(fn (string $p) => Str::lower(Str::ascii(str_replace('’', "'", $p))), $parole);
        sort($chiavi);

        return $chiavi;
    }

    /**
     * La ricerca di una sequenza di parole di un nome, in qualunque ordine: le parole si cercano una per una, e `mascheraSequenza` decide quali sequenze sono il nome intero.
     *
     * @param  list<string>  $parti
     */
    private function espressione(array $parti): string
    {
        $parole = array_unique(array_map(fn (string $p) => implode('', array_map(function (string $c) {
            $c = Str::lower($c);

            return match (true) {
                $c === "'" => '[\'’]',
                isset(self::ACCENTI[$c]) => '['.$c.self::ACCENTI[$c].']',
                default => preg_quote($c, '/'),
            };
        }, mb_str_split(Str::ascii(str_replace('’', "'", $p))))), $parti));
        $una = '(?:'.implode('|', $parole).')(?![\p{L}\d])';

        return '/(?<![\p{L}\d])'.$una.'(?:\s+'.$una.')*+/iu'; // possessiva: senza punti di ritorno non esaurisce lo stack JIT con migliaia di parole di seguito
    }

    private static function chiudeIlNome(string $parola): bool
    {
        return in_array($parola, explode('|', self::FINE_DEL_NOME), true) || in_array($parola, self::ENTI, true);
    }

    /**
     * I primi nomi di `$candidato`, fino a una parola che chiude il nome, diventano `[nome]`; se un ente apre il pezzo (o una forma societaria sta prima di ogni parola che chiude il nome) non cambia niente.
     * Per la prima persona dopo la formula le parole di causale in testa restano e il nome è quello che segue («ORD: SOCIO ROSSI MARIO»); per le altre («ROSSI MARIO, QUOTA SOCIALE») una causale in testa
     * vuol dire che non è una persona.
     * shortcut: un cognome uguale a una parola di causale, dopo il nome («MARIO CENA»), resta in chiaro; è il rischio residuo deciso in #27.
     * shortcut: per le persone dopo la prima una causale in testa lascia in chiaro il nome che segue («ORD: ROSSI MARIO / QUOTA ROSSI ANNA»): senza un elenco dei nomi non si distingue da «ROSSI MARIO, QUOTA SOCIALE»; si risolve con l'anagrafica dei soci (vedi `degliUtenti`).
     */
    private function dopoLaFormula(string $candidato, bool $primaPersona = false, bool $dopoPerContoDi = false): string
    {
        if (self::ok(preg_match('/^'.self::TITOLO.'/u', $candidato, $titolo)) && $titolo[0] !== '') {
            return $titolo[0].$this->dopoLaFormula(substr($candidato, strlen($titolo[0])), $primaPersona, $dopoPerContoDi);
        }
        $pezzi = self::ok(preg_split('/(\s+)/u', $candidato, -1, PREG_SPLIT_DELIM_CAPTURE));
        $testa = '';
        $nome = [];
        $fine = count($pezzi);
        $formaPiuAvanti = array_filter($pezzi, fn (string $p, int $i) => $i % 2 === 0 && in_array(mb_strtolower(str_replace('.', '', Str::ascii($p))), self::FORME_DELL_ENTE, true), ARRAY_FILTER_USE_BOTH) !== [];
        foreach ($pezzi as $i => $pezzo) {
            if ($i % 2 === 0) {
                $parola = mb_strtolower(str_replace('.', '', Str::ascii($pezzo)));
                if (in_array($parola, self::FORME_DELL_ENTE, true) || ($i === 0 && in_array($parola, self::ENTI, true))) {
                    return $candidato;
                }
                // «terzi» è anche un cognome: chiude il nome solo da solo, senza un nome proprio dopo («soci e terzi»), o subito dopo «per conto di».
                $prossima = isset($pezzi[$i + 2]) ? mb_strtolower(str_replace('.', '', Str::ascii($pezzi[$i + 2]))) : null;
                $terzi = $nome === [] && in_array($parola, ['terzi', 'terzo'], true) && ($dopoPerContoDi || $prossima === null || self::chiudeIlNome($prossima));
                // «palio», «soci», «associati» stanno nel nome di un ente («Amici del Palio APS») solo subito dopo una particella («del»: «Amici del Palio APS»; «De Luca» ha la particella all'inizio e non conta); dopo un nome di persona chiudono il nome come sempre.
                $dentroUnEnte = $formaPiuAvanti && $i >= 2 && in_array(mb_strtolower(str_replace('.', '', Str::ascii($pezzi[$i - 2]))), ['de', 'del', 'della', 'dei', 'degli', 'di'], true) && in_array($parola, self::NEL_NOME_DELL_ENTE, true);
                if (! $dentroUnEnte && ($terzi || self::chiudeIlNome($parola))) {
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
