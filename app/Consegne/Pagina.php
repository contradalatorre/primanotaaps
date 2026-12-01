<?php

namespace App\Consegne;

use App\Models\Assegnazione;
use App\Models\Avanzamento;
use App\Models\Backup;
use App\Models\ContaDiCassa;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\ManualeSezione;
use App\Models\Menzione;
use App\Models\Movimento;
use App\Models\Passaggio;
use App\Models\PreventivoIniziativa;
use App\Models\RegistroModifica;
use App\Models\Regola;
use App\Models\User;
use App\Onboarding\Catalogo;
use Illuminate\Database\Eloquent\Builder;

/**
 * La pagina del passaggio (#70, #28), come dati e basta: testi, numeri e date, nessun modello. È ciò che alla presa in carico si fissa nell'istantanea (e si stampa nel PDF),
 * e la stessa forma si ricalcola a ogni apertura finché il passaggio è in corso (la pagina mostra i dati aggiornati). Viene in parte dal resto dell'app (stato degli esercizi e chi ha
 * confermato quale periodo, ultimo estratto e ultima riconciliazione per conto, dubbi e non confermati, ultimo backup, chi ha accesso, menzioni aperte, riepilogo di regole, manuale e
 * preventivi, timbri del nuovo) e in parte è del passaggio (casse con la conta congiunta, elementi esterni, lettera, riserve).
 */
final class Pagina
{
    /** Un estratto più vecchio di tanti giorni è un avviso: non blocca la firma (#28). */
    public const GIORNI_ESTRATTO = 15;

    public static function completa(Passaggio $passaggio): array
    {
        $passaggio->load('uscente', 'nuovo', 'avviatoDa', 'consegnatoDa', 'elementi.segnatoDa', 'riserve.creataDa');

        return [
            'generata_il' => now()->toDateTimeString(),
            'passaggio' => [
                'uscente' => $passaggio->uscente->name,
                'nuovo' => $passaggio->nuovo->name,
                'avviato_da' => $passaggio->avviatoDa->name,
                'avviato_il' => $passaggio->avviato_il->toDateTimeString(),
                'consegnato_il' => $passaggio->consegnato_il?->toDateTimeString(),
                'consegnato_da' => $passaggio->consegnatoDa?->name,
                'senza_uscente' => $passaggio->senza_uscente,
                'preso_in_carico_il' => $passaggio->preso_in_carico_il?->toDateTimeString(),
            ],
            'esercizi' => self::esercizi(),
            'conti' => self::conti($passaggio),
            'dubbi' => self::dubbi(),
            'backup' => self::backup(),
            'accessi' => self::accessi(),
            'menzioni_aperte' => self::menzioniAperte(),
            'ereditato' => self::ereditato(),
            'onboarding' => self::onboarding($passaggio->nuovo),
        ] + self::situazione($passaggio);
    }

    /**
     * Le parti che sono del passaggio e cambiano anche dopo la presa in carico: lettera, elementi esterni (si segnano passati) e riserve (si sciolgono). Dopo la presa in carico la pagina
     * mostra l'istantanea con queste riletta dal vivo: lo stato di oggi, accanto a ciò che era alla firma.
     */
    public static function situazione(Passaggio $passaggio): array
    {
        $passaggio->load('elementi.segnatoDa', 'riserve.creataDa', 'riserve.sciolta');

        return [
            'lettera' => $passaggio->lettera,
            'elementi' => $passaggio->elementi->map(fn ($e) => [
                'id' => $e->id, 'nome' => $e->nome, 'stato' => $e->stato, 'nota' => $e->nota, 'segnato_da' => $e->segnatoDa?->name, 'segnato_il' => $e->segnato_il?->toDateTimeString(),
            ])->all(),
            'riserve' => $passaggio->riserve->map(fn ($r) => [
                'id' => $r->id, 'voce' => $r->voce, 'etichetta' => Passaggi::etichettaVoce($r->voce, $passaggio), 'testo' => $r->testo, 'automatica' => $r->automatica, 'da' => $r->creataDa->name,
                'sciolta_il' => $r->sciolta_il?->toDateTimeString(), 'sciolta_da' => $r->sciolta?->name, 'nota_scioglimento' => $r->nota_scioglimento,
            ])->all(),
        ];
    }

    /**
     * Per ogni anno con movimenti: lo stato dell'esercizio e, ricavato dai movimenti confermati, chi ne ha confermato quale periodo.
     * shortcut: «il periodo» è dalla prima all'ultima data dei movimenti che la persona ha confermato nell'anno, senza dire se in mezzo ce ne sono di altri; basta a sapere a chi chiedere.
     */
    private static function esercizi(): array
    {
        $anni = Movimento::selectRaw('year(data) as anno')->distinct()->orderBy('anno')->pluck('anno')->map(fn ($a) => (int) $a);
        $confermati = Movimento::where('stato', 'confermato')->whereNotNull('confermato_da')
            ->selectRaw('year(data) as anno, confermato_da, min(data) as dal, max(data) as al, count(*) as movimenti')->groupBy('anno', 'confermato_da')->get();
        $nomi = User::whereIn('id', $confermati->pluck('confermato_da'))->pluck('name', 'id');

        return $anni->map(fn (int $anno) => [
            'anno' => $anno,
            'stato' => DatiEsercizio::per($anno)->stato,
            'confermati' => $confermati->where('anno', $anno)->map(fn ($c) => ['persona' => $nomi[$c->confermato_da], 'dal' => substr((string) $c->dal, 0, 10), 'al' => substr((string) $c->al, 0, 10), 'movimenti' => (int) $c->movimenti])->values()->all(),
            'non_confermati' => Movimento::whereYear('data', $anno)->where('stato', '!=', 'confermato')->count(),
        ])->values()->all();
    }

    /**
     * Per ogni conto aperto: dove si è riconciliato; per banca, PayPal e Satispay l'ultimo estratto con l'avviso oltre i 15 giorni; per una cassa la conta congiunta di questo passaggio.
     * La conta congiunta è una conta di cassa con i due nomi, quelli dell'uscente e del nuovo, scritta dopo l'avvio.
     */
    private static function conti(Passaggio $passaggio): array
    {
        return Conto::aperti()->orderBy('nome')->get()->map(function (Conto $conto) use ($passaggio) {
            $estratto = $conto->tipo === 'cassa' ? null : $conto->importEstratti()->where('stato', 'confermato')->latest('periodo_al')->latest('id')->first();
            $conta = $conto->tipo === 'cassa' ? $passaggio->contaCongiunta($conto) : null;

            return [
                'id' => $conto->id,
                'nome' => $conto->nome,
                'tipo' => $conto->tipo,
                'riconciliato_fino_al' => $conto->riconciliatoFinoAl()?->toDateString(),
                'ultimo_estratto_al' => $estratto?->periodo_al->toDateString(),
                'estratto_vecchio' => $conto->tipo !== 'cassa' && ($estratto === null || $estratto->periodo_al->diffInDays(today(), true) > self::GIORNI_ESTRATTO),
                'saldo' => $conto->saldoAl(today()->toDateString()),
                'conta' => $conta === null ? null : self::conta($conta),
            ];
        })->all();
    }

    private static function conta(ContaDiCassa $conta): array
    {
        return [
            'data' => $conta->data->toDateString(), 'contanti' => $conta->importo_contato, 'differenza' => $conta->differenza, 'quadra' => $conta->quadra(),
            'da' => $conta->contataDa->name, 'con' => $conta->contataCon->name,
        ];
    }

    private static function dubbi(): array
    {
        return [
            'in_dubbio' => Movimento::whereHas('note', fn (Builder $n) => $n->dubbioAperto())->count(),
            'da_confermare' => Movimento::where('stato', '!=', 'confermato')->count(),
        ];
    }

    private static function backup(): ?array
    {
        $backup = Backup::where('esito', 'riuscito')->latest('avviato_il')->latest('id')->first();

        return $backup === null ? null : ['il' => $backup->avviato_il->toDateTimeString(), 'tipo' => Backup::TIPI[$backup->tipo], 'file' => $backup->file];
    }

    /** Chi ha accesso adesso: le assegnazioni in corso, come l'elenco degli autorizzati (#27). */
    private static function accessi(): array
    {
        return Assegnazione::attive()->with('user', 'ruolo', 'conti')->get()->sortBy(fn ($a) => mb_strtolower($a->user->name))
            ->map(fn (Assegnazione $a) => ['persona' => $a->user->name, 'ruolo' => $a->ruolo->nome, 'ambito' => $a->descrizioneAmbito(), 'scade_il' => $a->scade_il?->toDateString()])->values()->all();
    }

    /** Come il riquadro «Da vedere», ma di tutti: le menzioni non ancora viste su note ancora leggibili. */
    private static function menzioniAperte(): int
    {
        return Menzione::whereNull('vista_il')->whereHas('nota', fn (Builder $n) => $n->whereNull('eliminata_il')->whereNull('oscurata_il')
            ->where('oggetto_tipo', 'movimento')->whereIn('oggetto_id', Movimento::select('id')))->count();
    }

    /** Regole, manuale e preventivi che il nuovo tesoriere eredita: quante, le ultime modifiche (dal registro) e i preventivi dell'esercizio in corso. Rivederli non è un obbligo. */
    private static function ereditato(): array
    {
        $modifiche = fn (string $tipo) => RegistroModifica::with('user')->where('oggetto_tipo', $tipo)->orderByDesc('id')->limit(5)->get()
            ->map(fn ($r) => ['il' => $r->created_at->toDateTimeString(), 'persona' => $r->user->name, 'azione' => $r->azione])->all();
        $anno = today()->year;

        return [
            'regole' => Regola::count(),
            'ultime_modifiche_regole' => $modifiche('regola'),
            'sezioni_manuale' => ManualeSezione::count(),
            'ultime_modifiche_manuale' => $modifiche('manuale'),
            'esercizio_preventivi' => $anno,
            'iniziative_con_preventivo' => PreventivoIniziativa::where('esercizio', $anno)->distinct()->count('iniziativa_id'),
        ];
    }

    /** I timbri del nuovo tesoriere e le missioni del percorso Tesoriere che gli mancano: un invito, mai un obbligo per firmare (#28). */
    private static function onboarding(User $nuovo): array
    {
        $fatte = Avanzamento::where('user_id', $nuovo->id)->whereNotNull('versione_completata')->pluck('missione')->all();
        $missioni = Catalogo::predefinito()->missioni()->where('percorso', 'tesoriere');

        return [
            'timbri' => count($fatte),
            'mancanti' => $missioni->reject(fn ($m) => in_array($m->id, $fatte, true))->map(fn ($m) => $m->titolo)->values()->all(),
        ];
    }
}
