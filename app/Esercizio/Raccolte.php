<?php

namespace App\Esercizio;

use App\Euro;
use App\Mascheratore;
use App\Models\Attivita;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\Imputazione;
use App\Models\Iniziativa;
use App\Models\LiberalitaNonMonetaria;
use App\Models\Movimento;
use App\Models\RaccoltaOccasionale;
use App\Models\RegistroModifica;
use App\Models\Tipologia;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le raccolte fondi occasionali di un esercizio (#61, #18): porta dal database a `Raccolta` (che non lo conosce) le imputazioni con voce C2, una raccolta per
 * iniziativa, la tabella tipologia → riga dello schema e i dati scritti a mano. Le imputazioni sono quelle di `Prospetto::imputazioni`: la voce C2 del Modello D e le raccolte
 * partono dalle stesse righe, quindi la quadratura dice solo ciò che davvero non torna. Le scritture passano dal blocco della riga dei dati dell'esercizio.
 */
final class Raccolte
{
    /**
     * Le raccolte dell'esercizio: ogni iniziativa con imputazioni C2, o con i dati della raccolta già scritti, o che nell'esercizio ha come predefinito l'area C e un'attività occasionale.
     * Quel che si salva con l'approvazione (`Verifiche::istantanea`) e il PDF di deposito stampa.
     *
     * @param  ?Collection<int, array>  $imputazioni  quelle di `Prospetto::imputazioni`, se chi chiama le ha già lette
     * @return array{raccolte: list<array>, quadratura: array, bloccanti: list<string>, senzaRiga: int}
     */
    public static function calcola(int $anno, bool $proposte = false, ?Collection $imputazioni = null): array
    {
        $imputazioni ??= Prospetto::imputazioni($anno, $proposte);
        $c2 = $imputazioni->filter(fn (array $r) => $r['imputazione']->area->value === 'C' && $r['voce'] === 'C2');
        $righeDello = DB::table('righe_raccolta')->where('esercizio', $anno)->pluck('riga', 'tipologia_id');

        $somma = fn (Collection $righe, string $lato) => $righe->where('lato', $lato)->sum(fn (array $r) => abs($r['imputazione']->importo));
        $senzaIniziativa = $c2->whereNull('imputazione.iniziativa_id');
        $totaleC2 = ['entrate' => $somma($c2, 'entrate'), 'uscite' => $somma($c2, 'uscite')];

        $dati = RaccoltaOccasionale::with('liberalita', 'attivitaDestinazione')->where('esercizio', $anno)->get()->keyBy('iniziativa_id');
        $predefinite = DB::table('iniziativa_esercizio')->join('attivita', 'attivita.id', '=', 'iniziativa_esercizio.attivita_id')
            ->where('iniziativa_esercizio.esercizio', $anno)->where('iniziativa_esercizio.area', 'C')->where('attivita.raccolta', 'occasionale')->pluck('iniziativa_id');
        $ids = collect([...$c2->pluck('imputazione.iniziativa_id')->filter()->all(), ...$dati->keys()->all(), ...$predefinite->all()])->unique();
        $nomi = Iniziativa::whereIn('id', $ids)->orderBy('nome')->pluck('nome', 'id');

        $raccolte = [];
        foreach ($nomi as $id => $nome) {
            $record = $dati->get($id);
            $righe = $c2->where('imputazione.iniziativa_id', $id)->map(fn (array $r) => [
                'lato' => $r['lato'], 'riga' => $r['imputazione']->tipologia_id === null ? null : $righeDello->get($r['imputazione']->tipologia_id),
                'importo' => abs($r['imputazione']->importo), 'data' => $r['imputazione']->movimento->data->toDateString(), 'conto' => $r['imputazione']->movimento->conto->riga_modello_d,
            ])->values()->all();
            $raccolte[] = ['iniziativa_id' => $id, 'nome' => $nome, 'raccolta_id' => $record?->id]
                + Raccolta::calcola($righe, $record?->liberalita->map->only(['id', 'descrizione', 'quantita', 'valore', 'criterio', 'documento'])->all() ?? [], self::dati($record));
        }

        $quadratura = Raccolta::quadratura($raccolte, $totaleC2, ['entrate' => $somma($senzaIniziativa, 'entrate'), 'uscite' => $somma($senzaIniziativa, 'uscite')]);

        return [
            'raccolte' => $raccolte, 'quadratura' => $quadratura, 'bloccanti' => Raccolta::bloccanti($raccolte, $quadratura),
            // Le imputazioni in area C che nessuna raccolta può contare: senza riga dello schema, o in C2 senza iniziativa.
            'senzaRiga' => array_sum(array_map(fn (array $r) => $r['senzaRiga']['entrate']['numero'] + $r['senzaRiga']['uscite']['numero'], $raccolte)) + $senzaIniziativa->count(),
        ];
    }

    /** Ciò che il PDF di deposito stampa: da approvato in poi la versione approvata (poi l'istantanea del deposito), altrimenti il calcolo di adesso. */
    public static function vista(int $anno, bool $proposte = false): array
    {
        return Deposito::istantanea($anno)['prospetti']['raccolte'] ?? self::calcola($anno, $proposte);
    }

    /** @return array<string, mixed> i dati a mano come li vuole `Raccolta::calcola` */
    private static function dati(?RaccoltaOccasionale $r): array
    {
        if ($r === null) {
            return [];
        }

        // Le date come testo «Y-m-d»: finiscono nell'istantanea, che è JSON.
        return ['dal' => $r->dal?->toDateString(), 'al' => $r->al?->toDateString()] + $r->only(RaccoltaOccasionale::CAMPI) + ['attivita_destinazione' => $r->attivitaDestinazione?->nome];
    }

    /**
     * Dopo il deposito niente si scrive (`controllaNonDepositato`); dopo l'approvazione nemmeno, a differenza dei movimenti: il PDF di deposito stampa la versione approvata,
     * e ciò che si scrivesse adesso resterebbe fuori dall'allegato mentre la pagina lo mostrerebbe. Per completare la relazione si riapre l'esercizio.
     */
    private static function controllaScrivibile(DatiEsercizio $dati, int $anno): void
    {
        DatiEsercizio::controllaNonDepositato([$anno], 'esercizio');
        if ($dati->approvato()) {
            throw ValidationException::withMessages(['esercizio' => "L'esercizio $anno è approvato: il PDF di deposito stampa la versione approvata, quindi le raccolte non si cambiano più. Per completare la relazione l'Amministratore riapre l'esercizio."]);
        }
    }

    /**
     * Salva i dati a mano di una raccolta (la crea se manca), finché l'esercizio è aperto.
     *
     * @param  array<string, mixed>  $campi  i campi di `RaccoltaOccasionale::CAMPI`, già convalidati
     */
    public static function salva(User $utente, int $anno, int $iniziativa, array $campi): RaccoltaOccasionale
    {
        return DatiEsercizio::sottoBlocco($utente, $anno, function (DatiEsercizio $dati) use ($utente, $anno, $iniziativa, $campi) {
            self::controllaScrivibile($dati, $anno);
            $raccolta = RaccoltaOccasionale::firstOrNew(['iniziativa_id' => $iniziativa, 'esercizio' => $anno]);
            $prima = $raccolta->exists ? $raccolta->istantanea() : null;
            // Come per le liberalità (#94, #65): il testo libero finisce nel PDF di deposito e lo vede chi ha `vedere` senza mascheratura.
            $mascheratore = Mascheratore::degliUtenti();
            $raccolta->fill(array_merge($campi, array_map(fn ($testo) => $testo === null ? null : $mascheratore->maschera($testo), array_intersect_key($campi, array_flip(RaccoltaOccasionale::TESTI)))))->save();
            if ($prima !== $raccolta->refresh()->istantanea()) {
                RegistroModifica::registra($utente, $raccolta, $prima === null ? 'creato' : 'modificato', $prima, $raccolta->istantanea());
            }

            return $raccolta;
        });
    }

    /** @param  array{descrizione: string, quantita: int, valore: int, criterio: string, documento: string}  $campi */
    public static function aggiungiLiberalita(User $utente, int $anno, int $iniziativa, array $campi): LiberalitaNonMonetaria
    {
        return DatiEsercizio::sottoBlocco($utente, $anno, function (DatiEsercizio $dati) use ($utente, $anno, $iniziativa, $campi) {
            self::controllaScrivibile($dati, $anno);
            $raccolta = RaccoltaOccasionale::firstOrCreate(['iniziativa_id' => $iniziativa, 'esercizio' => $anno]);
            // Il prospetto della raccolta finisce nel PDF di deposito e lo vede chi ha `vedere` senza mascheratura: i testi liberi si mascherano qui (#94, #65).
            $mascheratore = Mascheratore::degliUtenti();
            $riga = $raccolta->liberalita()->create(array_merge($campi, array_map($mascheratore->maschera(...), array_intersect_key($campi, ['descrizione' => 1, 'documento' => 1]))));
            RegistroModifica::registra($utente, $raccolta, 'liberalita_aggiunta', null, ['esercizio' => $anno, 'liberalita' => self::testo($riga)]);

            return $riga;
        });
    }

    public static function eliminaLiberalita(User $utente, int $anno, int $iniziativa, int $riga): void
    {
        DatiEsercizio::sottoBlocco($utente, $anno, function (DatiEsercizio $dati) use ($utente, $anno, $iniziativa, $riga) {
            self::controllaScrivibile($dati, $anno);
            $raccolta = RaccoltaOccasionale::where('iniziativa_id', $iniziativa)->where('esercizio', $anno)->first();
            $liberalita = $raccolta?->liberalita()->whereKey($riga)->first();
            if ($liberalita === null) {
                throw ValidationException::withMessages(['liberalita' => 'Quella liberalità non c’è più.']);
            }
            $testo = self::testo($liberalita);
            $liberalita->delete();
            RegistroModifica::registra($utente, $raccolta, 'liberalita_tolta', ['esercizio' => $anno, 'liberalita' => $testo], null);
        });
    }

    /**
     * La tabella tipologia → riga dello schema delle raccolte (#61, #89): per esercizio come la tabella delle voci, si scrive dalla sua pagina con `gestire_esercizio` (come i dati della
     * raccolta che alimenta), non dopo l'approvazione né il deposito. `$riga` nulla toglie la riga. Un esercizio non ancora aperto non si cambia: `Apertura::apri` la copia dal precedente
     * e una riga già scritta la farebbe fermare sulla chiave unica (esercizio, tipologia).
     */
    public static function impostaRiga(User $utente, int $anno, int $tipologia, ?string $riga): void
    {
        DatiEsercizio::sottoBlocco($utente, $anno, function (DatiEsercizio $dati) use ($utente, $anno, $tipologia, $riga) {
            self::controllaScrivibile($dati, $anno);
            if (Apertura::sorgente($anno) !== null) {
                throw ValidationException::withMessages(['esercizio' => "L'esercizio $anno non è ancora aperto: la tabella delle righe si copia dall'esercizio precedente con l'apertura, e solo dopo si cambia."]);
            }
            $verso = Tipologia::findOrFail($tipologia)->verso;
            if ($riga !== null && ! array_key_exists($riga, $verso === 'entrata' ? Raccolta::PROVENTI : Raccolta::ONERI)) {
                throw ValidationException::withMessages(['riga' => $verso === 'entrata' ? 'Una entrata va in una riga dei proventi.' : 'Una uscita va in una riga degli oneri.']);
            }
            $chiave = ['esercizio' => $anno, 'tipologia_id' => $tipologia];
            // Come la tabella delle voci (`Riclassificazione`): una riga che serve non si toglie. Si bloccano conti e movimenti dell'anno prima di leggere le imputazioni (MySQL, REPEATABLE READ),
            // nell'ordine di `Deposito::deposita`, e si guarda alle imputazioni C2 vere, quelle dell'attività di raccolta occasionale (#89, #91).
            if ($riga === null) {
                Conto::orderBy('id')->lockForUpdate()->get(['id']);
                $movimenti = Movimento::whereBetween('data', ["$anno-01-01", "$anno-12-31"])->orderBy('id')->lockForUpdate()->pluck('id');
            }
            $prima = DB::table('righe_raccolta')->where($chiave)->lockForUpdate()->value('riga');
            if ($prima === $riga) {
                return;
            }
            if ($riga === null) {
                $usi = Imputazione::whereIn('movimento_id', $movimenti)->where('area', 'C')->where('tipologia_id', $tipologia)
                    ->whereIn('attivita_id', Attivita::where('raccolta', 'occasionale')->select('id'))->lockForUpdate()->count();
                if ($usi > 0) {
                    throw ValidationException::withMessages(['riga' => "Nel $anno $usi ".($usi === 1 ? 'imputazione di una raccolta occasionale usa' : 'imputazioni di raccolte occasionali usano').' questa tipologia: la riga non si toglie finché serve. Riclassifica prima quei movimenti.']);
                }
            }
            $riga === null ? DB::table('righe_raccolta')->where($chiave)->delete() : DB::table('righe_raccolta')->updateOrInsert($chiave, ['riga' => $riga]);
            RegistroModifica::create([
                'user_id' => $utente->id, 'oggetto_tipo' => 'esercizio', 'oggetto_id' => $anno, 'azione' => $riga === null ? 'riga_raccolta_tolta' : 'riga_raccolta_impostata',
                'prima' => ['tipologia_id' => $tipologia, 'riga' => $prima], 'dopo' => ['tipologia_id' => $tipologia, 'riga' => $riga],
            ]);
        });
    }

    /** La liberalità in una riga di testo per il registro. */
    private static function testo(LiberalitaNonMonetaria $l): string
    {
        return $l->descrizione.' · '.$l->quantita.' · '.Euro::formatta($l->valore).' € · '.$l->criterio.' · '.$l->documento;
    }
}
