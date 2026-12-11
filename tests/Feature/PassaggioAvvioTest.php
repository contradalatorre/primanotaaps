<?php

namespace Tests\Feature;

use App\Models\Passaggio;
use App\Models\RegistroModifica;
use App\Models\TesoriereInCarica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** L'avvio e l'annullamento del passaggio di consegne (#70, #28): chi avvia, uno alla volta, annullabile con motivo. Nomi inventati. */
class PassaggioAvvioTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $uscente;

    private User $nuovo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00');
        $this->admin = $this->utenteCon('Amministratore', utente: ['name' => 'Anna Bianchi']);
        $this->uscente = $this->utenteCon('Tesoriere', utente: ['name' => 'Ugo Neri']);
        $this->nuovo = $this->utenteCon('Tesoriere', utente: ['name' => 'Nora Rossi']);
        TesoriereInCarica::create(['user_id' => $this->uscente->id, 'dal' => '2026-01-01', 'iniziale' => 1]);
    }

    private function avvia(?User $da = null, ?int $nuovo = null)
    {
        return $this->actingAs($da ?? $this->admin)->from(route('passaggio'))->post(route('passaggio.avvia'), ['nuovo_id' => $nuovo ?? $this->nuovo->id]);
    }

    public function test_un_amministratore_avvia_il_passaggio_dal_tesoriere_in_carica_al_nuovo(): void
    {
        $r = $this->avvia();

        $passaggio = Passaggio::sole();
        $r->assertRedirect(route('passaggio.mostra', $passaggio));
        $this->assertSame('avviato', $passaggio->stato);
        $this->assertSame([$this->uscente->id, $this->nuovo->id, $this->admin->id], [$passaggio->uscente_id, $passaggio->nuovo_id, $passaggio->avviato_da]);
        $this->assertSame(1, RegistroModifica::where('oggetto_tipo', 'passaggio_consegne')->where('azione', 'avviato')->count());
        $this->assertSame($this->uscente->id, TesoriereInCarica::attuale()->user_id); // il tesoriere in carica cambia solo con la presa in carico
        $this->actingAs($this->admin)->get(route('passaggio.mostra', $passaggio))->assertOk()->assertSee('Ugo Neri')->assertSee('Nora Rossi')->assertSee('avviato');
    }

    public function test_il_nuovo_tesoriere_non_puo_avviare_il_proprio_passaggio_e_si_rimanda_all_account_di_emergenza(): void
    {
        $this->assegna($this->nuovo, 'Amministratore');

        $this->avvia($this->nuovo)->assertSessionHasErrors('nuovo_id');

        $this->assertSame(0, Passaggio::count());
        $this->assertStringContainsString('account di emergenza', session('errors')->first('nuovo_id'));
    }

    public function test_senza_il_permesso_non_si_avvia(): void
    {
        $this->avvia($this->uscente)->assertForbidden();
        $this->avvia($this->utenteCon('Consigliere'))->assertForbidden();

        $this->assertSame(0, Passaggio::count());
    }

    public function test_serve_un_tesoriere_in_carica_e_il_nuovo_e_un_altro_che_entra_con_il_suo_account(): void
    {
        $this->avvia(nuovo: $this->uscente->id)->assertSessionHasErrors('nuovo_id'); // l'uscente non passa a se stesso
        $esterno = $this->utenteCon('Lettore esterno', ['scade_il' => now()->addMonth()->toDateString()], ['esterno' => true]);
        $this->avvia(nuovo: $esterno->id)->assertSessionHasErrors('nuovo_id');
        $emergenza = User::factory()->create(['emergenza' => true]);
        $this->avvia(nuovo: $emergenza->id)->assertSessionHasErrors('nuovo_id');
        $this->assertSame(0, Passaggio::count());

        TesoriereInCarica::query()->delete();
        $this->avvia()->assertSessionHasErrors('nuovo_id'); // nessun tesoriere in carica: prima lo si indica
        $this->assertSame(0, Passaggio::count());
    }

    public function test_un_passaggio_alla_volta(): void
    {
        $this->avvia()->assertRedirect();
        $altro = $this->utenteCon('Tesoriere');

        $this->avvia(nuovo: $altro->id)->assertSessionHasErrors('nuovo_id');

        $this->assertSame(1, Passaggio::count());
    }

    public function test_l_amministratore_annulla_con_un_motivo_e_poi_se_ne_puo_avviare_un_altro(): void
    {
        $this->avvia();
        $passaggio = Passaggio::sole();

        $this->actingAs($this->admin)->from(route('passaggio.mostra', $passaggio))->post(route('passaggio.annulla', $passaggio), ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->assertSame('avviato', $passaggio->fresh()->stato);

        $this->actingAs($this->admin)->post(route('passaggio.annulla', $passaggio), ['motivo' => 'Avviato per sbaglio con la persona sbagliata'])->assertRedirect(route('passaggio.mostra', $passaggio));
        $passaggio->refresh();
        $this->assertSame('annullato', $passaggio->stato);
        $this->assertSame('Avviato per sbaglio con la persona sbagliata', $passaggio->motivo_annullamento);
        $this->assertSame($this->admin->id, $passaggio->annullato_da);
        $this->assertSame(1, RegistroModifica::where('oggetto_tipo', 'passaggio_consegne')->where('azione', 'annullato')->where('motivazione', 'Avviato per sbaglio con la persona sbagliata')->count());

        $this->actingAs($this->admin)->from(route('passaggio.mostra', $passaggio))->post(route('passaggio.annulla', $passaggio), ['motivo' => 'ancora'])->assertSessionHasErrors('stato');
        $this->avvia()->assertRedirect(); // l'annullato non occupa il posto
        $this->assertSame(2, Passaggio::count());
    }

    public function test_solo_chi_gestisce_il_passaggio_lo_annulla(): void
    {
        $this->avvia();
        $passaggio = Passaggio::sole();

        $this->actingAs($this->uscente)->post(route('passaggio.annulla', $passaggio), ['motivo' => 'non voglio'])->assertForbidden();

        $this->assertSame('avviato', $passaggio->fresh()->stato);
    }

    public function test_la_pagina_del_passaggio_la_legge_chi_legge_il_registro_o_la_storia_ma_non_il_lettore_esterno(): void
    {
        $this->avvia();
        $passaggio = Passaggio::sole();

        foreach (['Tesoriere', 'Consigliere'] as $ruolo) {
            $this->actingAs($this->utenteCon($ruolo))->get(route('passaggio.mostra', $passaggio))->assertOk();
        }
        $this->actingAs($this->utenteCon('Lettore esterno', ['scade_il' => now()->addMonth()->toDateString()], ['esterno' => true]))
            ->get(route('passaggio.mostra', $passaggio))->assertForbidden();
    }

    /** #95: le parti leggono la loro pagina finché hanno l'accesso (`Vedere`, come `Passaggi::parte`): una revoca arrivata dopo l'avvio vale anche per la lettura. */
    public function test_dopo_la_revoca_le_parti_non_leggono_piu_la_pagina_del_passaggio_in_corso(): void
    {
        $this->avvia();
        $passaggio = Passaggio::sole();
        $this->actingAs($this->uscente)->get(route('passaggio.mostra', $passaggio))->assertOk();
        $this->actingAs($this->nuovo)->get(route('passaggio.mostra', $passaggio))->assertOk();

        $this->uscente->assegnazioni()->delete();
        $this->nuovo->assegnazioni()->delete();

        $this->actingAs($this->uscente->fresh())->get(route('passaggio.mostra', $passaggio))->assertForbidden();
        $this->actingAs($this->nuovo->fresh())->get(route('passaggio.mostra', $passaggio))->assertForbidden();
    }
}
