<?php

namespace Tests\Feature;

use App\ConteDiCassa;
use App\Consegne\Passaggi;
use App\Models\Conto;
use App\Models\Passaggio;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La firma della consegna (#70, #28): conta congiunta o riserva, consegna senza l'uscente, riautenticazione. Nomi inventati. */
class PassaggioConsegnaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $uscente;

    private User $nuovo;

    private Passaggio $passaggio;

    private Conto $cassa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00');
        $this->admin = $this->utenteCon('Amministratore', utente: ['name' => 'Anna Bianchi']);
        $this->uscente = $this->utenteCon('Tesoriere', utente: ['name' => 'Ugo Neri']);
        $this->nuovo = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
        $this->cassa = Conto::factory()->create(['nome' => 'Cassa festa', 'tipo' => 'cassa', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);
        $this->passaggio = Passaggio::sole();
    }

    /** Come chi ha appena rifatto l'accesso Google: le firme sono azioni delicate. */
    private function firma(User $chi, string $rotta, array $dati = [])
    {
        return $this->actingAs($chi)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route($rotta, $this->passaggio), $dati);
    }

    private function contaCongiunta(): void
    {
        ConteDiCassa::registra($this->uscente, $this->cassa->id, '2027-03-01', 0, false, null, $this->nuovo->id);
    }

    public function test_senza_conta_congiunta_ne_riserva_la_cassa_non_si_consegna(): void
    {
        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasErrors('conta');

        $this->assertSame('avviato', $this->passaggio->fresh()->stato);
        $this->assertStringContainsString('Cassa festa', session('errors')->first('conta'));
    }

    public function test_con_la_conta_congiunta_di_questo_passaggio_l_uscente_firma_la_consegna(): void
    {
        $this->contaCongiunta();

        $this->firma($this->uscente, 'passaggio.consegna')->assertRedirect(route('passaggio.mostra', $this->passaggio));

        $passaggio = $this->passaggio->fresh();
        $this->assertSame(['consegnato', $this->uscente->id, false], [$passaggio->stato, $passaggio->consegnato_da, $passaggio->senza_uscente]);
        $this->assertSame(0, $passaggio->riserve()->count());
        $this->assertSame(1, RegistroModifica::where('oggetto_tipo', 'passaggio_consegne')->where('azione', 'consegnato')->count());
        $this->actingAs($this->uscente)->get(route('passaggio.mostra', $passaggio))->assertSee('Contata il 01/03/2027 da Ugo Neri e Nora Rossi');
    }

    public function test_una_conta_con_un_solo_nome_o_con_altri_nomi_non_e_la_conta_congiunta(): void
    {
        ConteDiCassa::registra($this->uscente, $this->cassa->id, '2027-03-01', 0, false, null, null);
        ConteDiCassa::registra($this->uscente, $this->cassa->id, '2027-03-01', 0, false, null, $this->admin->id);

        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasErrors('conta');
    }

    public function test_una_conta_con_la_data_di_prima_dell_avvio_non_e_quella_della_consegna(): void
    {
        ConteDiCassa::registra($this->uscente, $this->cassa->id, '2027-02-20', 0, false, null, $this->nuovo->id);

        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasErrors('conta');
    }

    public function test_si_puo_saltare_la_conta_con_una_riserva_motivata(): void
    {
        $voce = 'conta:'.$this->cassa->id;
        $this->firma($this->uscente, 'passaggio.riserva.aggiungi', ['voce' => $voce, 'testo' => ''])->assertSessionHasErrors('testo');
        $this->firma($this->uscente, 'passaggio.riserva.aggiungi', ['voce' => 'backup', 'testo' => 'No'])->assertSessionHasErrors('voce'); // prima della consegna l'uscente salta solo la conta
        $this->firma($this->uscente, 'passaggio.riserva.aggiungi', ['voce' => $voce, 'testo' => 'La cassa è chiusa in cassaforte, la conta si fa quando arriva il nuovo tesoriere'])->assertRedirect();

        $this->firma($this->uscente, 'passaggio.consegna')->assertRedirect();

        $this->assertSame('consegnato', $this->passaggio->fresh()->stato);
        $this->assertSame([$voce], $this->passaggio->riserve()->pluck('voce')->all());
    }

    public function test_la_firma_e_un_azione_delicata_chiede_di_rifare_l_accesso_se_e_vecchio(): void
    {
        $this->contaCongiunta();

        $this->actingAs($this->uscente)->withSession(['auth.password_confirmed_at' => now()->subHours(2)->unix()])
            ->post(route('passaggio.consegna', $this->passaggio))->assertRedirect(route('riautentica'));

        $this->assertSame('avviato', $this->passaggio->fresh()->stato);
    }

    public function test_senza_l_uscente_l_amministratore_firma_al_suo_posto_e_le_sue_parti_diventano_riserve_automatiche(): void
    {
        $nowbanking = $this->passaggio->elementi()->where('nome', 'Nowbanking')->first();
        $this->actingAs($this->nuovo)->put(route('passaggio.elemento.segna', [$this->passaggio, $nowbanking->id]), ['stato' => 'passato']); // quel che l'uscente aveva fatto resta fatto

        $this->firma($this->admin, 'passaggio.consegna', ['al_posto_dell_uscente' => 1])->assertRedirect();

        $passaggio = $this->passaggio->fresh();
        $this->assertSame(['consegnato', $this->admin->id, true], [$passaggio->stato, $passaggio->consegnato_da, $passaggio->senza_uscente]);
        $voci = $passaggio->riserve()->where('automatica', true)->pluck('voce')->all();
        $this->assertContains('conta:'.$this->cassa->id, $voci); // la conta non fatta
        $this->assertContains('lettera', $voci); // la lettera non scritta
        $this->assertNotContains('elemento:'.$nowbanking->id, $voci); // l'elemento già passato no
        $this->assertCount(10 + 2, $voci); // gli altri 10 elementi ancora in sospeso, la cassa e la lettera
        $this->actingAs($this->nuovo)->get(route('passaggio.mostra', $passaggio))->assertSee('Consegna senza il tesoriere uscente')->assertSee('automatica');
    }

    public function test_al_posto_dell_uscente_serve_dirlo_e_non_lo_fa_il_nuovo_tesoriere_nemmeno_se_e_amministratore(): void
    {
        $this->firma($this->admin, 'passaggio.consegna')->assertForbidden(); // senza dichiararlo non è un clic che vale
        $this->assegna($this->nuovo, 'Amministratore');
        $this->firma($this->nuovo, 'passaggio.consegna', ['al_posto_dell_uscente' => 1])->assertForbidden();
        $this->firma($this->utenteCon('Tesoriere'), 'passaggio.consegna', ['al_posto_dell_uscente' => 1])->assertForbidden();

        $this->assertSame('avviato', $this->passaggio->fresh()->stato);
        $this->assertSame(0, $this->passaggio->riserve()->count());
    }

    public function test_senza_piu_assegnazioni_l_uscente_non_firma_la_consegna_da_se(): void
    {
        $this->contaCongiunta();
        $this->actingAs($this->uscente)->get(route('passaggio.mostra', $this->passaggio))->assertOk(); // i suoi permessi sono già in memoria: la revoca arriva dopo
        $this->uscente->assegnazioni()->delete();

        $this->firma($this->uscente, 'passaggio.consegna')->assertForbidden();

        $this->assertSame('avviato', $this->passaggio->fresh()->stato);
    }

    /** #28: la conta congiunta è «alla data della consegna»; fatta il giorno prima non vale, e una volta consegnato vale la data della consegna, non quella della presa in carico. */
    public function test_la_conta_congiunta_vale_alla_data_della_consegna(): void
    {
        $this->contaCongiunta(); // 1 marzo
        $this->travelTo('2027-03-02 09:00');

        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasErrors('conta');

        ConteDiCassa::registra($this->uscente, $this->cassa->id, '2027-03-02', 0, false, null, $this->nuovo->id);
        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasNoErrors();
        $this->travelTo('2027-03-09 09:00'); // la presa in carico può venire giorni dopo: la conta resta quella della consegna
        $this->assertSame([], Passaggi::casseSenzaConta($this->passaggio->fresh())->all());
    }

    public function test_la_consegna_si_firma_una_volta_sola(): void
    {
        $this->contaCongiunta();
        $this->firma($this->uscente, 'passaggio.consegna')->assertRedirect();

        $this->firma($this->uscente, 'passaggio.consegna')->assertSessionHasErrors('stato');
    }
}
