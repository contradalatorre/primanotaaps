<?php

namespace Tests\Feature;

use App\Esercizio\Tabelle;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Il tesoriere in carica (#70, #28): uno solo, indicato dall'Amministratore al primo avvio; il «predisposto da» dei prospetti. Nomi inventati. */
class TesoriereInCaricaTest extends TestCase
{
    use RefreshDatabase;

    public function test_l_amministratore_indica_il_tesoriere_in_carica_al_primo_avvio(): void
    {
        $this->travelTo('2027-02-10 10:00');
        $admin = $this->utenteCon('Amministratore');
        $maria = $this->utenteCon('Tesoriere', utente: ['name' => 'Maria Verdi']);

        $this->actingAs($admin)->get(route('passaggio'))->assertOk()->assertSee('Nessun tesoriere in carica');
        $this->actingAs($admin)->post(route('tesoriere.indica'), ['user_id' => $maria->id])->assertRedirect(route('passaggio'));

        $this->assertSame($maria->id, TesoriereInCarica::attuale()->user_id);
        $this->actingAs($admin)->get(route('passaggio'))->assertSee('Maria Verdi')->assertSee('dal 10/02/2027');
        $this->assertSame(1, RegistroModifica::where('oggetto_tipo', 'tesoriere_in_carica')->where('user_id', $admin->id)->count());
    }

    public function test_si_indica_una_volta_sola_poi_serve_un_passaggio_di_consegne(): void
    {
        $admin = $this->utenteCon('Amministratore');
        $maria = $this->utenteCon('Tesoriere');
        $luca = $this->utenteCon('Tesoriere');
        $this->actingAs($admin)->post(route('tesoriere.indica'), ['user_id' => $maria->id]);

        $this->actingAs($admin)->from(route('passaggio'))->post(route('tesoriere.indica'), ['user_id' => $luca->id])
            ->assertRedirect(route('passaggio'))->assertSessionHasErrors('user_id');

        $this->assertSame($maria->id, TesoriereInCarica::attuale()->user_id);
        $this->assertSame(1, TesoriereInCarica::count());
    }

    public function test_senza_il_permesso_non_si_indica(): void
    {
        $tesoriere = $this->utenteCon('Tesoriere');

        $this->actingAs($tesoriere)->post(route('tesoriere.indica'), ['user_id' => $tesoriere->id])->assertForbidden();
        $this->assertNull(TesoriereInCarica::attuale());
    }

    public function test_un_esterno_o_l_account_di_emergenza_non_sono_tesorieri_in_carica(): void
    {
        $admin = $this->utenteCon('Amministratore');
        $esterno = $this->utenteCon('Lettore esterno', ['scade_il' => now()->addMonth()->toDateString()], ['esterno' => true]);
        $emergenza = User::factory()->create(['emergenza' => true]);

        foreach ([$esterno, $emergenza] as $non) {
            $this->actingAs($admin)->from(route('passaggio'))->post(route('tesoriere.indica'), ['user_id' => $non->id])->assertSessionHasErrors('user_id');
        }
        $this->assertNull(TesoriereInCarica::attuale());
    }

    public function test_il_piede_dei_prospetti_dice_predisposto_da_il_tesoriere_in_carica(): void
    {
        $ora = now()->setDate(2026, 12, 20)->setTime(9, 30);

        $this->assertSame('Generato il 20/12/2026 09:30 · Esercizio 2026 · versione 1 (provvisoria) · predisposto da Maria Verdi', Tabelle::piede(2026, $ora, 1, false, 'Maria Verdi'));
        $this->assertSame('Generato il 20/12/2026 09:30 · Esercizio 2026 · versione 1 (provvisoria)', Tabelle::piede(2026, $ora, 1, false)); // senza tesoriere in carica non si inventa un nome
    }

    public function test_chi_ha_predisposto_un_prospetto_e_chi_era_in_carica_alla_sua_data(): void
    {
        $mario = $this->utenteCon('Tesoriere', utente: ['name' => 'Mario Blu']);
        $nora = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $mario->id, 'dal' => '2027-01-10', 'iniziale' => 1]);
        TesoriereInCarica::create(['user_id' => $nora->id, 'dal' => '2027-06-01']);

        $this->assertNull(TesoriereInCarica::il(now()->setDate(2027, 1, 9)));
        $this->assertSame('Mario Blu', TesoriereInCarica::il(now()->setDate(2027, 5, 31))->utente->name);
        $this->assertSame('Nora Rossi', TesoriereInCarica::il(now()->setDate(2027, 6, 1))->utente->name);
    }

    /** Una presa in carico nello stesso giorno ma dopo non cambia il nome di chi era in carica prima. */
    public function test_nello_stesso_giorno_conta_anche_l_ora(): void
    {
        $mario = $this->utenteCon('Tesoriere', utente: ['name' => 'Mario Blu']);
        $nora = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $mario->id, 'dal' => '2027-01-10 08:00:00', 'iniziale' => 1]);
        TesoriereInCarica::create(['user_id' => $nora->id, 'dal' => '2027-06-01 15:00:00']);

        $this->assertSame('Mario Blu', TesoriereInCarica::il(now()->setDateTime(2027, 6, 1, 10, 0))->utente->name);
        $this->assertSame('Nora Rossi', TesoriereInCarica::il(now()->setDateTime(2027, 6, 1, 15, 0))->utente->name);
    }

    public function test_il_pdf_scaricato_si_produce_anche_con_il_tesoriere_in_carica(): void
    {
        $admin = $this->utenteCon('Amministratore');
        $this->actingAs($admin)->post(route('tesoriere.indica'), ['user_id' => $this->utenteCon('Tesoriere')->id]);

        $r = $this->actingAs($admin)->get('/esercizi/2026/modello-d/pdf');

        $r->assertOk();
        $this->assertStringStartsWith('%PDF-', $r->getContent());
    }
}
