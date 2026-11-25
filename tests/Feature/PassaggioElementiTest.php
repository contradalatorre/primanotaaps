<?php

namespace Tests\Feature;

use App\Models\Passaggio;
use App\Models\PassaggioElemento;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Elementi esterni e lettera di consegna (#70, #28). Nomi inventati. */
class PassaggioElementiTest extends TestCase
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
        $this->nuovo = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);
        $this->passaggio = Passaggio::sole();
    }

    private function elemento(string $nome): PassaggioElemento
    {
        return $this->passaggio->elementi()->where('nome', $nome)->firstOrFail();
    }

    public function test_l_elenco_parte_dalle_voci_predefinite_tutte_in_sospeso_con_l_avviso_sulle_credenziali(): void
    {
        $nomi = $this->passaggio->elementi->pluck('nome')->all();

        $this->assertSame(['Deleghe e firma sul conto', 'Nowbanking', 'PayPal', 'Satispay', 'Nexi', 'Account Anthropic', 'Aruba', 'Workspace', 'Cassa contanti fisica', 'Giustificativi cartacei', 'Cartella del Drive'], $nomi);
        $this->assertSame(['in_sospeso'], $this->passaggio->elementi->pluck('stato')->unique()->all());
        $this->actingAs($this->admin)->get(route('passaggio.mostra', $this->passaggio))->assertSee('non si scrivono mai password, codici o PIN');
    }

    public function test_l_uscente_segna_un_elemento_come_passato_con_una_nota_e_resta_nel_registro(): void
    {
        $nowbanking = $this->elemento('Nowbanking');

        $this->actingAs($this->uscente)->put(route('passaggio.elemento.segna', [$this->passaggio, $nowbanking->id]), ['stato' => 'passato', 'nota' => 'Delega revocata il 28/02'])
            ->assertRedirect(route('passaggio.mostra', $this->passaggio));

        $nowbanking->refresh();
        $this->assertSame(['passato', 'Delega revocata il 28/02', $this->uscente->id], [$nowbanking->stato, $nowbanking->nota, $nowbanking->segnato_da]);
        $this->assertSame(1, RegistroModifica::where('oggetto_tipo', 'passaggio_consegne')->where('azione', 'elemento_segnato')->where('user_id', $this->uscente->id)->count());
        $this->actingAs($this->uscente)->get(route('passaggio.mostra', $this->passaggio))->assertSee('segnato da Ugo Neri')->assertSee('Delega revocata il 28/02');
    }

    public function test_solo_le_parti_e_chi_gestisce_il_passaggio_segnano_gli_elementi(): void
    {
        $paypal = $this->elemento('PayPal');
        $segna = fn (User $u, string $stato = 'non_serve') => $this->actingAs($u)->put(route('passaggio.elemento.segna', [$this->passaggio, $paypal->id]), ['stato' => $stato]);

        $segna($this->utenteCon('Consigliere'))->assertForbidden();
        $segna($this->utenteCon('Tesoriere'))->assertForbidden(); // un altro tesoriere che non è parte del passaggio
        $segna($this->nuovo)->assertRedirect();
        $segna($this->admin, 'passato')->assertRedirect();
        $segna($this->admin, 'chissà')->assertSessionHasErrors('stato');

        $this->assertSame('passato', $paypal->fresh()->stato);
    }

    public function test_l_amministratore_cambia_l_elenco_e_il_passaggio_dopo_riparte_dall_elenco_dell_ultimo(): void
    {
        $this->actingAs($this->admin)->post(route('passaggio.elemento.aggiungi', $this->passaggio), ['nome' => 'Cassetta di sicurezza'])->assertRedirect();
        $this->actingAs($this->admin)->delete(route('passaggio.elemento.togli', [$this->passaggio, $this->elemento('Aruba')->id]))->assertRedirect();
        $this->actingAs($this->uscente)->post(route('passaggio.elemento.aggiungi', $this->passaggio), ['nome' => 'Altro'])->assertForbidden();

        $this->assertContains('Cassetta di sicurezza', $this->passaggio->elementi()->pluck('nome')->all());
        $this->assertNotContains('Aruba', $this->passaggio->elementi()->pluck('nome')->all());

        $this->actingAs($this->admin)->post(route('passaggio.annulla', $this->passaggio), ['motivo' => 'Si ricomincia']);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);
        $secondo = Passaggio::where('stato', 'avviato')->sole();
        $this->assertContains('Cassetta di sicurezza', $secondo->elementi()->pluck('nome')->all());
        $this->assertNotContains('Aruba', $secondo->elementi()->pluck('nome')->all());
        $this->assertSame(['in_sospeso'], $secondo->elementi()->pluck('stato')->unique()->all()); // si copiano i nomi, non gli stati
    }

    public function test_l_uscente_scrive_la_lettera_finche_il_passaggio_e_avviato_gli_altri_no(): void
    {
        $this->actingAs($this->uscente)->put(route('passaggio.lettera', $this->passaggio), ['lettera' => "La regola 3 esiste per le cene sociali.\nTieni d'occhio Nowbanking."])->assertRedirect();

        $this->assertStringContainsString('regola 3', $this->passaggio->fresh()->lettera);
        $this->actingAs($this->nuovo)->get(route('passaggio.mostra', $this->passaggio))->assertSee('La regola 3 esiste per le cene sociali.');
        $this->actingAs($this->nuovo)->put(route('passaggio.lettera', $this->passaggio), ['lettera' => 'Scrivo io'])->assertForbidden();
        $this->actingAs($this->admin)->put(route('passaggio.lettera', $this->passaggio), ['lettera' => 'Scrivo io'])->assertForbidden();
        $this->assertStringNotContainsString('Scrivo io', $this->passaggio->fresh()->lettera);
    }
}
