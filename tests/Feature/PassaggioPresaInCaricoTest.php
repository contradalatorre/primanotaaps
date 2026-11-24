<?php

namespace Tests\Feature;

use App\ConteDiCassa;
use App\Mail\PassaggioDiConsegne;
use App\Models\Assegnazione;
use App\Models\Conto;
use App\Models\Errore;
use App\Models\Passaggio;
use App\Models\Ruolo;
use App\Models\TesoriereInCarica;
use App\Models\User;
use App\Permesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\ConDriveFinto;
use Tests\TestCase;

/** La presa in carico (#70, #28): istantanea, PDF sul drive, tesoriere in carica, cosa ne è dell'uscente, riserve. Nomi inventati. */
class PassaggioPresaInCaricoTest extends TestCase
{
    use ConDriveFinto;
    use RefreshDatabase;

    private User $admin;

    private User $uscente;

    private User $nuovo;

    private Passaggio $passaggio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00');
        $this->configuraDrive();
        $this->fingiDrive();
        Mail::fake();
        $this->admin = $this->utenteCon('Amministratore', utente: ['name' => 'Anna Bianchi']);
        $this->uscente = $this->utenteCon('Tesoriere', utente: ['name' => 'Ugo Neri']);
        $this->nuovo = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
        $cassa = Conto::factory()->create(['nome' => 'Cassa festa', 'tipo' => 'cassa', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);
        $this->passaggio = Passaggio::sole();
        ConteDiCassa::registra($this->uscente, $cassa->id, '2027-03-01', 0, false, null, $this->nuovo->id);
        $this->actingAs($this->uscente)->put(route('passaggio.lettera', $this->passaggio), ['lettera' => 'La regola 3 esiste per le cene sociali.']);
        $this->firma($this->uscente, 'passaggio.consegna');
    }

    private function firma(User $chi, string $rotta, array $dati = [])
    {
        return $this->actingAs($chi)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route($rotta, $this->passaggio), $dati);
    }

    private function esito(string $esito = 'consigliere', array $altro = [], ?User $chi = null)
    {
        return $this->actingAs($chi ?? $this->admin)->post(route('passaggio.esito', $this->passaggio), ['esito' => $esito] + $altro);
    }

    private function nomiRuoli(User $utente): array
    {
        return Assegnazione::where('user_id', $utente->id)->with('ruolo')->get()->pluck('ruolo.nome')->sort()->values()->all();
    }

    public function test_il_nuovo_firma_la_presa_in_carico_e_diventa_il_tesoriere_in_carica(): void
    {
        $this->esito();

        $this->firma($this->nuovo, 'passaggio.presa')->assertRedirect(route('passaggio.mostra', $this->passaggio));

        $passaggio = $this->passaggio->fresh();
        $this->assertSame('preso_in_carico', $passaggio->stato);
        $this->assertNull($passaggio->in_corso);
        $this->assertSame($this->nuovo->id, TesoriereInCarica::attuale()->user_id);
        $this->assertSame($passaggio->id, TesoriereInCarica::attuale()->passaggio_id);
        // L'istantanea ha nomi, lettera e data; chi ha accesso è com'era alla firma.
        $this->assertSame(['Ugo Neri', 'Nora Rossi'], [$passaggio->istantanea['passaggio']['uscente'], $passaggio->istantanea['passaggio']['nuovo']]);
        $this->assertSame('La regola 3 esiste per le cene sociali.', $passaggio->istantanea['lettera']);
        $this->assertContains('Ugo Neri', array_column($passaggio->istantanea['accessi'], 'persona'));
        $this->assertSame('01/03/2027', $passaggio->preso_in_carico_il->format('d/m/Y'));
    }

    public function test_la_presa_in_carico_vuole_la_scelta_per_l_uscente_la_firma_del_nuovo_e_la_consegna(): void
    {
        $this->firma($this->nuovo, 'passaggio.presa')->assertSessionHasErrors('esito'); // l'Amministratore non ha ancora scelto
        $this->esito();
        $this->firma($this->uscente, 'passaggio.presa')->assertForbidden();
        $this->firma($this->admin, 'passaggio.presa')->assertForbidden();

        $this->assertSame('consegnato', $this->passaggio->fresh()->stato);
        $this->assertSame($this->uscente->id, TesoriereInCarica::attuale()->user_id);
    }

    public function test_la_presa_in_carico_non_si_firma_prima_della_consegna_ne_senza_riautenticazione(): void
    {
        $altro = $this->utenteCon('Tesoriere');
        $this->actingAs($this->admin)->post(route('passaggio.annulla', $this->passaggio), ['motivo' => 'Si ricomincia']);
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $altro->id]);
        $secondo = Passaggio::where('stato', 'avviato')->sole();

        $this->actingAs($altro)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route('passaggio.presa', $secondo))->assertSessionHasErrors('stato');

    }

    public function test_la_presa_in_carico_senza_un_accesso_recente_manda_a_rifarlo(): void
    {
        $this->esito();

        $this->actingAs($this->nuovo)->withSession(['auth.password_confirmed_at' => now()->subHours(2)->unix()])->post(route('passaggio.presa', $this->passaggio))->assertRedirect(route('riautentica'));

        $this->assertSame('consegnato', $this->passaggio->fresh()->stato);
    }

    public function test_alla_presa_in_carico_il_pdf_dell_istantanea_va_sul_drive_condiviso_e_parte_l_email_a_tutto_il_direttivo(): void
    {
        $consigliere = $this->utenteCon('Consigliere', utente: ['name' => 'Carla Gialli']);
        $this->esito();

        $this->firma($this->nuovo, 'passaggio.presa');

        $passaggio = $this->passaggio->fresh();
        $this->assertSame('file-1', $passaggio->drive_id);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'upload/drive/v3/files') && str_contains($r->body(), 'passaggio-di-consegne-2027-03-01.pdf')
            && str_contains($r->body(), 'application/pdf') && str_contains($r->body(), 'cartella-123') && str_contains($r->body(), '%PDF-'));
        foreach ([$consigliere, $this->admin, $this->nuovo, $this->uscente] as $persona) {
            Mail::assertSent(PassaggioDiConsegne::class, fn (PassaggioDiConsegne $m) => $m->evento === 'preso_in_carico' && $m->hasTo($persona->email));
        }
        $this->actingAs($consigliere)->get(route('passaggio.istantanea', $passaggio))->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('passaggio-di-consegne-2027-03-01.pdf');
    }

    public function test_se_il_drive_non_risponde_la_presa_in_carico_resta_valida_l_errore_e_nello_stato_del_sistema_e_si_riprova(): void
    {
        $this->fingiDrive(['www.googleapis.com/upload/drive/v3/files*' => Http::response('', 503)]);
        $this->esito();

        $this->firma($this->nuovo, 'passaggio.presa')->assertRedirect();

        $passaggio = $this->passaggio->fresh();
        $this->assertSame('preso_in_carico', $passaggio->stato);
        $this->assertNull($passaggio->drive_id);
        $this->assertSame(1, Errore::where('origine', 'passaggio.drive')->count());
        $this->actingAs($this->admin)->get(route('sistema'))->assertSee('passaggio.drive');
        $this->actingAs($this->nuovo)->get(route('passaggio.istantanea', $passaggio))->assertOk(); // il PDF si scarica comunque

        $this->fingiDrive();
        $this->actingAs($this->admin)->post(route('passaggio.drive', $passaggio))->assertRedirect();
        $this->assertSame('file-1', $passaggio->fresh()->drive_id);
    }

    public function test_senza_credenziali_del_drive_l_errore_dice_che_non_e_configurato(): void
    {
        config(['services.drive' => ['credenziali' => null, 'cartella_backup' => null]]);
        $this->esito();

        $this->firma($this->nuovo, 'passaggio.presa')->assertRedirect();

        $this->assertStringContainsString('non è configurato', Errore::where('origine', 'passaggio.drive')->value('messaggio'));
        $this->assertSame('preso_in_carico', $this->passaggio->fresh()->stato);
    }

    public function test_l_amministratore_sceglie_per_l_uscente_consigliere_nessun_accesso_o_tesoriere_con_scadenza(): void
    {
        // Consigliere: la sua assegnazione da Tesoriere finisce e ne ha una da Consigliere.
        $this->esito('consigliere');
        $this->firma($this->nuovo, 'passaggio.presa');
        $this->assertSame(['Consigliere'], $this->nomiRuoli($this->uscente));
    }

    public function test_senza_accesso_l_uscente_perde_ogni_assegnazione(): void
    {
        $this->assegna($this->uscente, 'Consigliere');
        $this->esito('nessuno');

        $this->firma($this->nuovo, 'passaggio.presa');

        $this->assertSame([], $this->nomiRuoli($this->uscente));
    }

    public function test_tesoriere_con_scadenza_la_proposta_e_di_30_giorni(): void
    {
        $this->esito('tesoriere');

        $this->firma($this->nuovo, 'passaggio.presa');

        $tesoriere = Ruolo::where('nome', 'Tesoriere')->first();
        $this->assertSame(['2027-03-31'], Assegnazione::where('user_id', $this->uscente->id)->where('ruolo_id', $tesoriere->id)->get()->map(fn ($a) => $a->scade_il->toDateString())->all());
        $this->travelTo('2027-04-01 10:00'); // finita la scadenza, l'accesso da Tesoriere non c'è più
        $this->assertFalse($this->uscente->fresh()->puo(Permesso::ImportareEConfermare));
    }

    public function test_tesoriere_con_scadenza_scelta_dall_amministratore_e_non_nel_passato(): void
    {
        $this->esito('tesoriere', ['scade_il' => '2027-02-01'])->assertSessionHasErrors('scade_il');
        $this->esito('tesoriere', ['scade_il' => '2027-06-30'])->assertSessionHasNoErrors();

        $this->firma($this->nuovo, 'passaggio.presa');

        $this->assertSame('2027-06-30', $this->passaggio->fresh()->uscente_scade_il->toDateString());
        $this->assertSame(['2027-06-30'], Assegnazione::where('user_id', $this->uscente->id)->get()->map(fn ($a) => $a->scade_il?->toDateString())->all());
    }

    public function test_togliere_l_accesso_all_ultimo_amministratore_ferma_la_presa_in_carico(): void
    {
        // L'uscente è anche l'unico Amministratore (senza scadenza): niente accesso per lui lascerebbe il sistema senza.
        $this->assegna($this->uscente, 'Amministratore');
        $this->admin->assegnazioni()->delete();
        $this->esito('nessuno', chi: $this->uscente);

        $this->firma($this->nuovo, 'passaggio.presa')->assertSessionHasErrors('amministratori');

        $this->assertSame('consegnato', $this->passaggio->fresh()->stato);
        $this->assertSame($this->uscente->id, TesoriereInCarica::attuale()->user_id);
        $this->assertNull($this->passaggio->fresh()->istantanea);
    }

    public function test_riserve_del_nuovo_aperte_finche_non_le_scioglie_con_data_e_nota(): void
    {
        $this->actingAs($this->uscente)->post(route('passaggio.riserva.aggiungi', $this->passaggio), ['voce' => 'backup', 'testo' => 'No'])->assertForbidden(); // dopo la consegna le scrive il nuovo
        $this->actingAs($this->nuovo)->post(route('passaggio.riserva.aggiungi', $this->passaggio), ['voce' => 'inventata', 'testo' => 'No'])->assertSessionHasErrors('voce');
        $this->actingAs($this->nuovo)->post(route('passaggio.riserva.aggiungi', $this->passaggio), ['voce' => 'backup', 'testo' => 'Il backup più recente ha più di un mese'])->assertRedirect();
        $this->actingAs($this->nuovo)->post(route('passaggio.riserva.aggiungi', $this->passaggio), ['voce' => 'esercizi', 'testo' => 'Manca la conferma di ottobre'])->assertRedirect();
        $this->esito();
        $this->firma($this->nuovo, 'passaggio.presa');
        $riserva = $this->passaggio->riserve()->where('voce', 'backup')->sole();

        $this->assertNull($riserva->sciolta_il);
        $this->assertCount(2, $this->passaggio->fresh()->istantanea['riserve']); // le riserve sono nell'istantanea
        $this->actingAs($this->admin)->post(route('passaggio.riserva.scioglie', $riserva->id))->assertForbidden(); // la scioglie solo il nuovo
        $this->actingAs($this->nuovo)->post(route('passaggio.riserva.scioglie', $riserva->id), ['nota' => 'Backup rifatto oggi'])->assertRedirect();

        $riserva->refresh();
        $this->assertSame(['2027-03-01', $this->nuovo->id, 'Backup rifatto oggi'], [$riserva->sciolta_il->toDateString(), $riserva->sciolta_da, $riserva->nota_scioglimento]);
        $this->actingAs($this->nuovo)->get(route('passaggio.mostra', $this->passaggio))->assertSee('sciolta il 01/03/2027')->assertSee('Backup rifatto oggi')->assertSee('1 aperte');
        $this->actingAs($this->nuovo)->post(route('passaggio.riserva.scioglie', $riserva->id))->assertSessionHasErrors('riserva'); // già sciolta
    }

    public function test_l_istantanea_non_cambia_dopo_la_presa_in_carico(): void
    {
        $this->esito();
        $this->firma($this->nuovo, 'passaggio.presa');
        $prima = $this->passaggio->fresh()->istantanea;

        $this->utenteCon('Tesoriere', utente: ['name' => 'Persona Arrivata Dopo']);
        $this->actingAs($this->nuovo)->get(route('passaggio.mostra', $this->passaggio))->assertOk()->assertDontSee('Persona Arrivata Dopo');

        $this->assertSame($prima, $this->passaggio->fresh()->istantanea);
    }

    public function test_il_pdf_dei_prospetti_porta_il_nuovo_tesoriere_come_predisposto_da(): void
    {
        $this->esito();
        $this->firma($this->nuovo, 'passaggio.presa');

        $this->assertSame('Nora Rossi', TesoriereInCarica::attuale()->utente->name);
        $this->actingAs($this->nuovo)->get('/esercizi/2027/modello-d/pdf')->assertOk();
    }
}
