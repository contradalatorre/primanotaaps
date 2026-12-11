<?php

namespace Tests\Feature;

use App\Models\Conto;
use App\Models\ImportConflitto;
use App\Models\ImportEstratto;
use App\Models\Movimento;
use App\Models\RegistroModifica;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La chiave dei movimenti (`sha1(data|importo|descrizione|saldo)`) contiene ancora la descrizione: chi ha il dump può provare i nomi dei soci (#96).
 * All'anonimizzazione diventa casuale, e ricaricare lo stesso estratto non rimette dentro né nomi né movimenti. Nomi inventati.
 */
class AnonimizzazioneChiaviTest extends TestCase
{
    use RefreshDatabase;

    private const NOME = 'Giulia Bianchi';

    private User $admin;

    private User $tesoriere;

    private Conto $banca;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $this->travelTo('2027-02-10 10:00');
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Verdi']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Neri']);
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]); // il dizionario del mascheratore sono gli utenti
        $this->banca = Conto::factory()->create(['tipo' => 'banca', 'nome' => 'Conto corrente', 'formato_import' => 'credit_agricole_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
    }

    private function estratto(): string
    {
        return implode("\r\n", ['Data Op.;Data Val.;Causale;Descrizione;Importo;Saldo Parziale', ';;Saldo Iniziale;;;0,00',
            '03/05/2016;03/05/2016;GIROCONTO/BONIFICO;ORD: '.self::NOME.' QUOTA 2016;25,00;25,00', '04/05/2016;04/05/2016;COMMISSIONI/SPESE;CANONE;\'-1,00;24,00', ';;Saldo Contabile;;;24,00'])."\r\n";
    }

    private function importa(): ImportEstratto
    {
        $this->actingAs($this->tesoriere)->post('/conti/'.$this->banca->id.'/import', ['estratto' => UploadedFile::fake()->createWithContent('estratto.csv', $this->estratto())])->assertSessionHasNoErrors();
        $import = ImportEstratto::latest('id')->firstOrFail();
        $this->actingAs($this->tesoriere)->post("/import/{$import->id}/conferma")->assertSessionHasNoErrors();

        return $import->refresh();
    }

    private function anonimizza(): void
    {
        $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route('anonimizzazione.conferma', 2016))->assertSessionHasNoErrors();
    }

    public function test_la_chiave_diventa_casuale_e_ricaricare_lo_stesso_estratto_non_rimette_niente(): void
    {
        $this->importa();
        $prima = Movimento::orderBy('id')->pluck('chiave', 'id');
        $this->assertSame(sha1(implode('|', ['2016-05-03', 2500, 'ORD: '.self::NOME.' QUOTA 2016', 2500])), $prima->first(), 'prima dell’anonimizzazione la chiave è quella dell’estratto');

        $this->anonimizza();

        $dopo = Movimento::orderBy('id')->pluck('chiave', 'id');
        $this->assertCount(2, $dopo->unique());
        foreach ($dopo as $id => $chiave) {
            $this->assertMatchesRegularExpression('/^anon:[0-9a-f]{32}$/', $chiave);
            $this->assertNotSame($prima[$id], $chiave);
        }
        $this->assertStringNotContainsString('Bianchi', json_encode(Movimento::all()));
        // Le chiavi di prima (sha1 con la descrizione) non restano da nessuna parte: né nei movimenti né nel registro né nei conflitti.
        $tutto = json_encode(Movimento::withTrashed()->get()).DB::table('registro_modifiche')->get()->toJson().DB::table('import_conflitti')->get()->toJson().DB::table('import_estratti')->get()->toJson();
        foreach ($prima as $chiave) {
            $this->assertStringNotContainsString($chiave, $tutto);
        }

        $ricarica = $this->importa();

        $this->assertSame(2, Movimento::count(), 'nessun movimento nuovo');
        $this->assertSame($dopo->all(), Movimento::orderBy('id')->pluck('chiave', 'id')->all());
        $this->assertSame(0, ImportConflitto::count());
        $this->assertSame('confermato', $ricarica->stato);
        $this->assertStringNotContainsString('Bianchi', json_encode(Movimento::all()).DB::table('import_conflitti')->get()->toJson().RegistroModifica::all()->toJson());
    }

    public function test_l_anteprima_dello_stesso_estratto_dopo_l_anonimizzazione_dice_presenti_e_non_nuovi(): void
    {
        $this->importa();
        $this->anonimizza();

        $this->actingAs($this->tesoriere)->post('/conti/'.$this->banca->id.'/import', ['estratto' => UploadedFile::fake()->createWithContent('estratto.csv', $this->estratto())])->assertSessionHasNoErrors();
        $classi = $this->banca->fresh()->classifica(ImportEstratto::latest('id')->firstOrFail()->estratto());

        $this->assertSame([0, 2, 0], [count($classi['nuove']), count($classi['presenti']), count($classi['conflitti'])]);
    }
}
