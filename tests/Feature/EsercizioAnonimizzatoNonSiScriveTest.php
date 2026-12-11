<?php

namespace Tests\Feature;

use App\Classificazione;
use App\DatiPersonali\Anonimizzazione;
use App\Esercizio\SchemaModelloD;
use App\Import\Estratto;
use App\Import\RigaEstratto;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\DestinazioneAvanzo;
use App\Models\ImportConflitto;
use App\Models\ImportEstratto;
use App\Models\Imputazione;
use App\Models\Movimento;
use App\Models\Nota;
use App\Models\RigaFigurativa;
use App\Models\Tipologia;
use App\Models\User;
use App\Models\VersioneEsercizio;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\FogliInventati;
use Tests\TestCase;

/**
 * Dopo l'anonimizzazione (#69, #27) un esercizio non si scrive più, anche se non è depositato: niente nomi nuovi in chiaro in un anno già ripulito.
 * Vale per movimenti, classificazione, giustificativi, import e note. Dati inventati.
 */
class EsercizioAnonimizzatoNonSiScriveTest extends TestCase
{
    use FogliInventati, RefreshDatabase;

    private User $tesoriere;

    private Conto $cassa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local'); // l'anteprima di un estratto non deve restare sul disco vero
        $this->travelTo('2027-04-20 10:00');
        $this->tesoriere = $this->utenteCon('Tesoriere');
        $this->cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
    }

    private function anonimizza(int $anno = 2026): void
    {
        DatiEsercizio::updateOrCreate(['esercizio' => $anno], ['criterio_riparto' => 'ricavi', 'figurativi_dichiarati' => false, 'anonimizzato_il' => now()]);
    }

    private function movimento(string $data = '2026-03-01'): Movimento
    {
        $m = Movimento::factory()->create(['conto_id' => $this->cassa->id, 'verso' => 'uscita', 'importo' => 5000, 'data' => $data, 'manuale' => true, 'inserito_da' => $this->tesoriere->id, 'stato' => 'proposto']);
        Imputazione::create(['movimento_id' => $m->id, 'importo' => 5000, 'area' => 'E', 'tipologia_id' => Tipologia::where('nome', 'Utenze')->firstOrFail()->id]);

        return $m;
    }

    public function test_un_movimento_di_un_esercizio_anonimizzato_non_si_scrive_ne_si_classifica_ne_si_elimina(): void
    {
        $m = $this->movimento();
        $this->anonimizza();
        $this->actingAs($this->tesoriere);
        $nuovo = ['data' => '2026-04-01', 'verso' => 'uscita', 'importo' => '10,00', 'descrizione' => 'Pagato a Giulia Bianchi'];

        $this->post("/conti/{$this->cassa->id}/movimenti", $nuovo)->assertSessionHasErrors('movimento');
        $this->put("/movimenti/{$m->id}", ['descrizione' => 'Cambiata'] + $nuovo)->assertSessionHasErrors('movimento');
        $this->post("/movimenti/{$m->id}/ritiro")->assertSessionHasErrors('movimento');
        $this->post("/movimenti/{$m->id}/eliminazione", ['motivazione' => 'Doppione'])->assertSessionHasErrors('movimento');
        $this->put("/movimenti/{$m->id}/classificazione", ['imputazioni' => [['importo' => '50,00', 'tipologia_id' => Tipologia::where('nome', 'Utenze')->firstOrFail()->id, 'area' => 'E']]])->assertSessionHasErrors('movimento');
        $this->post("/movimenti/{$m->id}/giustificativi", ['riferimento' => 'Ricevuta di Giulia Bianchi'])->assertSessionHasErrors('movimento');
        $this->post("/movimenti/{$m->id}/conferma", ['versione' => Classificazione::versione($m)])->assertSessionHasErrors('movimento');

        $this->assertSame(1, Movimento::count());
        $m->refresh();
        $this->assertSame(['Ghiaccio per la festa', 'proposto', 0], [$m->descrizione, $m->stato, $m->giustificativi()->count()]);
    }

    public function test_un_import_non_aggiunge_movimenti_a_un_esercizio_anonimizzato(): void
    {
        $banca = Conto::factory()->create(['tipo' => 'banca', 'nome' => 'Conto corrente', 'formato_import' => 'credit_agricole_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 120000]);
        $csv = file_get_contents(base_path('tests/fixtures/credit-agricole/aprile-2026.csv'));
        $this->actingAs($this->tesoriere)->post("/conti/{$banca->id}/import", ['estratto' => UploadedFile::fake()->createWithContent('aprile.csv', $csv)])->assertSessionHasNoErrors();
        $import = ImportEstratto::latest('id')->firstOrFail();
        $this->anonimizza();

        // #96: le righe dell'anno anonimizzato si scartano in silenzio (come «presenti»), senza errore e senza movimenti nuovi.
        $this->post("/import/{$import->id}/conferma")->assertSessionHasNoErrors();

        $this->assertSame(0, Movimento::count());
    }

    /** Carica e conferma un estratto, anonimizza il 2026, lo ricarica e lo conferma: i nomi non devono rientrare in `import_conflitti`. */
    private function ricaricaDopoAnonimizzazione(Conto $conto, string $contenuto, string $nome, string $file = 'estratto.csv'): void
    {
        $carica = fn () => $this->actingAs($this->tesoriere)->post("/conti/{$conto->id}/import", ['estratto' => UploadedFile::fake()->createWithContent($file, $contenuto)])->assertSessionHasNoErrors();
        $carica();
        $this->post('/import/'.ImportEstratto::latest('id')->firstOrFail()->id.'/conferma')->assertSessionHasNoErrors();
        $this->travelTo('2037-02-10 10:00');
        Anonimizzazione::conferma($this->utenteCon('Amministratore'), 2026);
        $this->assertStringNotContainsStringIgnoringCase($nome, Movimento::where('conto_id', $conto->id)->pluck('descrizione')->join('|'), 'il testo è cambiato: la riga del file non è più «uguale»');

        $carica();
        $this->post('/import/'.ImportEstratto::latest('id')->firstOrFail()->id.'/conferma')->assertSessionHasNoErrors();

        $this->assertSame(0, ImportConflitto::count());
        $this->assertStringNotContainsStringIgnoringCase($nome, DB::table('import_conflitti')->get()->toJson());
    }

    public function test_ricaricare_un_estratto_di_un_esercizio_anonimizzato_non_fa_rientrare_i_nomi_nei_conflitti(): void
    {
        $banca = Conto::factory()->create(['tipo' => 'banca', 'nome' => 'Conto corrente', 'formato_import' => 'credit_agricole_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 120000]);

        $this->ricaricaDopoAnonimizzazione($banca, file_get_contents(base_path('tests/fixtures/credit-agricole/aprile-2026.csv')), 'MARIO');
    }

    public function test_vale_anche_per_paypal(): void
    {
        $paypal = Conto::factory()->create(['tipo' => 'paypal', 'nome' => 'PayPal', 'formato_import' => 'paypal_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 5000]);

        $this->ricaricaDopoAnonimizzazione($paypal, file_get_contents(base_path('tests/fixtures/paypal/marzo-2026.csv')), 'Donatrice');
    }

    public function test_vale_anche_per_satispay(): void
    {
        $satispay = Conto::factory()->create(['tipo' => 'satispay', 'nome' => 'Satispay', 'formato_import' => 'satispay_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 1000]);
        $this->utenteCon('Consigliere', [], ['name' => 'Donatrice Finta']); // il dizionario del mascheratore sono gli utenti
        $csv = str_replace('Banchetto di prova', 'Bonifico da Donatrice Finta', file_get_contents(base_path('tests/fixtures/satispay/transazioni-maggio-2026.csv')));

        $this->ricaricaDopoAnonimizzazione($satispay, $csv, 'Donatrice');
    }

    public function test_vale_anche_per_il_foglio_cassa(): void
    {
        $cassa = Conto::factory()->create(['tipo' => 'cassa', 'nome' => 'Cassa del foglio', 'formato_import' => 'foglio_cassa', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 50000]);
        $this->utenteCon('Consigliere', [], ['name' => 'Donatrice Finta']); // il dizionario del mascheratore sono gli utenti
        $foglio = self::xlsx(['Mappatura' => [['x']], 'Cassa' => [
            ['Cassa 2026'], ['Data', 'Nuova causale', 'Descrizione', 'Rif. documento', 'Entrate', 'Uscite', 'Saldo'], [null, null, 'Saldo iniziale', null, null, null, 500],
            [new DateTimeImmutable('2026-01-10'), 'Causale mai vista', 'Rimborso a Donatrice Finta', 'F1', null, 80.5, 419.5], ['Totale', null, null, null, 0, 80.5],
        ]]);

        $this->ricaricaDopoAnonimizzazione($cassa, $foglio, 'Donatrice', 'cassa.xlsx');
    }

    public function test_una_nota_non_si_scrive_ne_si_corregge_su_un_esercizio_anonimizzato(): void
    {
        $m = $this->movimento();
        $this->actingAs($this->tesoriere)->post("/movimenti/{$m->id}/note", ['testo' => 'Prima'])->assertSessionHasNoErrors();
        $nota = Nota::sole();
        $this->anonimizza();

        $this->post("/movimenti/{$m->id}/note", ['testo' => 'Pagato da Giulia Bianchi'])->assertSessionHasErrors('testo');
        $this->put("/note/{$nota->id}", ['testo' => 'Pagato da Giulia Bianchi'])->assertSessionHasErrors('testo');

        $this->assertSame(['Prima'], Nota::pluck('testo')->all());
    }

    public function test_i_dati_dell_esercizio_l_annotazione_e_la_riapertura_non_si_scrivono_su_un_esercizio_anonimizzato(): void
    {
        $this->movimento();
        $this->anonimizza();
        DB::table('dati_esercizio')->where('esercizio', 2026)->update(['stato' => 'approvato', 'versione' => 1]);
        VersioneEsercizio::create(['esercizio' => 2026, 'numero' => 1, 'approvata_il' => '2027-01-10', 'criterio_secondarieta' => 'A', 'esito_secondarieta' => 'rispettato', 'stato_2bis' => 'pareggio', 'istantanea' => []]);
        $figurativa = RigaFigurativa::create(['esercizio' => 2026, 'tipo' => 'provento', 'area' => 'B', 'descrizione' => 'Ore di volontariato', 'importo' => 1000]);
        $destinazione = DestinazioneAvanzo::create(['esercizio' => 2026, 'descrizione' => 'Fondo', 'importo' => 1000]);
        $this->actingAs($this->tesoriere);
        $areaFigurativa = array_key_first(SchemaModelloD::figurativi());

        $this->put('/esercizi/2026/dati', ['criterio_riparto' => 'costi_diretti', 'dipendenti_medi' => '3'])->assertSessionHasErrors('stato');
        $this->post('/esercizi/2026/dati/figurativi', ['tipo' => 'provento', 'area' => $areaFigurativa, 'descrizione' => 'Giulia Bianchi', 'importo' => '10,00'])->assertSessionHasErrors('stato');
        $this->delete("/esercizi/2026/dati/figurativi/{$figurativa->id}")->assertSessionHasErrors('stato');
        $this->post('/esercizi/2026/dati/destinazione', ['descrizione' => 'Giulia Bianchi', 'importo' => '10,00'])->assertSessionHasErrors('stato');
        $this->delete("/esercizi/2026/dati/destinazione/{$destinazione->id}")->assertSessionHasErrors('stato');
        $this->put('/esercizi/2026/test/annotazione', ['testo' => 'Lo ha chiesto Giulia Bianchi'])->assertSessionHasErrors('stato');
        $amministratore = $this->utenteCon('Amministratore');
        $this->actingAs($amministratore)->withSession(['auth.password_confirmed_at' => now()->unix()])->post('/esercizi/2026/riapertura', ['motivazione' => 'Lo ha chiesto Giulia Bianchi'])->assertSessionHasErrors('stato');

        $dati = DatiEsercizio::per(2026);
        $this->assertSame(['ricavi', 'approvato', null], [$dati->criterio_riparto, $dati->stato, $dati->annotazione_in_calce]);
        $this->assertSame([1, 1], [RigaFigurativa::count(), DestinazioneAvanzo::count()]);
        $this->assertNull(VersioneEsercizio::where('esercizio', 2026)->value('motivazione_riapertura'));
    }

    /**
     * #96: dopo l'anonimizzazione la chiave dei movimenti è casuale e conta l'anno della riga del file, non la chiave: con un codice (PayPal) una riga dell'anno anonimizzato è «presente»
     * anche se la chiave non coincide. Il limite noto (shortcut in `Conto::classifica`): la stessa transazione con la data del giorno dopo, in un anno non anonimizzato, non si riconosce più.
     */
    public function test_una_riga_dell_anno_anonimizzato_si_scarta_e_una_con_la_data_di_un_altro_anno_e_il_limite_noto(): void
    {
        $paypal = Conto::factory()->create(['tipo' => 'paypal', 'nome' => 'PayPal', 'formato_import' => 'paypal_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2026-01-01', 'saldo_iniziale' => 0]);
        Movimento::factory()->create(['conto_id' => $paypal->id, 'verso' => 'entrata', 'importo' => 2000, 'data' => '2026-12-31', 'chiave' => 'anon:'.bin2hex(random_bytes(16)), 'descrizione' => '[controparte PayPal]']);
        $this->anonimizza(2026);
        $stessoAnno = new RigaEstratto('2026-12-31', null, 'Pagamento ricevuto', 'Donatrice Finta', 2000, null, 'COD123');
        $giornoDopo = new RigaEstratto('2027-01-01', null, 'Pagamento ricevuto', 'Donatrice Finta', 2000, null, 'COD123');

        $esito = $paypal->classifica(new Estratto([$stessoAnno, $giornoDopo], null, null));

        $this->assertSame([1, 1, 0], [count($esito['nuove']), count($esito['presenti']), count($esito['conflitti'])]);
        $this->assertSame('2027-01-01', $esito['nuove'][0]->data);
        $this->assertSame(0, ImportConflitto::count());
    }

    public function test_un_esercizio_non_anonimizzato_si_scrive_come_prima(): void
    {
        $this->anonimizza(2025);
        $m = $this->movimento();

        $this->actingAs($this->tesoriere)->post("/movimenti/{$m->id}/note", ['testo' => 'Va bene'])->assertSessionHasNoErrors();
        $this->post("/conti/{$this->cassa->id}/movimenti", ['data' => '2026-04-01', 'verso' => 'uscita', 'importo' => '10,00', 'descrizione' => 'Ghiaccio'])->assertSessionHasNoErrors();

        $this->assertSame(2, Movimento::count());
    }
}
