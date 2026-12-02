<?php

namespace Tests\Feature;

use App\Esercizio\Prospetto;
use App\Models\Attivita;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\EsempioClassificazione;
use App\Models\Imputazione;
use App\Models\Iniziativa;
use App\Models\Movimento;
use App\Models\NotaEsercizio;
use App\Models\RegistroModifica;
use App\Models\Tipologia;
use App\Models\User;
use App\Models\VersioneEsercizio;
use App\Note;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * La conferma dell'anonimizzazione di un esercizio (#69, #27): importi e classificazione restano, la controparte resta il suo tipo, i nomi spariscono da descrizioni,
 * giustificativi, note e registro delle modifiche. L'istantanea del deposito non si tocca. Nomi inventati.
 */
class AnonimizzazioneEsercizioTest extends TestCase
{
    use RefreshDatabase;

    private const NOME = 'Giulia Bianchi';

    private User $admin;

    private User $tesoriere;

    private Movimento $vecchio;

    private Movimento $eliminato;

    private Movimento $recente;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-10 10:00');
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Verdi']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Neri']);
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]); // il dizionario del mascheratore sono gli utenti

        $cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
        $this->vecchio = Movimento::factory()->create(['conto_id' => $cassa->id, 'verso' => 'uscita', 'importo' => 5000, 'data' => '2016-06-02', 'inserito_da' => $this->tesoriere->id,
            'stato' => 'confermato', 'descrizione' => 'Rimborso benzina a '.self::NOME, 'tipo_controparte' => 'socio', 'causale' => 'BONIFICO']);
        $this->eliminato = Movimento::factory()->create(['conto_id' => $cassa->id, 'verso' => 'uscita', 'importo' => 700, 'data' => '2016-09-09', 'inserito_da' => $this->tesoriere->id,
            'descrizione' => 'Caffè per '.self::NOME, 'motivazione_eliminazione' => 'Doppione, lo ha già pagato '.self::NOME, 'eliminato_il' => '2016-09-10', 'eliminato_da' => $this->tesoriere->id]);
        $this->recente = Movimento::factory()->create(['conto_id' => $cassa->id, 'verso' => 'uscita', 'importo' => 900, 'data' => '2017-02-02', 'inserito_da' => $this->tesoriere->id, 'descrizione' => 'Ghiaccio da '.self::NOME]);

        $this->vecchio->giustificativi()->create(['riferimento' => 'Ricevuta di '.self::NOME]);
        Imputazione::create([
            'movimento_id' => $this->vecchio->id, 'importo' => 5000, 'area' => 'A', 'tipologia_id' => Tipologia::where('nome', 'Acquisti per la somministrazione')->firstOrFail()->id,
            'iniziativa_id' => Iniziativa::where('nome', 'Festa della Torre')->firstOrFail()->id, 'attivita_id' => Attivita::where('nome', 'Lettera i (art. 5 CTS)')->firstOrFail()->id,
        ]);
        // Il registro delle modifiche, come lo scrivono le azioni vere, e una nota con la sua menzione.
        RegistroModifica::registra($this->tesoriere, $this->vecchio, 'modificato', null, $this->vecchio->istantanea(), 'Corretto il nome di '.self::NOME);
        Note::scrivi($this->tesoriere, $this->vecchio, 'Chiedere conferma a '.self::NOME.' @Anna Verdi', false);
        Note::scrivi($this->tesoriere, $this->recente, 'Pagato da '.self::NOME, false);
    }

    private function conferma(int $anno = 2016, ?User $chi = null, bool $riautenticato = true)
    {
        $riautenticato || $this->flushSession();

        return $this->actingAs($chi ?? $this->admin)->withSession($riautenticato ? ['auth.password_confirmed_at' => now()->unix()] : [])->post(route('anonimizzazione.conferma', $anno));
    }

    /** Tutto il registro delle modifiche, in un testo solo: se c'è un nome, lo si trova qui. */
    private function registro(): string
    {
        return DB::table('registro_modifiche')->get()->map(fn ($r) => json_encode($r))->join("\n");
    }

    public function test_la_conferma_tiene_importi_e_classificazione_e_toglie_i_nomi_dai_movimenti(): void
    {
        $modelloD = Prospetto::modelloD(2016);

        $this->conferma()->assertRedirect(route('dati-personali'))->assertSessionHas('ok');

        $m = $this->vecchio->fresh();
        $this->assertSame([5000, 'uscita', 'confermato', 'socio', '2016-06-02', 'BONIFICO'], [$m->importo, $m->verso, $m->stato, $m->tipo_controparte, $m->data->toDateString(), $m->causale]);
        $this->assertSame('Rimborso benzina a [nome]', $m->descrizione);
        $this->assertSame(['Ricevuta di [nome]'], $m->giustificativi()->pluck('riferimento')->all());
        $this->assertSame(1, $m->imputazioni()->count());
        $this->assertSame($modelloD, Prospetto::modelloD(2016)); // i prospetti non cambiano
        $this->assertSame('Caffè per [nome]', Movimento::withTrashed()->find($this->eliminato->id)->descrizione);
        $this->assertSame('Doppione, lo ha già pagato [nome]', Movimento::withTrashed()->find($this->eliminato->id)->motivazione_eliminazione);
    }

    public function test_le_note_si_cancellano_con_le_menzioni_e_i_nomi_escono_dal_registro_di_quei_movimenti(): void
    {
        $note = $this->vecchio->note()->pluck('id')->all();
        $this->assertSame(1, DB::table('menzioni')->count());

        $this->conferma();

        $this->assertSame(0, $this->vecchio->note()->count());
        $this->assertSame(0, DB::table('menzioni')->count()); // la menzione era sulla nota cancellata
        $suoi = DB::table('registro_modifiche')->where(fn ($q) => $q->where('oggetto_tipo', 'movimento')->whereIn('oggetto_id', [$this->vecchio->id, $this->eliminato->id])
            ->orWhere(fn ($q) => $q->where('oggetto_tipo', 'nota')->whereIn('oggetto_id', $note)))->get();
        $this->assertGreaterThanOrEqual(2, $suoi->count()); // la modifica del movimento e la nota scritta
        $testo = $suoi->map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE))->join("\n");
        $this->assertStringNotContainsString('Bianchi', $testo);
        $this->assertStringNotContainsString('Giulia', $testo);
        $riga = RegistroModifica::where('oggetto_tipo', 'movimento')->where('oggetto_id', $this->vecchio->id)->where('azione', 'modificato')->sole();
        $this->assertSame('Rimborso benzina a [nome]', $riga->dopo['descrizione']);
        $this->assertSame('Ricevuta di [nome]', $riga->dopo['giustificativi']);
        $this->assertSame('Corretto il nome di [nome]', $riga->motivazione);
        $this->assertNull(RegistroModifica::where('oggetto_tipo', 'nota')->where('oggetto_id', $note[0])->sole()->dopo['testo']);
        // Il registro di un altro esercizio resta com'è.
        $this->assertStringContainsString('Pagato da '.self::NOME, $this->registro());
    }

    public function test_le_note_dell_esercizio_perdono_i_nomi_nel_testo_e_nei_dati_di_partenza_anche_se_il_modello_non_le_modifica(): void
    {
        $nota = fn (int $anno) => NotaEsercizio::create(['esercizio' => $anno, 'user_id' => $this->tesoriere->id, 'modello' => 'test', 'testo' => 'Rimborso a '.self::NOME,
            'dati_partenza' => ['dubbi' => [['descrizione' => 'Benzina a '.self::NOME, 'importo' => 5000]], 'totali' => [['iniziativa' => 'Festa', 'importo' => 10000]]]]);
        $vecchia = $nota(2016);
        $altra = $nota(2017);

        $this->conferma()->assertSessionHasNoErrors();

        $vecchia->refresh();
        $this->assertSame('Rimborso a [nome]', $vecchia->testo);
        $this->assertEquals(['dubbi' => [['descrizione' => 'Benzina a [nome]', 'importo' => 5000]], 'totali' => [['iniziativa' => 'Festa', 'importo' => 10000]]], $vecchia->dati_partenza);
        $this->assertSame('Rimborso a '.self::NOME, $altra->fresh()->testo); // un altro esercizio resta com'è
    }

    public function test_la_conferma_va_nel_registro_delle_modifiche_e_segna_l_esercizio(): void
    {
        $this->conferma();

        $dati = DatiEsercizio::per(2016);
        $this->assertNotNull($dati->anonimizzato_il);
        $this->assertSame($this->admin->id, $dati->anonimizzato_da);
        $riga = RegistroModifica::where('azione', 'anonimizzazione')->sole();
        $this->assertSame([$this->admin->id, 'esercizio', 2016], [$riga->user_id, $riga->oggetto_tipo, $riga->oggetto_id]);
        $this->assertSame(2016, $riga->dopo['esercizio']);
        $this->assertSame(2, $riga->dopo['movimenti']); // anche l'eliminato
        $this->assertSame(1, $riga->dopo['note_cancellate']);
        $this->actingAs($this->admin)->get(route('registro'))->assertOk()->assertSee('ha anonimizzato');
    }

    public function test_un_esercizio_depositato_resta_com_e_l_istantanea_del_deposito_non_si_tocca(): void
    {
        $istantanea = ['esercizio' => 2016, 'versione' => 1, 'predisposto_da' => 'Tina Neri', 'prospetti' => ['modello_d' => ['totale' => 5000]]];
        DatiEsercizio::sottoBlocco($this->admin, 2016, fn (DatiEsercizio $d) => $d->forceFill(['stato' => 'depositato', 'versione' => 1])->save());
        VersioneEsercizio::create(['esercizio' => 2016, 'numero' => 1, 'approvata_il' => '2017-05-01', 'criterio_secondarieta' => 'A', 'esito_secondarieta' => 'rispettato', 'stato_2bis' => 'pareggio',
            'istantanea' => ['modello_d' => ['totale' => 5000]], 'depositata_il' => '2017-06-01', 'istantanea_deposito' => $istantanea]);

        $this->conferma()->assertRedirect(route('dati-personali'));

        $this->assertSame('depositato', DatiEsercizio::per(2016)->stato); // la conferma non è una riapertura
        $versione = VersioneEsercizio::vigente(2016);
        $this->assertEquals($istantanea, $versione->istantanea_deposito);
        $this->assertSame(['modello_d' => ['totale' => 5000]], $versione->istantanea);
        $this->assertSame('Rimborso benzina a [nome]', $this->vecchio->fresh()->descrizione); // i movimenti di un esercizio depositato si anonimizzano comunque
    }

    public function test_la_pagina_propone_l_esercizio_e_dopo_la_conferma_lo_elenca_tra_quelli_anonimizzati(): void
    {
        $this->actingAs($this->admin)->get(route('dati-personali'))->assertOk()->assertSee('Anonimizza l’esercizio 2016')->assertSee('2 movimenti')->assertDontSee('Già anonimizzati');

        $this->conferma();

        $this->actingAs($this->admin)->get(route('dati-personali'))->assertOk()->assertDontSee('Anonimizza l’esercizio 2016')
            ->assertSee('Già anonimizzati')->assertSee('Esercizio 2016: il 10/02/2027 da Anna Verdi');
    }

    public function test_il_pulsante_chiede_conferma_perche_non_si_disfa(): void
    {
        $this->actingAs($this->admin)->get(route('dati-personali'))->assertOk()->assertSee('onsubmit="return confirm(\'Anonimizzare l’esercizio 2016?', false);
    }

    public function test_non_tocca_gli_altri_esercizi(): void
    {
        $this->conferma();

        $this->assertSame('Ghiaccio da '.self::NOME, $this->recente->fresh()->descrizione);
        $this->assertSame(1, $this->recente->note()->count());
    }

    public function test_un_esercizio_non_ancora_finito_da_dieci_anni_si_rifiuta(): void
    {
        $this->conferma(2017)->assertSessionHasErrors('anno'); // il 2017 compie dieci anni a fine anno

        $this->assertSame('Ghiaccio da '.self::NOME, $this->recente->fresh()->descrizione);
        $this->assertNull(DatiEsercizio::per(2017)->anonimizzato_il);
    }

    public function test_un_esercizio_senza_movimenti_si_rifiuta(): void
    {
        $this->conferma(2015)->assertSessionHasErrors('anno');

        $this->assertSame(0, RegistroModifica::where('azione', 'anonimizzazione')->count());
        $this->assertDatabaseMissing('dati_esercizio', ['esercizio' => 2015]); // un anno sbagliato non lascia una riga vuota
    }

    public function test_una_seconda_conferma_non_rifa_niente_e_non_scrive_un_altra_riga(): void
    {
        $this->conferma();
        $this->conferma()->assertSessionHasErrors('anno');

        $this->assertSame(1, RegistroModifica::where('azione', 'anonimizzazione')->count());
    }

    public function test_e_dell_amministratore_e_chiede_la_riautenticazione(): void
    {
        $this->conferma(2016, $this->tesoriere)->assertForbidden();
        $this->conferma(2016, $this->admin, false)->assertRedirect(route('riautentica'));

        $this->assertSame('Rimborso benzina a '.self::NOME, $this->vecchio->fresh()->descrizione);
        $this->assertNull(DatiEsercizio::per(2016)->anonimizzato_il);
    }

    public function test_un_amministratore_con_l_assegnazione_scaduta_non_conferma(): void
    {
        $scaduto = $this->utenteCon('Amministratore', ['scade_il' => '2027-02-09'], ['name' => 'Paolo Rossi']);

        $this->conferma(2016, $scaduto)->assertForbidden();
        $this->assertNull(DatiEsercizio::per(2016)->anonimizzato_il);
    }

    public function test_anche_la_motivazione_della_forzatura_perde_i_nomi(): void
    {
        DB::table('imputazioni')->where('movimento_id', $this->vecchio->id)->update(['natura_forzata' => true, 'forzatura_motivazione' => 'Lo ha chiesto '.self::NOME]);

        $this->conferma();

        $this->assertSame('Lo ha chiesto [nome]', DB::table('imputazioni')->where('movimento_id', $this->vecchio->id)->value('forzatura_motivazione'));
    }

    public function test_gli_esempi_di_classificazione_dell_anno_si_rimascherano_gli_altri_anni_no(): void
    {
        $esempio = fn (string $data) => EsempioClassificazione::create(['verso' => 'uscita', 'causale' => 'BONIFICO', 'descrizione' => 'Rimborso a '.self::NOME, 'data' => $data, 'importo' => 5000, 'area' => 'E',
            'tipologia_id' => Tipologia::where('nome', 'Utenze')->firstOrFail()->id])->id;
        $vecchio = $esempio('2016-03-03');
        $recente = $esempio('2017-03-03');

        $this->conferma();

        $this->assertSame('Rimborso a [nome]', EsempioClassificazione::find($vecchio)->descrizione);
        $this->assertSame('Rimborso a '.self::NOME, EsempioClassificazione::find($recente)->descrizione);
    }
}
