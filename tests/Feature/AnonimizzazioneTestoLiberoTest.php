<?php

namespace Tests\Feature;

use App\Models\Conto;
use App\Models\DestinazioneAvanzo;
use App\Models\Iniziativa;
use App\Models\Movimento;
use App\Models\RaccoltaOccasionale;
use App\Models\RegistroModifica;
use App\Models\RigaFigurativa;
use App\Models\User;
use App\Models\VersioneEsercizio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * L'anonimizzazione (#69, #94) oltre ai movimenti: i conti PayPal (la descrizione è il nome di chi paga, anche se non è un utente) e il testo libero dell'esercizio
 * (righe figurative, destinazioni dell'avanzo, liberalità, riapertura, registro). Nomi inventati.
 */
class AnonimizzazioneTestoLiberoTest extends TestCase
{
    use RefreshDatabase;

    private const NOME = 'Giulia Bianchi';

    private const DONATRICE = 'Donatrice Sconosciuta';

    private User $admin;

    private User $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2027-02-10 10:00');
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Verdi']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Neri']);
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]); // il dizionario del mascheratore sono gli utenti
    }

    private function conferma(int $anno = 2016)
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->unix()])->post(route('anonimizzazione.conferma', $anno));
    }

    private function tutto(string $tabella): string
    {
        return DB::table($tabella)->get()->map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE))->join("\n");
    }

    private function movimentoDel2016(Conto $conto, string $descrizione): Movimento
    {
        return Movimento::factory()->create(['conto_id' => $conto->id, 'verso' => 'entrata', 'importo' => 2000, 'data' => '2016-05-05', 'inserito_da' => $this->tesoriere->id,
            'descrizione' => $descrizione, 'causale' => 'Pagamento ricevuto']);
    }

    public function test_su_paypal_la_descrizione_e_il_nome_di_chi_paga_e_sparisce_anche_se_non_e_un_utente(): void
    {
        $paypal = Conto::factory()->create(['tipo' => 'paypal', 'nome' => 'PayPal', 'formato_import' => 'paypal_csv', 'riga_modello_d' => 'depositi', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
        $cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
        $donazione = $this->movimentoDel2016($paypal, self::DONATRICE.' Finta');
        $altro = $this->movimentoDel2016($cassa, 'Offerta serata');
        $estratto = DB::table('import_estratti')->insertGetId(['conto_id' => $paypal->id, 'user_id' => $this->tesoriere->id, 'stato' => 'confermato', 'periodo_dal' => '2016-05-01', 'periodo_al' => '2016-05-31',
            'saldo_iniziale' => 0, 'saldo_finale' => 2000, 'righe' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $riga = ['data' => '2016-05-05', 'dataValuta' => null, 'causale' => 'Pagamento ricevuto', 'descrizione' => self::DONATRICE.' Finta', 'importo' => 2000, 'saldoParziale' => null, 'codice' => 'XYZ', 'commissione' => 0];
        DB::table('import_conflitti')->insert(['import_estratto_id' => $estratto, 'movimento_id' => $donazione->id, 'riga' => json_encode($riga), 'created_at' => now(), 'updated_at' => now()]);
        RegistroModifica::registra($this->tesoriere, $donazione, 'modificato', null, $donazione->istantanea());

        $this->conferma()->assertSessionHasNoErrors();

        $this->assertSame('[controparte PayPal]', $donazione->fresh()->descrizione);
        $this->assertSame('Pagamento ricevuto', $donazione->fresh()->causale);
        $this->assertSame('Offerta serata', $altro->fresh()->descrizione); // gli altri conti restano com'erano
        $this->assertSame('[controparte PayPal]', json_decode(DB::table('import_conflitti')->value('riga'), true)['descrizione']);
        $this->assertSame('[controparte PayPal]', RegistroModifica::where('oggetto_tipo', 'movimento')->where('oggetto_id', $donazione->id)->sole()->dopo['descrizione']);
        foreach (['movimenti', 'import_conflitti', 'registro_modifiche'] as $tabella) {
            $this->assertStringNotContainsString('Sconosciuta', $this->tutto($tabella), $tabella);
        }
    }

    public function test_il_testo_libero_dell_anno_perde_i_nomi_e_quello_degli_altri_anni_resta(): void
    {
        $this->movimentoDel2016(Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]), 'Ghiaccio');
        $nome = fn (string $testo) => $testo.' '.self::NOME;
        $figurativa = fn (int $anno) => RigaFigurativa::create(['esercizio' => $anno, 'tipo' => 'costo', 'area' => 'B', 'descrizione' => $nome('Ore di'), 'importo' => 10000]);
        $destinazione = fn (int $anno) => DestinazioneAvanzo::create(['esercizio' => $anno, 'descrizione' => $nome('Fondo per'), 'importo' => 10000, 'nota' => $nome('Deciso da')]);
        $raccolta = fn (int $anno) => RaccoltaOccasionale::create(['iniziativa_id' => Iniziativa::where('nome', 'Festa della Torre')->firstOrFail()->id, 'esercizio' => $anno, 'descrizione' => $nome('Raccolta di')]);
        $versione = fn (int $anno) => VersioneEsercizio::create(['esercizio' => $anno, 'numero' => 1, 'approvata_il' => ($anno + 1).'-05-01', 'criterio_secondarieta' => 'A', 'esito_secondarieta' => 'rispettato',
            'stato_2bis' => 'pareggio', 'istantanea' => [], 'riaperta_il' => ($anno + 1).'-06-01', 'motivazione_riapertura' => $nome('Lo ha chiesto')]);
        $f16 = $figurativa(2016);
        $f17 = $figurativa(2017);
        $d16 = $destinazione(2016);
        $d17 = $destinazione(2017);
        $r16 = $raccolta(2016);
        $r17 = $raccolta(2017);
        $l16 = $r16->liberalita()->create(['descrizione' => $nome('Torta di'), 'quantita' => 1, 'valore' => 3000, 'criterio' => 'Prezzo di mercato', 'documento' => $nome('Lettera di')]);
        $l17 = $r17->liberalita()->create(['descrizione' => $nome('Torta di'), 'quantita' => 1, 'valore' => 3000, 'criterio' => 'Prezzo di mercato', 'documento' => $nome('Lettera di')]);
        $versione(2016);
        $versione(2017);
        // il registro, come lo scrivono le azioni vere (il testo di una liberalità tolta non esiste più nella tabella)
        RegistroModifica::registra($this->tesoriere, $d16, 'creata', null, $d16->istantanea());
        RegistroModifica::registra($this->tesoriere, $d17, 'creata', null, $d17->istantanea());
        RegistroModifica::registra($this->tesoriere, $r16, 'liberalita_tolta', ['esercizio' => 2016, 'liberalita' => $nome('Torta di').' · 1 · 30,00 € · Prezzo · '.$nome('Lettera di')], null, $nome('Tolta da'));
        RegistroModifica::registra($this->tesoriere, $r17, 'liberalita_tolta', ['esercizio' => 2017, 'liberalita' => $nome('Torta di')], null);
        RegistroModifica::registra($this->tesoriere, $r16, 'modificato', null, $r16->istantanea(), $nome('Perché lo dice'));
        foreach ([2016, 2017] as $anno) {
            RegistroModifica::create(['user_id' => $this->admin->id, 'oggetto_tipo' => 'esercizio', 'oggetto_id' => $anno, 'azione' => 'riaperto', 'prima' => ['stato' => 'approvato'], 'dopo' => ['stato' => 'aperto'],
                'motivazione' => $nome('Lo ha chiesto')]);
        }

        $this->conferma()->assertSessionHasNoErrors();

        $this->assertSame('Ore di [nome]', $f16->fresh()->descrizione);
        $this->assertSame('Ore di '.self::NOME, $f17->fresh()->descrizione);
        $this->assertSame(['Fondo per [nome]', 'Deciso da [nome]'], [$d16->fresh()->descrizione, $d16->fresh()->nota]);
        $this->assertSame('Fondo per '.self::NOME, $d17->fresh()->descrizione);
        $this->assertSame('Raccolta di [nome]', $r16->fresh()->descrizione);
        $this->assertSame(['Torta di [nome]', 'Lettera di [nome]'], [$l16->fresh()->descrizione, $l16->fresh()->documento]);
        $this->assertSame('Torta di '.self::NOME, $l17->fresh()->descrizione);
        $this->assertSame('Lo ha chiesto [nome]', VersioneEsercizio::where('esercizio', 2016)->value('motivazione_riapertura'));
        $this->assertSame('Lo ha chiesto '.self::NOME, VersioneEsercizio::where('esercizio', 2017)->value('motivazione_riapertura'));
        $registro = fn (string $tipo, int $id) => RegistroModifica::where('oggetto_tipo', $tipo)->where('oggetto_id', $id);
        $this->assertSame('Fondo per [nome]', $registro('destinazione_avanzo', $d16->id)->sole()->dopo['descrizione']);
        $this->assertSame('Fondo per '.self::NOME, $registro('destinazione_avanzo', $d17->id)->sole()->dopo['descrizione']);
        $tolta = $registro('raccolta_occasionale', $r16->id)->where('azione', 'liberalita_tolta')->sole();
        $this->assertSame(['Torta di [nome] · 1 · 30,00 € · Prezzo · Lettera di [nome]', 'Tolta da [nome]'], [$tolta->prima['liberalita'], $tolta->motivazione]);
        $modificata = $registro('raccolta_occasionale', $r16->id)->where('azione', 'modificato')->sole();
        $this->assertSame(['Raccolta di [nome]', 'Perché lo dice [nome]'], [$modificata->dopo['descrizione'], $modificata->motivazione]);
        $this->assertSame('Torta di '.self::NOME, $registro('raccolta_occasionale', $r17->id)->sole()->prima['liberalita']);
        $this->assertSame('Lo ha chiesto [nome]', $registro('esercizio', 2016)->where('azione', 'riaperto')->sole()->motivazione);
        $this->assertSame('Lo ha chiesto '.self::NOME, $registro('esercizio', 2017)->where('azione', 'riaperto')->sole()->motivazione);
    }

    public function test_l_evento_va_nel_registro_come_esercizio_e_anno_come_approvazione_e_deposito(): void
    {
        $this->movimentoDel2016(Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]), 'Ghiaccio');

        $this->conferma();

        $riga = RegistroModifica::where('azione', 'anonimizzazione')->sole();
        $this->assertSame([$this->admin->id, 'esercizio', 2016], [$riga->user_id, $riga->oggetto_tipo, $riga->oggetto_id]);
        $this->actingAs($this->admin)->get(route('registro'))->assertOk()->assertSee('ha anonimizzato');
    }

    public function test_ogni_lettura_di_righe_da_riscrivere_le_blocca(): void
    {
        $m = $this->movimentoDel2016(Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]), 'Ghiaccio');
        RegistroModifica::registra($this->tesoriere, $m, 'modificato', null, $m->istantanea());
        $m->note()->create(['user_id' => $this->tesoriere->id, 'testo' => 'Nota', 'dubbio' => false]);
        DB::table('note_esercizio')->insert(['esercizio' => 2016, 'user_id' => $this->tesoriere->id, 'modello' => 'test', 'testo' => 'x', 'dati_partenza' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $semplici = [];
        DB::listen(function ($q) use (&$semplici) {
            $sql = strtolower($q->sql);
            if (preg_match('/^select .* from `(registro_modifiche|note|note_esercizio|giustificativi|imputazioni|import_conflitti|esempi_classificazione|righe_figurative|destinazioni_avanzo|raccolte_occasionali|liberalita_non_monetarie|versioni_esercizio)`/', $sql)
                && ! str_contains($sql, 'for update') && ! str_contains($sql, 'count(')) {
                $semplici[] = $q->sql;
            }
        });

        $this->conferma()->assertSessionHasNoErrors();

        $this->assertSame([], $semplici, 'letture senza blocco');
    }
}
