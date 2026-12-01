<?php

namespace Tests\Feature;

use App\CompitiPeriodici;
use App\Mail\AnonimizzazioneProposta;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\Movimento;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** L'avviso di anonimizzazione (#69, #27): il 1° gennaio, a Amministratore e Tesoriere, per gli esercizi finiti da 10 anni; poi ogni mese dal 1° aprile finché non è confermata. Nomi inventati. */
class AnonimizzazioneAvvisoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Bianchi']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Verdi']);
        $this->utenteCon('Consigliere', [], ['name' => 'Carlo Neri']);
        TesoriereInCarica::create(['user_id' => $this->tesoriere->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
        $conto = Conto::factory()->create(['aperto_il' => '2025-01-01', 'saldo_iniziale' => 0]);
        foreach (['2026-03-02', '2026-12-31', '2027-01-15'] as $data) {
            Movimento::factory()->create(['conto_id' => $conto->id, 'data' => $data, 'inserito_da' => $this->tesoriere->id]);
        }
    }

    private function avvisa(string $quando): void
    {
        $this->travelTo($quando.' 08:00');
        $this->artisan('anonimizzazione:avvisa')->assertSuccessful();
    }

    public function test_il_primo_gennaio_avvisa_amministratore_e_tesoriere_degli_esercizi_finiti_da_dieci_anni(): void
    {
        $this->avvisa('2037-01-01');

        foreach ([$this->admin, $this->tesoriere] as $persona) {
            Mail::assertSent(AnonimizzazioneProposta::class, fn (AnonimizzazioneProposta $m) => $m->hasTo($persona->email) && $m->anni === [2026]
                && $m->assertSeeInText('2026') && $m->assertSeeInText(route('dati-personali')));
        }
        Mail::assertSentCount(2); // non un Consigliere
    }

    public function test_senza_un_tesoriere_in_carica_l_avviso_va_a_chi_ha_il_ruolo_tesoriere(): void
    {
        TesoriereInCarica::query()->delete();

        $this->avvisa('2037-01-01');

        foreach ([$this->admin, $this->tesoriere] as $persona) {
            Mail::assertSent(AnonimizzazioneProposta::class, fn (AnonimizzazioneProposta $m) => $m->hasTo($persona->email));
        }
        Mail::assertSentCount(2);
    }

    public function test_un_esercizio_non_ancora_scaduto_non_si_propone(): void
    {
        $this->avvisa('2036-01-01'); // il 2026 è finito da 9 anni

        Mail::assertNothingSent();
    }

    public function test_a_febbraio_e_a_marzo_non_si_ripete_da_aprile_ogni_mese_finche_non_e_confermata(): void
    {
        $this->avvisa('2037-02-01');
        $this->avvisa('2037-03-01');
        Mail::assertNothingSent();

        $this->avvisa('2037-04-01');
        $this->avvisa('2037-05-01');
        Mail::assertSentCount(4);

        DatiEsercizio::sottoBlocco($this->admin, 2026, fn (DatiEsercizio $d) => $d->forceFill(['anonimizzato_il' => now()])->save());
        $this->avvisa('2037-06-01');
        Mail::assertSentCount(4); // confermata: niente più avvisi
    }

    public function test_un_esercizio_non_confermato_resta_in_elenco_l_anno_dopo_con_quello_nuovo(): void
    {
        $this->avvisa('2038-01-01'); // il 2026 non è stato confermato; il 2027 compie 10 anni adesso

        Mail::assertSent(AnonimizzazioneProposta::class, fn (AnonimizzazioneProposta $m) => $m->hasTo($this->admin->email) && $m->anni === [2026, 2027]);
    }

    public function test_a_febbraio_dell_anno_dopo_si_ripete_per_l_esercizio_rimasto_senza_conferma(): void
    {
        $this->avvisa('2038-02-01'); // il 2026 è scaduto da gennaio 2037 e non è confermato: il suo avviso vale ogni mese

        Mail::assertSent(AnonimizzazioneProposta::class, fn (AnonimizzazioneProposta $m) => $m->hasTo($this->admin->email) && $m->anni === [2026, 2027]);
    }

    public function test_e_un_compito_periodico_mensile(): void
    {
        $this->assertSame('0 8 1 * *', CompitiPeriodici::ELENCO['anonimizzazione:avvisa']);
    }
}
