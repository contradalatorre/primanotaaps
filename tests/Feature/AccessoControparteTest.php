<?php

namespace Tests\Feature;

use App\Mail\AvvisoAmministratori;
use App\Models\Conto;
use App\Models\Movimento;
use App\Models\RegistroAccesso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Il diritto di accesso (#69, #27): l'Amministratore cerca i movimenti di una controparte e li esporta. La controparte sta nella descrizione. Nomi inventati. */
class AccessoControparteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Conto $cassa;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-10 10:00');
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Verdi', 'email' => 'anna.verdi@associazione.example']);
        $this->cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
        $this->movimento('2016-06-02', 'Rimborso benzina a Giulia Bianchi', 5000, ['tipo_controparte' => 'socio']);
        $this->movimento('2026-03-02', 'BONIFICO DA BIANCHI GIULIA CAUSALE QUOTA', 3000, ['verso' => 'entrata', 'tipo_controparte' => 'socio']);
        $this->movimento('2026-04-02', 'Caffè per Giulià Bianchi', 700, ['eliminato_il' => '2026-04-03', 'eliminato_da' => $this->admin->id]);
        $this->movimento('2026-05-02', 'Ghiaccio da Carlo Neri', 900);
        $this->movimento('2026-05-03', '100% fiori Bianchi snc', 1100);
    }

    private function movimento(string $data, string $descrizione, int $importo, array $altro = []): Movimento
    {
        return Movimento::factory()->create($altro + ['conto_id' => $this->cassa->id, 'data' => $data, 'descrizione' => $descrizione, 'importo' => $importo, 'inserito_da' => $this->admin->id]);
    }

    private function cerca(string $q): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('dati-personali.cerca'), ['q' => $q]);
    }

    public function test_cerca_per_nome_in_qualunque_ordine_senza_badare_a_maiuscole_e_accenti_anche_tra_gli_eliminati(): void
    {
        $this->cerca('giulia BIANCHI')->assertOk()
            ->assertSee('Rimborso benzina a Giulia Bianchi')->assertSee('BONIFICO DA BIANCHI GIULIA')->assertSee('Caffè per Giulià Bianchi')
            ->assertDontSee('Carlo Neri')->assertDontSee('fiori Bianchi snc')
            ->assertSee('3 movimenti');
    }

    public function test_un_segno_di_percentuale_nella_ricerca_non_e_un_jolly(): void
    {
        $this->cerca('100%')->assertOk()->assertSee('fiori Bianchi snc')->assertDontSee('Carlo Neri')->assertSee('1 movimento');
        $this->cerca('%%')->assertOk()->assertSee('Nessun movimento')->assertDontSee('Carlo Neri');
    }

    public function test_senza_ricerca_niente_elenco_e_un_testo_troppo_corto_si_rifiuta(): void
    {
        $this->actingAs($this->admin)->get(route('dati-personali'))->assertOk()->assertDontSee('Rimborso benzina');
        $this->cerca('a')->assertSessionHasErrors('q');
    }

    public function test_e_solo_dell_amministratore(): void
    {
        $this->actingAs($this->utenteCon('Tesoriere'))->post(route('dati-personali.cerca'), ['q' => 'Bianchi'])->assertForbidden();
        $this->actingAs($this->utenteCon('Tesoriere'))->post(route('dati-personali.csv'), ['q' => 'Bianchi'])->assertForbidden();
    }

    public function test_l_esportazione_e_un_csv_con_i_nomi_nel_registro_degli_accessi_e_avvisa_gli_amministratori(): void
    {
        $this->cassa->movimenti()->first()->note()->create(['user_id' => $this->admin->id, 'testo' => 'Anticipato di tasca sua', 'dubbio' => false]);

        $risposta = $this->actingAs($this->admin)->post(route('dati-personali.csv'), ['q' => 'bianchi giulia'])->assertOk();

        $this->assertStringContainsString('Accesso_2027_', $risposta->headers->get('Content-Disposition'));
        $righe = array_map(fn (string $r) => str_getcsv($r, ';', '"', ''), explode("\n", trim(substr($risposta->getContent(), 3))));
        $this->assertSame(4, count($righe)); // intestazione e tre movimenti
        $this->assertContains('Rimborso benzina a Giulia Bianchi', array_merge(...$righe));
        $this->assertContains('Anticipato di tasca sua', array_merge(...$righe));
        $this->assertContains('Socio', array_merge(...$righe));
        $this->assertContains('Eliminato', array_merge(...$righe)); // un movimento eliminato non passa per un pagamento in più
        $this->assertSame(1, RegistroAccesso::where('evento', 'esportazione_accesso_csv_2027')->where('user_id', $this->admin->id)->count());
        Mail::assertSent(AvvisoAmministratori::class, fn (AvvisoAmministratori $m) => $m->oggetto === 'esportazione completa' && $m->hasTo('anna.verdi@associazione.example'));
    }

    public function test_il_csv_con_nessuna_riga_non_avvisa_nessuno(): void
    {
        $this->actingAs($this->admin)->post(route('dati-personali.csv'), ['q' => 'Nessuno Qui'])->assertOk();

        Mail::assertNothingSent();
    }
}
