<?php

namespace Tests\Feature;

use App\CompitiPeriodici;
use App\Mail\PassaggioDiConsegne;
use App\Mail\PromemoriaPassaggio;
use App\Models\Errore;
use App\Models\Passaggio;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/** Email, «Da vedere», promemoria mensile e stato del sistema del passaggio di consegne (#70, #28). Nomi inventati. */
class PassaggioAvvisiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $uscente;

    private User $nuovo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00');
        Mail::fake();
        $this->admin = $this->utenteCon('Amministratore', utente: ['name' => 'Anna Bianchi']);
        $this->uscente = $this->utenteCon('Tesoriere', utente: ['name' => 'Ugo Neri']);
        $this->nuovo = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
    }

    private function avvia(): Passaggio
    {
        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id]);

        return Passaggio::where('stato', 'avviato')->sole();
    }

    private function mandata(string $evento, User $a): void
    {
        Mail::assertSent(PassaggioDiConsegne::class, fn (PassaggioDiConsegne $m) => $m->evento === $evento && $m->hasTo($a->email));
    }

    private function nonMandata(string $evento, User $a): void
    {
        Mail::assertNotSent(PassaggioDiConsegne::class, fn (PassaggioDiConsegne $m) => $m->evento === $evento && $m->hasTo($a->email));
    }

    /** Un passaggio già concluso, con una riserva aperta e un elemento in sospeso. */
    private function concluso(): Passaggio
    {
        $p = Passaggio::create(['uscente_id' => $this->uscente->id, 'nuovo_id' => $this->nuovo->id, 'avviato_da' => $this->admin->id, 'stato' => 'preso_in_carico',
            'avviato_il' => now()->subDays(3), 'preso_in_carico_il' => now()->subDay(), 'istantanea' => []]);
        $p->riserve()->create(['voce' => 'backup', 'testo' => 'Backup vecchio', 'creata_da' => $this->nuovo->id]);
        $p->elementi()->create(['nome' => 'Nowbanking', 'ordine' => 0]);
        TesoriereInCarica::create(['user_id' => $this->nuovo->id, 'dal' => today(), 'passaggio_id' => $p->id]);

        return $p;
    }

    public function test_all_avvio_scrivono_l_uscente_e_il_nuovo_e_la_home_lo_ricorda_a_loro_soli(): void
    {
        $this->avvia();

        $this->mandata('avviato', $this->uscente);
        $this->mandata('avviato', $this->nuovo);
        $this->nonMandata('avviato', $this->admin);
        $this->actingAs($this->uscente)->get(route('home'))->assertSee('firma la consegna');
        $this->actingAs($this->nuovo)->get(route('home'))->assertSee('poi tocca a te');
        $this->actingAs($this->utenteCon('Consigliere'))->get(route('home'))->assertDontSee('passaggio di consegne');
    }

    public function test_la_consegna_firmata_arriva_al_nuovo_e_agli_amministratori(): void
    {
        $p = $this->avvia();
        $altroAdmin = $this->utenteCon('Amministratore');
        $p->update(['stato' => 'avviato']);

        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route('passaggio.consegna', $p), ['al_posto_dell_uscente' => 1]);

        foreach ([$this->nuovo, $this->admin, $altroAdmin] as $persona) {
            $this->mandata('consegnato', $persona);
        }
        $this->nonMandata('consegnato', $this->uscente);
        $this->actingAs($this->nuovo)->get(route('home'))->assertSee('firma la presa in carico')->assertSee('senza il tesoriere uscente');
        $this->actingAs($altroAdmin)->get(route('home'))->assertSee('Scegli cosa ne è di Ugo Neri');
    }

    public function test_l_annullamento_avvisa_l_uscente_e_il_nuovo(): void
    {
        $p = $this->avvia();

        $this->actingAs($this->admin)->post(route('passaggio.annulla', $p), ['motivo' => 'Persona sbagliata']);

        $this->mandata('annullato', $this->uscente);
        $this->mandata('annullato', $this->nuovo);
        $this->actingAs($this->nuovo)->get(route('home'))->assertSee('è stato annullato: Persona sbagliata');
    }

    /** #96: gli avvisi della home valgono finché hanno l'accesso (`Passaggi::parte`): un uscente o un nuovo revocati non leggono più il nome dell'altro né il motivo dell'annullamento. */
    public function test_dopo_la_revoca_la_home_non_mostra_piu_gli_avvisi_del_passaggio(): void
    {
        $p = $this->avvia();
        $this->actingAs($this->uscente)->get(route('home'))->assertSee('Nora Rossi');
        $this->uscente->assegnazioni()->delete();
        $this->nuovo->assegnazioni()->delete();

        $this->actingAs($this->uscente->fresh())->get(route('home'))->assertDontSee('Nora Rossi')->assertDontSee('firma la consegna');
        $this->actingAs($this->nuovo->fresh())->get(route('home'))->assertDontSee('poi tocca a te');

        $this->actingAs($this->admin)->post(route('passaggio.annulla', $p), ['motivo' => 'Persona sbagliata'])->assertSessionHasNoErrors();
        $this->assertSame('Persona sbagliata', $p->refresh()->motivo_annullamento);
        $this->actingAs($this->uscente->fresh())->get(route('home'))->assertDontSee('Persona sbagliata');
        $this->actingAs($this->nuovo->fresh())->get(route('home'))->assertDontSee('Persona sbagliata');
    }

    public function test_la_posta_giu_non_ferma_il_passaggio(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('posta non raggiungibile'));

        $this->actingAs($this->admin)->post(route('passaggio.avvia'), ['nuovo_id' => $this->nuovo->id])->assertRedirect();

        $this->assertSame(1, Passaggio::where('stato', 'avviato')->count());
        $this->assertSame(1, Errore::where('origine', 'passaggio.posta')->count()); // lo stato del sistema lo mostra
    }

    public function test_dopo_la_presa_in_carico_il_riquadro_da_vedere_e_per_tutto_il_direttivo_per_due_settimane(): void
    {
        $this->concluso();
        $consigliere = $this->utenteCon('Consigliere');

        $this->actingAs($consigliere)->get(route('home'))->assertSee('Nora Rossi ha preso in carico la tesoreria il 28/02/2027');
        $this->actingAs($this->uscente)->get(route('home'))->assertSee('ha preso in carico la tesoreria');

        $this->travelTo('2027-03-20 10:00'); // oltre i 14 giorni
        $this->actingAs($consigliere)->get(route('home'))->assertDontSee('ha preso in carico la tesoreria');
    }

    public function test_il_promemoria_mensile_parte_finche_restano_riserve_o_elementi_in_sospeso(): void
    {
        $p = $this->concluso();

        $this->artisan('passaggi:promemoria')->assertSuccessful();

        foreach ([$this->nuovo, $this->admin] as $persona) {
            Mail::assertSent(PromemoriaPassaggio::class, fn (PromemoriaPassaggio $m) => $m->hasTo($persona->email) && $m->riserve === 1 && $m->elementi === 1);
        }
        Mail::assertNotSent(PromemoriaPassaggio::class, fn (PromemoriaPassaggio $m) => $m->hasTo($this->uscente->email)); // l'uscente non è più in carica né Amministratore
        // Le riserve possono venire da più passaggi: il testo non parla dell'«ultimo» e dice chi le scioglie.
        Mail::assertSent(PromemoriaPassaggio::class, fn (PromemoriaPassaggio $m) => $m->assertSeeInText('Dopo i passaggi di consegne') && $m->assertSeeInText('le scioglie il tesoriere in carica') && $m->assertDontSeeInText('ultimo passaggio'));
    }

    public function test_il_promemoria_non_parte_senza_riserve_aperte_ne_elementi_in_sospeso(): void
    {
        $p = $this->concluso();
        $p->riserve()->update(['sciolta_il' => now(), 'sciolta_da' => $this->nuovo->id]);
        $p->elementi()->update(['stato' => 'passato']);

        $this->artisan('passaggi:promemoria')->assertSuccessful();

        Mail::assertNotSent(PromemoriaPassaggio::class);
    }

    public function test_un_passaggio_in_corso_non_fa_scattare_il_promemoria(): void
    {
        $this->avvia(); // gli elementi sono tutti in sospeso, ma il passaggio non è concluso

        $this->artisan('passaggi:promemoria')->assertSuccessful();

        Mail::assertNotSent(PromemoriaPassaggio::class);
    }

    public function test_il_promemoria_e_un_compito_periodico_mensile(): void
    {
        $this->assertSame('0 8 1 * *', CompitiPeriodici::ELENCO['passaggi:promemoria']);
    }

    public function test_lo_stato_del_sistema_mostra_il_tesoriere_in_carica_le_riserve_aperte_e_gli_elementi_in_sospeso(): void
    {
        $p = $this->concluso();

        $this->actingAs($this->admin)->get(route('sistema'))->assertSee('Nora Rossi')->assertSee('1 riserve aperte', false)->assertSee('1 elementi esterni in sospeso', false)
            ->assertSee(route('passaggio.mostra', $p), false);

        $p->riserve()->update(['sciolta_il' => now(), 'sciolta_da' => $this->nuovo->id]);
        $p->elementi()->update(['stato' => 'non_serve']);
        $this->actingAs($this->admin)->get(route('sistema'))->assertSee('0 riserve aperte', false);
    }
}
