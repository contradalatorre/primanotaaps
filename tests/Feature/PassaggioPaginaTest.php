<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\ImportEstratto;
use App\Models\Movimento;
use App\Models\Passaggio;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La pagina del passaggio di consegne (#70, #28): ciò che il nuovo tesoriere vede prima di firmare. Dati e nomi inventati. */
class PassaggioPaginaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $uscente;

    private User $nuovo;

    private Passaggio $passaggio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00');
        $this->admin = $this->utenteCon('Amministratore', utente: ['name' => 'Anna Bianchi']);
        $this->uscente = $this->utenteCon('Tesoriere', utente: ['name' => 'Ugo Neri']);
        $this->nuovo = $this->utenteCon('Tesoriere', ['scade_il' => '2027-12-31'], ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);
        $this->passaggio = Passaggio::sole();
    }

    private function pagina()
    {
        return $this->actingAs($this->admin)->get(route('passaggio.mostra', $this->passaggio))->assertOk();
    }

    public function test_la_pagina_mostra_esercizi_e_chi_ha_confermato_quale_periodo(): void
    {
        $cassa = Conto::factory()->create(['nome' => 'Cassa festa', 'tipo' => 'cassa']);
        Movimento::factory()->count(2)->confermato()->create(['conto_id' => $cassa->id, 'data' => '2026-03-10', 'confermato_da' => $this->uscente->id]);
        Movimento::factory()->create(['conto_id' => $cassa->id, 'data' => '2026-11-20', 'confermato_da' => $this->nuovo->id, 'stato' => 'confermato', 'confermato_il' => now()]);
        Movimento::factory()->create(['conto_id' => $cassa->id, 'data' => '2026-12-01']); // da classificare
        DatiEsercizio::create(['esercizio' => 2026, 'stato' => 'approvato', 'versione' => 1, 'criterio_riparto' => 'ricavi']);

        $this->pagina()->assertSee('Esercizio 2026')->assertSee('approvato', false)
            ->assertSee('Ugo Neri ha confermato 2 movimenti dal 10/03/2026 al 10/03/2026')
            ->assertSee('Nora Rossi ha confermato 1 movimenti dal 20/11/2026 al 20/11/2026')
            ->assertSee('1 non ancora confermati', false);
    }

    public function test_per_ogni_conto_l_ultima_riconciliazione_e_l_ultimo_estratto_con_l_avviso_oltre_15_giorni(): void
    {
        $banca = Conto::factory()->create(['nome' => 'Conto corrente inventato', 'tipo' => 'banca', 'formato_import' => 'credit_agricole_csv', 'riga_modello_d' => 'depositi']);
        $paypal = Conto::factory()->create(['nome' => 'PayPal inventato', 'tipo' => 'paypal', 'formato_import' => 'paypal_csv', 'riga_modello_d' => 'depositi']);
        $estratto = ['user_id' => $this->uscente->id, 'stato' => 'confermato', 'periodo_dal' => '2027-01-01', 'saldo_iniziale' => 0, 'saldo_finale' => 0, 'righe' => 0, 'confermato_il' => '2027-02-20'];
        ImportEstratto::create($estratto + ['conto_id' => $banca->id, 'periodo_al' => '2027-02-10']); // 19 giorni fa
        ImportEstratto::create($estratto + ['conto_id' => $paypal->id, 'periodo_al' => '2027-02-20']); // 9 giorni fa

        $risposta = $this->pagina();

        $risposta->assertSee('fino al 10/02/2027')->assertSee('fino al 20/02/2027');
        $html = $risposta->getContent();
        $this->assertSame(1, substr_count($html, 'l’ultimo estratto ha più di 15 giorni')); // solo la banca; non blocca la firma
        $this->assertStringContainsString('Non blocca la firma', $html);
    }

    public function test_la_pagina_dice_ultimo_backup_chi_ha_accesso_e_il_riepilogo_ereditato(): void
    {
        Backup::create(['tipo' => 'mensile', 'esito' => 'riuscito', 'avviato_il' => '2027-02-01 03:00', 'concluso_il' => '2027-02-01 03:01', 'drive_id' => 'x', 'file' => 'prima-nota-backup-prova.zip']);

        $this->pagina()->assertSee('prima-nota-backup-prova.zip')->assertSee('01/02/2027 03:00')
            ->assertSee('Ugo Neri')->assertSee('Nora Rossi')->assertSee('31/12/2027') // chi ha accesso, con la scadenza dell'assegnazione
            ->assertSee('regole,', false)->assertSee('sezioni del manuale di classificazione')->assertSee('preventivi dell’esercizio 2027');
    }

    public function test_i_timbri_del_nuovo_tesoriere_e_le_missioni_del_percorso_che_gli_mancano(): void
    {
        $this->pagina()->assertSee('0 timbri')->assertSee('Mancano le missioni del percorso Tesoriere');
    }

    public function test_un_lettore_esterno_non_vede_la_pagina_un_consigliere_si(): void
    {
        $this->actingAs($this->utenteCon('Consigliere'))->get(route('passaggio.mostra', $this->passaggio))->assertOk();
        $esterno = $this->utenteCon('Lettore esterno', ['scade_il' => '2027-04-01'], ['esterno' => true]);
        $this->actingAs($esterno)->get(route('passaggio.mostra', $this->passaggio))->assertForbidden();
    }
}
