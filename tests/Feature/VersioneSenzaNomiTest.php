<?php

namespace Tests\Feature;

use App\Import\Foglio;
use App\Mail\AvvisoAmministratori;
use App\Models\Attivita;
use App\Models\Conto;
use App\Models\ImpostazioniAssociazione;
use App\Models\Imputazione;
use App\Models\Iniziativa;
use App\Models\Movimento;
use App\Models\RegistroAccesso;
use App\Models\Tipologia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * La versione senza nomi delle esportazioni (#27, #65): CSV di imputazioni e movimenti e foglio «Dettaglio» del Modello D.
 * Per chi non scrive (il Lettore esterno) è l'unica; per chi scrive è la scelta di serie quella con i nomi. Nomi inventati.
 */
class VersioneSenzaNomiTest extends TestCase
{
    use RefreshDatabase;

    private const NOME = 'Giulia Bianchi';

    private User $tesoriere;

    private User $amministratore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 09:30');
        Mail::fake();
        ImpostazioniAssociazione::updateOrCreate(['dal_esercizio' => 2026], ['denominazione' => 'Contrada La Torre', 'codice_fiscale' => '00000000000', 'numero_runts' => '12345']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Verdi']);
        $this->amministratore = $this->utenteCon('Amministratore', [], ['email' => 'amministratore@associazione.example']);
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]); // il dizionario del mascheratore sono gli utenti

        $cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
        $m = Movimento::factory()->create(['conto_id' => $cassa->id, 'verso' => 'uscita', 'importo' => 5000, 'data' => '2026-06-02', 'inserito_da' => $this->tesoriere->id, 'stato' => 'confermato',
            'descrizione' => 'Rimborso benzina a '.self::NOME, 'tipo_controparte' => 'socio']);
        $m->giustificativi()->create(['riferimento' => 'Ricevuta Carla Neri']); // una persona che non è nel dizionario e senza formula: il mascheratore non la vede
        $m->note()->create(['user_id' => $this->tesoriere->id, 'testo' => 'Chiedere conferma a '.self::NOME, 'dubbio' => false]);
        Imputazione::create([
            'movimento_id' => $m->id, 'importo' => 5000, 'area' => 'A', 'tipologia_id' => Tipologia::where('nome', 'Acquisti per la somministrazione')->firstOrFail()->id,
            'iniziativa_id' => Iniziativa::where('nome', 'Festa della Torre')->firstOrFail()->id, 'attivita_id' => Attivita::where('nome', 'Lettera i (art. 5 CTS)')->firstOrFail()->id,
        ]);
    }

    private function scarica(string $percorso, User $utente): TestResponse
    {
        return $this->actingAs($utente)->get($percorso)->assertOk();
    }

    /** @return list<list<string>> */
    private function csv(TestResponse $risposta): array
    {
        return array_map(fn (string $r) => str_getcsv($r, ';', '"', ''), explode("\n", trim(substr($risposta->getContent(), 3))));
    }

    /** @return iterable<string, array{string}> */
    public static function lettori(): iterable
    {
        yield 'un Lettore esterno' => ['esterno'];
        yield 'un Lettore interno' => ['interno'];
        yield 'un esterno con il ruolo Tesoriere' => ['esterno_tesoriere']; // i permessi di scrittura non valgono per un esterno
    }

    private function lettore(string $quale): User
    {
        return $this->utenteCon($quale === 'esterno_tesoriere' ? 'Tesoriere' : 'Lettore esterno', [], ['esterno' => $quale !== 'interno']);
    }

    #[DataProvider('lettori')]
    public function test_chi_non_scrive_riceve_i_csv_senza_descrizione_ne_note_e_nessun_parametro_gli_da_i_nomi(string $quale): void
    {
        $lettore = $this->lettore($quale);

        foreach (['imputazioni', 'movimenti'] as $tipo) {
            foreach (['', '?senza_nomi=0', '?senza_nomi=false&note=1&nomi=1'] as $richiesta) {
                $r = $this->scarica("/esercizi/2026/$tipo.csv$richiesta", $lettore);
                $righe = $this->csv($r);

                $this->assertStringNotContainsString('Bianchi', $r->getContent(), "$tipo$richiesta");
                $this->assertStringNotContainsString('benzina', $r->getContent());
                $this->assertStringNotContainsString('Neri', $r->getContent());
                $this->assertNotContains('Descrizione', $righe[0]);
                $this->assertNotContains('Note', $righe[0]);
                $this->assertSame(['Socio', '1'], [$righe[1][array_search('Socio o terzo', $righe[0])], $righe[1][array_search('Giustificativi', $righe[0])]]); // il tipo al posto della persona; dei giustificativi solo il numero
            }
        }
        $this->assertSame(6, RegistroAccesso::where('user_id', $lettore->id)->where('evento', 'like', 'esportazione_%_csv_2026_senza_nomi')->count());
        Mail::assertNothingSent(); // niente nomi, nessuna esportazione completa
    }

    #[DataProvider('lettori')]
    public function test_il_dettaglio_del_modello_d_per_chi_non_scrive_non_ha_la_descrizione(string $quale): void
    {
        $r = $this->scarica('/esercizi/2026/modello-d/xlsx', $this->lettore($quale));

        $fogli = Foglio::leggi($r->getContent());
        $this->assertNotContains('Descrizione', $fogli['Dettaglio'][0]);
        $this->assertStringNotContainsString('Bianchi', json_encode($fogli)); // né nel Dettaglio né altrove nel file
        $this->assertStringNotContainsString('benzina', json_encode($fogli));
        $this->assertStringNotContainsString('Neri', json_encode($fogli));
    }

    public function test_chi_scrive_riceve_di_serie_la_versione_con_i_nomi_e_gli_amministratori_lo_sanno(): void
    {
        $r = $this->scarica('/esercizi/2026/movimenti.csv', $this->tesoriere);

        $righe = $this->csv($r);
        $this->assertContains('Descrizione', $righe[0]);
        $this->assertSame('Rimborso benzina a '.self::NOME, $righe[1][array_search('Descrizione', $righe[0])]);
        $this->assertStringContainsString('Chiedere conferma a '.self::NOME, $r->getContent());
        $this->assertSame(1, RegistroAccesso::where('user_id', $this->tesoriere->id)->where('evento', 'esportazione_movimenti_csv_2026')->count());
        Mail::assertSent(AvvisoAmministratori::class, fn ($m) => $m->hasTo($this->amministratore->email) && $m->oggetto === 'esportazione completa' && in_array('Chi: Tina Verdi ('.$this->tesoriere->email.')', $m->righe, true));
    }

    public function test_chi_scrive_puo_chiedere_la_versione_senza_nomi_e_non_e_un_esportazione_completa(): void
    {
        $r = $this->scarica('/esercizi/2026/imputazioni.csv?senza_nomi=1', $this->tesoriere);

        $righe = $this->csv($r);
        $this->assertNotContains('Descrizione', $righe[0]);
        $this->assertStringNotContainsString('Bianchi', $r->getContent());
        $this->assertSame(1, RegistroAccesso::where('evento', 'esportazione_imputazioni_csv_2026_senza_nomi')->count());
        Mail::assertNothingSent();
    }

    public function test_il_dettaglio_con_i_nomi_e_per_chi_scrive_e_conta_come_esportazione_completa(): void
    {
        $fogli = Foglio::leggi($this->scarica('/esercizi/2026/modello-d/xlsx', $this->tesoriere)->getContent());

        $this->assertContains('Descrizione', $fogli['Dettaglio'][0]);
        $this->assertStringContainsString(self::NOME, json_encode($fogli['Dettaglio'], JSON_UNESCAPED_UNICODE));
        Mail::assertSentCount(1);
        Mail::fake();

        $senza = Foglio::leggi($this->scarica('/esercizi/2026/modello-d/xlsx?senza_nomi=1', $this->tesoriere)->getContent());
        $this->assertNotContains('Descrizione', $senza['Dettaglio'][0]);
        Mail::assertNothingSent();
    }

    public function test_i_prospetti_ufficiali_non_hanno_mai_un_nome_di_persona(): void
    {
        // Modello D e rendiconto non hanno un campo controparte: nemmeno per chi scrive (il Dettaglio è l'unico foglio con i movimenti).
        $modelloD = Foglio::leggi($this->scarica('/esercizi/2026/modello-d/xlsx', $this->tesoriere)->getContent());
        $rendiconto = Foglio::leggi($this->scarica('/esercizi/2026/rendiconto/xlsx', $this->tesoriere)->getContent());

        $this->assertStringNotContainsString('Bianchi', json_encode($modelloD['Modello D'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['Rendiconto'], array_keys($rendiconto));
        foreach ([$modelloD, $rendiconto] as $fogli) { // nessuna colonna di controparte o di descrizione, tranne nel foglio Dettaglio
            foreach (array_diff_key($fogli, ['Dettaglio' => 1]) as $nome => $righe) {
                $this->assertSame([], array_intersect(['Socio o terzo', 'Controparte', 'Descrizione', 'Note'], array_merge(...array_map('array_values', $righe))), $nome);
            }
        }
        $this->assertStringNotContainsString('Bianchi', json_encode($rendiconto, JSON_UNESCAPED_UNICODE));
    }

    public function test_l_elenco_degli_autorizzati_va_nel_registro_degli_accessi(): void
    {
        $this->scarica('/utenti/autorizzati.pdf', $this->amministratore);

        $this->assertSame(1, RegistroAccesso::where('user_id', $this->amministratore->id)->where('evento', 'esportazione_autorizzati_pdf_2026')->count());
    }

    public function test_chi_scrive_trova_il_link_alla_versione_senza_nomi_e_chi_non_scrive_no(): void
    {
        $this->actingAs($this->tesoriere)->get('/esercizi/2026/modello-d')->assertOk()->assertSee('senza_nomi=1', false);
        $this->actingAs($this->lettore('esterno'))->get('/esercizi/2026/modello-d')->assertOk()->assertDontSee('senza_nomi=1', false);
    }

    public function test_il_modello_d_ha_il_link_senza_nomi_anche_per_l_xlsx_con_il_dettaglio(): void
    {
        $this->actingAs($this->tesoriere)->get('/esercizi/2026/modello-d')->assertOk()
            ->assertSee(route('esporta.modello-d', ['anno' => 2026, 'formato' => 'xlsx', 'senza_nomi' => 1]));
    }

    public function test_un_export_con_i_nomi_senza_righe_non_e_un_esportazione_completa(): void
    {
        Imputazione::query()->delete();
        Movimento::query()->delete();

        $this->scarica('/esercizi/2026/movimenti.csv', $this->tesoriere);
        $this->scarica('/esercizi/2026/imputazioni.csv', $this->tesoriere);
        $this->scarica('/esercizi/2026/modello-d/xlsx', $this->tesoriere);

        Mail::assertNothingSent();
        $this->assertSame(1, RegistroAccesso::where('evento', 'esportazione_movimenti_csv_2026')->count()); // resta nel registro, come versione con i nomi
    }
}
