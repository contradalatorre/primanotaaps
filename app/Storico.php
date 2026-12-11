<?php

namespace App;

use App\Models\EsempioClassificazione;
use App\Models\Iniziativa;
use App\Models\Movimento;
use App\Models\Tipologia;
use Illuminate\Support\Collection;

/**
 * Lo storico (#43): propone la classificazione di un movimento simile già confermato, o di un esempio senza movimento.
 * Viene dopo le regole nella cascata (`App\Regole`). La controparte oggi sta nella descrizione dell'estratto, quindi
 * «stessa controparte e causale» vuol dire stessa causale e descrizione simile, e «molto simile» una descrizione quasi
 * uguale anche con un'altra causale; il verso deve sempre coincidere. Si legge dai movimenti confermati così come sono
 * (nessuna copia da tenere allineata): se uno viene riclassificato o eliminato, la proposta si aggiorna alla prossima
 * esecuzione della cascata.
 *
 * La cascata gira all'import e quando si salvano o riordinano le regole (`App\Regole::assegna`), non a ogni conferma:
 * rifarla dalla conferma di un solo movimento vorrebbe bloccare tutti i candidati da un percorso che tiene solo la sua
 * riga, e potrebbe andare in stallo contro il salvataggio delle regole. Quindi i movimenti dello stesso import non
 * imparano da una conferma fatta durante la revisione finché non arriva un nuovo import o si salva una regola.
 * shortcut: i confermati si leggono senza blocco, e una riclassificazione in corso può sfuggire a una esecuzione; la
 * prossima la corregge. Si guarda solo il precedente più simile: se la sua proposta non si può fare (elemento
 * archiviato, voce non ammessa nell'esercizio) non si ripiega sul secondo.
 */
final class Storico
{
    /** Somiglianza minima (0-1) delle descrizioni quando la causale è la stessa. */
    public const SOGLIA_STESSA_CAUSALE = 0.6;

    /** Somiglianza minima delle descrizioni quando la causale è un'altra o manca. */
    public const SOGLIA_MOLTO_SIMILE = 0.85;

    /** Quante parole utili deve avere un esempio perché si proponga anche con un'altra causale. */
    public const PAROLE_MINIME_ESEMPIO = 2;

    /** Quante conferme coerenti servono perché l'app proponga di creare una regola. */
    public const CONFERME_PER_REGOLA = 3;

    /**
     * Le parole che negli estratti Crédit Agricole non dicono chi è la controparte: senza, due negozi con la stessa
     * carta sembrerebbero simili. shortcut: l'elenco è quello dei formati visti finora, da allungare con i nuovi (PayPal, Satispay).
     */
    private const GENERICHE = ['carta', 'debit', 'visa', 'ord', 'descr', 'operazione', 'sct', 'sdd', 'bonifico', 'giroconto', 'del', 'dei', 'per', 'srl', 'spa', 'snc',
        // le formule bancarie che il mascheratore (#65) lascia attorno a «[nome]»: da sole farebbero somigliare ogni bonifico a una persona
        'favore', 'ordinante', 'mittente', 'mitt', 'beneficiario', 'benef', 'fav'];

    /**
     * I casi da cui imparare: i movimenti confermati con una sola imputazione e gli esempi senza movimento.
     * shortcut: un movimento diviso in più imputazioni non fa da precedente (la proposta ha una sola imputazione, per tutto l'importo).
     *
     * @return Collection<int, Precedente>
     */
    public static function archivio(): Collection
    {
        return Movimento::where('stato', 'confermato')->with('imputazioni.tag:id')->get()->map(fn (Movimento $m) => Precedente::daMovimento($m))->filter()
            ->concat(EsempioClassificazione::all()->map(fn (EsempioClassificazione $e) => Precedente::daEsempio($e)))->values();
    }

    /**
     * Il precedente più simile (a parità il più recente) tra quelli abbastanza simili, o null.
     *
     * @param  ?Mascheratore  $mascheratore  chi chiama per molti movimenti lo costruisce una volta (`Mascheratore::degliUtenti()`); se manca lo si fa qui, alla prima necessità
     */
    public static function migliore(Collection $archivio, Movimento $movimento, ?Mascheratore $mascheratore = null): ?Precedente
    {
        $parole = self::parole($movimento->descrizione);
        $causale = self::causale($movimento->causale);
        // Gli esempi sono mascherati (#65): contro di loro il movimento si confronta mascherato allo stesso modo, altrimenti il nome gli toglie la somiglianza.
        $mascherati = null;
        $migliore = null;
        $punteggio = 0.0;
        foreach ($archivio as $p) {
            if ($p->verso !== $movimento->verso || $p->movimento?->is($movimento) || $parole === []) {
                continue;
            }
            if ($p->esempio) {
                $mascherati ??= (function () use ($movimento, &$mascheratore) {
                    $mascheratore ??= Mascheratore::degliUtenti();

                    return [self::parole($mascheratore->maschera($movimento->descrizione)), self::causale($mascheratore->maschera((string) $movimento->causale))];
                })();
            }
            [$confrontate, $causaleConfrontata] = $p->esempio ? $mascherati : [$parole, $causale];
            $s = self::somiglianza($confrontate, $p->parole);
            $stessaCausale = $causaleConfrontata !== null && $causaleConfrontata === $p->causale && $s >= self::SOGLIA_STESSA_CAUSALE;
            // Un esempio rimasto con una sola parola utile (#93) somiglia del tutto a qualunque movimento che finisce allo stesso modo: da solo non basta, serve la stessa causale.
            $moltoSimile = $s >= self::SOGLIA_MOLTO_SIMILE && ! ($p->esempio && count($p->parole) < self::PAROLE_MINIME_ESEMPIO);
            if (! $moltoSimile && ! $stessaCausale) {
                continue;
            }
            if ($migliore === null || $s > $punteggio || ($s === $punteggio && $p->data->greaterThan($migliore->data))) {
                [$migliore, $punteggio] = [$p, $s];
            }
        }

        return $migliore;
    }

    /**
     * Le regole che conviene creare: gruppi di almeno tre movimenti confermati con la stessa controparte (le stesse
     * parole), verso, causale e classificazione, e che nessuna regola prende già. Non crea nulla: dà le condizioni già
     * compilate, che la persona rivede e salva. Contano i movimenti confermati, non gli esempi.
     * shortcut: «stessa controparte» qui è lo stesso identico insieme di parole, più severo della somiglianza usata per proporre
     * (un mese scritto in lettere nella descrizione impedisce il gruppo); da allentare se in pratica i suggerimenti non arrivano.
     *
     * @return Collection<int, array{conferme: int, a_parole: string, valori: array<string,mixed>}>
     */
    public static function regoleSuggerite(): Collection
    {
        $regole = Regole::elenco();

        return self::archivio()->filter(fn (Precedente $p) => $p->movimento && $p->parole !== [])
            ->groupBy(fn (Precedente $p) => json_encode([$p->verso, $p->causale, array_keys($p->parole), $p->riga], JSON_THROW_ON_ERROR))
            ->filter(fn (Collection $gruppo) => $gruppo->count() >= self::CONFERME_PER_REGOLA)
            ->map(function (Collection $gruppo) use ($regole) {
                $testo = self::testoComune($gruppo->map(fn (Precedente $p) => $p->movimento->descrizione)->all());
                $primo = $gruppo->first();
                if ($testo === null || $primo->archiviato() || $gruppo->contains(fn (Precedente $p) => Regole::vincitrice($regole, $p->movimento))) {
                    return null;
                }
                $riga = $primo->riga;
                $nomi = array_filter([Tipologia::find($riga['tipologia_id'])->nome, $riga['iniziativa_id'] ? Iniziativa::find($riga['iniziativa_id'])->nome : null]);

                return ['conferme' => $gruppo->count(), 'a_parole' => implode(' · ', $nomi), 'valori' => array_filter([
                    'nome' => $testo, 'verso' => $primo->verso, 'causale' => $primo->movimento->causale, 'testo' => $testo,
                    'tipologia_id' => $riga['tipologia_id'], 'iniziativa_id' => $riga['iniziativa_id'], 'area' => $riga['area'],
                    'attivita_id' => $riga['attivita_id'], 'tag' => $riga['tag'],
                ], fn ($v) => $v !== null && $v !== [])];
            })->filter()->values();
    }

    /**
     * Il testo più lungo (a parole intere) che sta in tutte le descrizioni: la condizione «descrizione contiene» della
     * regola suggerita, che così corrisponde per forza a tutti i movimenti del gruppo. Null se non arriva a quattro caratteri.
     */
    private static function testoComune(array $descrizioni): ?string
    {
        $parole = preg_split('/\s+/', trim($descrizioni[0]), -1, PREG_SPLIT_NO_EMPTY);
        $migliore = '';
        foreach (array_keys($parole) as $da) {
            for ($a = $da; $a < count($parole); $a++) {
                $parte = implode(' ', array_slice($parole, $da, $a - $da + 1));
                // Almeno una parola della controparte: la sola carta o il solo prefisso della banca prenderebbero ogni pagamento.
                if (mb_strlen($parte) > mb_strlen($migliore) && self::parole($parte) !== [] && collect($descrizioni)->every(fn ($d) => mb_stripos($d, $parte) !== false)) {
                    $migliore = $parte;
                }
            }
        }

        return mb_strlen($migliore) >= 4 ? $migliore : null;
    }

    /**
     * Le parole di una descrizione che contano per riconoscere la controparte: solo lettere, di almeno tre, senza quelle
     * generiche. Date, numeri, importi e IBAN spariscono, così le varianti mensili della stessa controparte coincidono.
     *
     * @return array<string,true>
     */
    public static function parole(string $descrizione): array
    {
        $parole = [];
        // I segnaposto del mascheratore («[nome]», «[IBAN]») non sono parole: due esempi mascherati non somigliano per «nome».
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(preg_replace('/\[[^\]]*\]/u', ' ', $descrizione)), -1, PREG_SPLIT_NO_EMPTY) as $parola) {
            if (mb_strlen($parola) >= 3 && preg_match('/^\p{L}+$/u', $parola) && ! in_array($parola, self::GENERICHE, true)) {
                $parole[$parola] = true;
            }
        }

        return $parole;
    }

    public static function causale(?string $causale): ?string
    {
        $causale = mb_strtolower(trim((string) $causale));

        return $causale === '' ? null : $causale;
    }

    /** Parole in comune su parole totali (0-1). */
    public static function somiglianza(array $a, array $b): float
    {
        $comuni = count(array_intersect_key($a, $b));

        return $comuni === 0 ? 0.0 : $comuni / (count($a) + count($b) - $comuni);
    }
}
