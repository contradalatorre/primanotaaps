<?php

namespace Tests\Feature;

use App\Esercizio\Deposito;
use App\Models\Attivita;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\ImpostazioniAssociazione;
use App\Models\Imputazione;
use App\Models\Iniziativa;
use App\Models\ManualeSezione;
use App\Models\Movimento;
use App\Models\NotaEsercizio;
use App\Models\Ruolo;
use App\Models\Tipologia;
use App\Models\User;
use App\Note;
use App\Onboarding\Prova;
use App\SuggerimentiAi;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use ReflectionProperty;
use Tests\TestCase;

/** I pareri dell'AI sui test dell'esercizio (#67, #17). Nessuna chiamata vera: il client HTTP è simulato. Dati inventati. */
class ParereAiEsercizioTest extends TestCase
{
    use RefreshDatabase;

    private User $tesoriere;

    private Conto $cassa;

    private Iniziativa $festa;

    private Attivita $letteraI;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-01 10:00');
        config(['services.anthropic.key' => 'chiave-inventata']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Verdi']);
        $this->cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
        $this->festa = Iniziativa::where('nome', 'Festa della Torre')->firstOrFail();
        $this->letteraI = Attivita::where('nome', 'Lettera i (art. 5 CTS)')->firstOrFail();
    }

    private function imputa(string $verso, int $importo, string $tipologia, string $area, array $campi = [], array $movimento = [], string $data = '2026-03-01'): Imputazione
    {
        $m = Movimento::factory()->create($movimento + [
            'conto_id' => $this->cassa->id, 'verso' => $verso, 'importo' => $importo, 'data' => $data, 'inserito_da' => $this->tesoriere->id,
            'stato' => 'confermato', 'confermato_il' => now(), 'confermato_da' => $this->tesoriere->id,
        ]);

        return Imputazione::create($campi + ['movimento_id' => $m->id, 'importo' => $importo, 'area' => $area, 'tipologia_id' => Tipologia::where('nome', $tipologia)->firstOrFail()->id]);
    }

    /** La Festa della Torre in A7: 100,00 di corrispettivi contro `$costiA` di costi di area A (con 80,00 il 2-bis non è rispettato, con 300,00 sì). */
    private function esercizio(int $costiA): void
    {
        $this->imputa('entrata', 10000, 'Corrispettivi da terzi', 'A', ['iniziativa_id' => $this->festa->id, 'attivita_id' => $this->letteraI->id]);
        $this->imputa('uscita', $costiA, 'Utenze', 'A');
    }

    private function risposta(?array $rischi = null): PromiseInterface
    {
        return Http::response($this->corpoRisposta($rischi));
    }

    private function corpoRisposta(?array $rischi = null): array
    {
        $rischi ??= [
            ['ordine' => 2, 'tipo' => 'leva_gestionale', 'titolo' => 'Costi della prossima festa', 'commento' => 'Raccogliere tutti i costi nell’iniziativa.', 'sezione_manuale' => null],
            ['ordine' => 1, 'tipo' => 'rischio_interpretativo', 'titolo' => 'Festa in A7 o in C', 'commento' => 'La scelta va confermata con il commercialista.', 'sezione_manuale' => ManualeSezione::orderBy('id')->value('codice')],
        ];

        return [
            'id' => 'msg_inventato', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => json_encode([
                'riassunto' => 'Il test dell’area A non è rispettato di poco.',
                'scenari' => [['scenario' => 'Festa della Torre in C', 'commento' => 'Con la Festa in C il test dell’area A regge.']],
                'rischi' => $rischi,
            ])]],
            'usage' => ['input_tokens' => 3000, 'output_tokens' => 800, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 6000],
        ];
    }

    private function chiedi(?User $utente = null)
    {
        return $this->actingAs($utente ?? $this->tesoriere)->post('/esercizi/2026/test/parere-ai');
    }

    /** Il JSON dei dati che l'app manda all'AI, dal corpo della richiesta. */
    private function dati(Request $richiesta): array
    {
        $contenuto = $richiesta->data()['messages'][0]['content'];

        return json_decode(substr($contenuto, strpos($contenuto, '{')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_con_tutti_i_test_rispettati_non_c_e_il_pulsante_e_la_richiesta_e_rifiutata(): void
    {
        $this->httpDaCapo(null);
        $this->esercizio(costiA: 30000);

        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertOk()->assertDontSeeText('Chiedi un parere all’AI');
        $this->chiedi()->assertRedirect()->assertSessionHasErrors('parere');

        Http::assertNothingSent();
        $this->assertSame(0, NotaEsercizio::count());
    }

    public function test_con_un_test_non_rispettato_il_pulsante_c_e_solo_per_chi_puo_chiedere_i_suggerimenti(): void
    {
        $this->esercizio(costiA: 8000);

        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertOk()->assertSeeText('Chiedi un parere all’AI');
        $lettore = $this->utenteCon('Lettore esterno');
        $this->actingAs($lettore)->get('/esercizi/2026/test')->assertOk()->assertDontSeeText('Chiedi un parere all’AI');
        $this->httpDaCapo(null);
        $this->chiedi($lettore)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_un_esercizio_depositato_non_si_chiede(): void
    {
        $this->httpDaCapo(null);
        $this->esercizio(costiA: 8000);
        DatiEsercizio::updateOrCreate(['esercizio' => 2026], ['criterio_riparto' => 'ricavi', 'figurativi_dichiarati' => false, 'stato' => 'depositato']);

        $this->chiedi()->assertSessionHasErrors('parere');

        Http::assertNothingSent();
    }

    public function test_alla_richiesta_arrivano_totali_e_movimenti_dubbi_mascherati_e_degli_altri_esercizi_solo_i_totali(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        User::factory()->create(['name' => 'Mario Rossi']);
        $this->esercizio(costiA: 8000);
        $dubbio = $this->imputa('entrata', 2500, 'Corrispettivi da terzi', 'A', [], ['descrizione' => 'BONIFICO DA Mario Rossi IBAN IT60X0542811101000000123456 serata', 'causale' => 'Bonifico a favore di Mario Rossi']);
        Note::scrivi($this->tesoriere, $dubbio->movimento, 'Nota riservata: dubbio su Pulcinella', true);
        // Il 2025 ha la sua tabella delle voci (copiata dal 2026), così il suo movimento conta nei totali.
        DB::table('voci_modello_d')->where('esercizio', 2026)->get()->each(fn ($v) => DB::table('voci_modello_d')->insert(['esercizio' => 2025] + collect($v)->except(['id', 'esercizio'])->all()));
        $this->imputa('entrata', 7700, 'Corrispettivi da terzi', 'A', [], ['descrizione' => 'MOVIMENTO-DEL-2025-RISERVATO'], '2025-04-01');
        $altro = $this->imputa('uscita', 1, 'Utenze', 'E', [], ['descrizione' => 'Spesa minuscola senza importanza']);

        $this->chiedi()->assertRedirect()->assertSessionHas('ok');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $richiesta) use ($altro) {
            $corpo = $richiesta->body();
            foreach (['Mario', 'Rossi', 'IT60X0542811101000000123456', 'Pulcinella', 'MOVIMENTO-DEL-2025', 'Tina', 'Verdi', 'Spesa minuscola'] as $riservato) {
                $this->assertStringNotContainsString($riservato, $corpo);
            }
            $inviata = $richiesta->data();
            $this->assertSame('claude-opus-5-5', $inviata['model']);
            $this->assertArrayNotHasKey('temperature', $inviata);
            $this->assertSame('json_schema', $inviata['output_config']['format']['type']);
            $this->assertEqualsCanonicalizing(['rischi', 'riassunto', 'scenari'], $inviata['output_config']['format']['schema']['required']);
            $dati = $this->dati($richiesta);

            // I valori dei test, in centesimi interi.
            $this->assertSame('non_rispettato', $dati['test']['area_a_2bis']['esito']);
            $this->assertSame(12500, $dati['test']['area_a_2bis']['corrispettivi']);
            $this->assertGreaterThanOrEqual(8000, $dati['test']['area_a_2bis']['costi']);
            // I totali per area, attività, iniziativa e tipologia.
            $this->assertSame(
                ['area' => 'A', 'attivita' => 'Lettera i (art. 5 CTS)', 'iniziativa' => 'Festa della Torre', 'lato' => 'entrate', 'tipologia' => 'Corrispettivi da terzi', 'importo' => 10000],
                collect($dati['totali'])->firstWhere('iniziativa', 'Festa della Torre'),
            );
            // Il movimento dubbio c'è, mascherato e senza il testo della nota; quello di poco conto no.
            $dubbi = collect($dati['movimenti'])->where('motivo', 'dubbio');
            $this->assertCount(1, $dubbi);
            $this->assertSame(2500, $dubbi->first()['importo']);
            $this->assertStringContainsString('[nome]', $dubbi->first()['descrizione']);
            $this->assertNotContains($altro->movimento->id, collect($dati['movimenti'])->pluck('id')->all());
            // Degli altri esercizi solo i totali.
            $altri = collect($dati['altri_esercizi'])->firstWhere('etichetta', '2025');
            $this->assertSame(7700, $altri['entrate']);
            $this->assertArrayNotHasKey('movimenti', $altri);

            return true;
        });
    }

    public function test_le_forzature_vanno_senza_la_motivazione_e_senza_chi_le_ha_fatte(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        User::factory()->create(['name' => 'Mario Rossi']);
        $this->esercizio(costiA: 8000);
        $forzata = $this->imputa('entrata', 3000, 'Corrispettivi da terzi', 'A', [], ['descrizione' => 'Incasso da Mario Rossi']);
        $forzata->forceFill(['natura_forzata' => false, 'forzatura_motivazione' => 'Così ha detto Giuseppe Esposito al telefono', 'forzatura_da' => $this->tesoriere->id, 'forzatura_il' => now(), 'forzatura_ingressi' => []])->save();

        $this->chiedi();

        Http::assertSent(function (Request $richiesta) {
            // Il testo libero della motivazione può nominare chi il dizionario non conosce: non esce.
            foreach (['Mario Rossi', 'Esposito', 'Giuseppe', 'Tina'] as $riservato) {
                $this->assertStringNotContainsString($riservato, $richiesta->body());
            }
            $forzature = $this->dati($richiesta)['forzature'];
            $this->assertCount(1, $forzature);
            $this->assertSame(3000, $forzature[0]['importo']);
            $this->assertFalse($forzature[0]['commerciale']);
            $this->assertStringContainsString('[nome]', $forzature[0]['descrizione']);

            return true;
        });
    }

    public function test_un_test_vicino_alla_soglia_basta_per_chiedere_il_parere(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 12000); // corrispettivi 100,00 contro costi 120,00: il 2-bis regge, ma oltre l'80% del limite

        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertOk()->assertSeeText('Chiedi un parere all’AI');
        $this->chiedi()->assertSessionHas('ok');

        Http::assertSent(fn (Request $richiesta) => $this->dati($richiesta)['test']['area_a_2bis']['esito'] === 'vicino');
    }

    public function test_lo_scenario_della_festa_in_c_lo_calcola_l_app_e_non_cambia_nulla(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 8000);
        $registro = DB::table('registro_modifiche')->count();

        $this->chiedi()->assertSessionHas('ok');

        Http::assertSent(function (Request $richiesta) {
            $scenario = $this->dati($richiesta)['scenari'][0];
            $this->assertSame('Festa della Torre', $scenario['iniziativa']);
            $this->assertSame(['da' => 'A', 'a' => 'C'], ['da' => $scenario['da'], 'a' => $scenario['a']]);
            $this->assertArrayNotHasKey('non_calcolabile', $scenario);
            // L'esito del 2-bis cambia da non rispettato a rispettato: lo dice l'app, con gli importi in centesimi.
            $esito = collect($scenario['esiti'])->first(fn (array $e) => str_contains($e['etichetta'], '2-bis'));
            $this->assertSame(['non_rispettato', 'rispettato'], [$esito['prima'], $esito['dopo']]);
            $this->assertNotEmpty($scenario['voci']);
            $this->assertContainsOnlyInt(array_filter(array_merge(array_column($scenario['voci'], 'prima'), array_column($scenario['voci'], 'dopo')), fn ($v) => $v !== null));

            return true;
        });
        // L'AI e l'anteprima non applicano nulla: la Festa resta in A, e nessuna riga nel registro oltre alla nota.
        $this->assertSame('A', $this->festa->refresh()->predefinitiPer(2026)->area->value);
        $this->assertSame('A', Imputazione::where('iniziativa_id', $this->festa->id)->first()->area->value);
        $this->assertSame($registro + 1, DB::table('registro_modifiche')->count());
    }

    public function test_senza_le_righe_dell_area_c_lo_scenario_dice_perche_non_si_calcola(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 8000);
        DB::table('voci_modello_d')->where('esercizio', 2026)->where('area', 'C')->delete();

        $this->chiedi()->assertSessionHas('ok');

        Http::assertSent(function (Request $richiesta) {
            $scenario = $this->dati($richiesta)['scenari'][0];
            $this->assertStringContainsString('tabella delle voci', $scenario['non_calcolabile']);
            $this->assertArrayNotHasKey('esiti', $scenario);

            return true;
        });
    }

    public function test_senza_il_permesso_di_riclassificare_lo_scenario_non_si_calcola_ma_il_parere_si_chiede(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 8000);
        $ruolo = Ruolo::create(['nome' => 'Solo AI', 'permessi' => ['vedere', 'chiedere_suggerimenti_ai']]);

        $this->chiedi($this->utenteCon($ruolo))->assertSessionHas('ok');

        Http::assertSent(fn (Request $richiesta) => str_contains($this->dati($richiesta)['scenari'][0]['non_calcolabile'], 'riclassificare'));
    }

    public function test_la_risposta_si_salva_come_nota_dell_esercizio_con_autore_data_e_dati_di_partenza(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 8000);

        $this->chiedi()->assertRedirect()->assertSessionHas('ok');

        $nota = NotaEsercizio::sole();
        $this->assertSame(2026, $nota->esercizio);
        $this->assertSame($this->tesoriere->id, $nota->user_id);
        $this->assertSame('2026-06-01 10:00:00', $nota->created_at->toDateTimeString());
        $this->assertNull($nota->archiviata_il);
        $this->assertSame(10000, collect($nota->dati_partenza['totali'])->firstWhere('iniziativa', 'Festa della Torre')['importo']);
        // I rischi sono ordinati dal più importante, e le leve gestionali sono etichettate come tali.
        $this->assertLessThan(strpos($nota->testo, 'Costi della prossima festa'), strpos($nota->testo, 'Festa in A7 o in C'));
        $this->assertStringContainsString('Leva gestionale', $nota->testo);
        $this->assertStringContainsString('Con la Festa in C il test dell’area A regge.', $nota->testo);
        $this->assertStringContainsString('non applica nulla', $nota->testo);
        $this->assertDatabaseHas('registro_modifiche', ['oggetto_tipo' => 'nota_esercizio', 'oggetto_id' => $nota->id, 'azione' => 'scritta', 'user_id' => $this->tesoriere->id]);
        // Sta nella pagina dei test, con l'autore.
        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertSeeText('Festa in A7 o in C')->assertSeeText('Tina Verdi');
        // Il consumo è nel tetto del mese, come per i suggerimenti di classificazione.
        $this->assertSame(3000, (int) DB::table('consumi_ai')->value('token_input'));
    }

    public function test_la_nota_non_si_modifica_e_non_si_cancella_ma_si_archivia(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta()]);
        $this->esercizio(costiA: 8000);
        $this->chiedi();
        $nota = NotaEsercizio::sole();

        foreach ([fn () => $nota->update(['testo' => 'Riscritta']), fn () => $nota->delete(), fn () => $nota->update(['dati_partenza' => []])] as $tentativo) {
            try {
                $tentativo();
                $this->fail('Una nota dell’esercizio non si cambia.');
            } catch (LogicException) {
            }
        }

        $this->actingAs($this->utenteCon('Lettore esterno'))->post(route('note-esercizio.archivia', $nota))->assertForbidden();
        $this->actingAs($this->tesoriere)->post(route('note-esercizio.archivia', $nota))->assertRedirect();

        $nota->refresh();
        $this->assertNotNull($nota->archiviata_il);
        $this->assertSame($this->tesoriere->id, $nota->archiviata_da);
        $this->assertStringContainsString('Festa in A7 o in C', $nota->testo);
        $this->assertDatabaseHas('registro_modifiche', ['oggetto_tipo' => 'nota_esercizio', 'oggetto_id' => $nota->id, 'azione' => 'archiviato']);
        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertSeeText('Note archiviate');
    }

    public function test_dopo_il_deposito_le_note_restano_leggibili_senza_il_pulsante_per_chiederne_altre(): void
    {
        $this->httpDaCapo([]); // l'approvazione fa il backup sul drive (finto)
        // Un esercizio che si approva e si deposita davvero (come in DepositoRuntsTest), con una nota già scritta.
        foreach ([2026, 2027] as $dal) {
            ImpostazioniAssociazione::updateOrCreate(['dal_esercizio' => $dal], ['denominazione' => 'Contrada La Torre', 'codice_fiscale' => '00000000000', 'numero_runts' => '12345']);
        }
        $this->imputa('entrata', 80000, 'Somministrazione', 'A', ['iniziativa_id' => $this->festa->id, 'attivita_id' => $this->letteraI->id], [], '2026-06-01');
        $this->imputa('uscita', 35000, 'Acquisti per la somministrazione', 'A', ['iniziativa_id' => $this->festa->id, 'attivita_id' => $this->letteraI->id], [], '2026-06-02');
        NotaEsercizio::create(['esercizio' => 2026, 'user_id' => $this->tesoriere->id, 'testo' => 'Parere di prova sulla Festa in A7 o in C', 'dati_partenza' => ['esercizio' => 2026], 'modello' => 'claude-opus-5-5']);
        $this->travelTo('2027-04-20 10:00');
        $this->flushSession();
        $this->actingAs($this->tesoriere)->withSession(['auth.password_confirmed_at' => now()->unix()])->post('/esercizi/2026/approvazione', ['data' => '2027-04-20'])->assertSessionHasNoErrors();
        $this->flushSession();
        $this->actingAs($this->tesoriere)->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->post('/esercizi/2026/deposito', ['data' => '2027-04-20', 'impronta' => Deposito::impronta(2026)])->assertSessionHasNoErrors();
        $this->assertSame('depositato', DatiEsercizio::per(2026)->stato);

        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertOk()
            ->assertSeeText('Esiti al deposito')->assertSeeText('Festa in A7 o in C')->assertSeeText('Tina Verdi')->assertDontSeeText('Chiedi un parere all’AI');
    }

    public function test_con_l_interruttore_delle_proposte_il_pulsante_guarda_gli_stessi_dati_della_richiesta(): void
    {
        $this->esercizio(costiA: 30000); // con le sole confermate tutti i test sono rispettati
        $proposto = $this->imputa('entrata', 20000, 'Corrispettivi da terzi', 'A', ['iniziativa_id' => $this->festa->id, 'attivita_id' => $this->letteraI->id], ['stato' => 'proposto', 'confermato_il' => null, 'confermato_da' => null]);
        $this->assertSame('proposto', $proposto->movimento->stato);

        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test?proposte=1')->assertOk()->assertDontSeeText('Chiedi un parere all’AI');
    }

    public function test_nello_spazio_di_prova_l_ai_non_si_chiama(): void
    {
        $this->httpDaCapo(null);
        $this->esercizio(costiA: 8000);
        $prova = app(Prova::class);
        (new ReflectionProperty($prova, 'reale'))->setValue($prova, 'testing');

        try {
            $this->chiedi()->assertSessionHasErrors('parere');
        } finally {
            (new ReflectionProperty($prova, 'reale'))->setValue($prova, null);
        }

        Http::assertNothingSent();
        $this->assertSame(0, NotaEsercizio::count());
        $this->assertSame(0, DB::table('consumi_ai')->count());
    }

    public function test_il_tetto_mensile_ferma_la_chiamata(): void
    {
        $this->httpDaCapo(null);
        $this->esercizio(costiA: 8000);
        DB::table('consumi_ai')->insert(['mese' => '2026-06', 'token_output' => 3_000_000, 'created_at' => now(), 'updated_at' => now()]);

        $this->chiedi()->assertSessionHasErrors('parere');

        Http::assertNothingSent();
        $this->assertSame(0, NotaEsercizio::count());
    }

    public function test_un_errore_dell_api_non_salva_niente_e_si_riprova(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => Http::sequence()->push(['error' => ['message' => 'dati riservati']], 500)->push($this->corpoRisposta())]);
        $this->esercizio(costiA: 8000);

        $this->chiedi()->assertSessionHasErrors('parere');
        $errore = session('errors')->first('parere');
        $this->assertStringContainsString('500', $errore);
        $this->assertStringNotContainsString('riservati', $errore);
        $this->assertSame(0, NotaEsercizio::count());

        // Il «Riprova»: il pulsante c'è ancora, e al secondo tentativo la nota si salva.
        $this->actingAs($this->tesoriere)->get('/esercizi/2026/test')->assertSeeText('Chiedi un parere all’AI');
        $this->chiedi()->assertSessionHas('ok');
        $this->assertSame(1, NotaEsercizio::count());
    }

    public function test_una_risposta_fuori_schema_non_si_salva(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta([['ordine' => 1, 'tipo' => 'applica_subito', 'titolo' => 'x', 'commento' => 'y', 'sezione_manuale' => null]])]);
        $this->esercizio(costiA: 8000);

        $this->chiedi()->assertSessionHasErrors('parere');
        $this->assertStringContainsString('non è valida', session('errors')->first('parere'));

        $this->assertSame(0, NotaEsercizio::count());
    }

    public function test_una_risposta_senza_la_sezione_del_manuale_e_valida_e_si_salva_come_senza_sezione(): void
    {
        $this->httpDaCapo(['api.anthropic.com/*' => $this->risposta([['ordine' => 1, 'tipo' => 'rischio_interpretativo', 'titolo' => 'Festa in A7 o in C', 'commento' => 'Da confermare.']])]);
        $this->esercizio(costiA: 8000);

        $this->chiedi()->assertSessionHas('ok');

        $nota = NotaEsercizio::sole();
        $this->assertStringContainsString('Festa in A7 o in C: Da confermare.', $nota->testo);
        $this->assertStringNotContainsString('manuale §', $nota->testo);
    }

    public function test_un_altro_parere_in_corso_sullo_stesso_esercizio_non_parte(): void
    {
        $this->httpDaCapo(null);
        $this->esercizio(costiA: 8000);
        $blocco = Cache::lock(SuggerimentiAi::chiave('test-2026'), 60);
        $this->assertTrue($blocco->get());

        $this->chiedi()->assertSessionHasErrors('parere');
        $this->assertStringContainsString('in corso', session('errors')->first('parere'));

        Http::assertNothingSent();
        $blocco->release();
    }
}
