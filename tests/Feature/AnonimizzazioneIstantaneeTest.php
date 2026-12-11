<?php

namespace Tests\Feature;

use App\Esercizio\Deposito;
use App\Models\Attivita;
use App\Models\Conto;
use App\Models\DatiEsercizio;
use App\Models\DestinazioneAvanzo;
use App\Models\ImpostazioniAssociazione;
use App\Models\Imputazione;
use App\Models\Iniziativa;
use App\Models\Movimento;
use App\Models\RaccoltaOccasionale;
use App\Models\Tipologia;
use App\Models\User;
use App\Models\VersioneEsercizio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use Tests\TestoDelPdf;

/**
 * L'anonimizzazione (#96) arriva dove pagine e PDF di un esercizio approvato o depositato leggono davvero: l'istantanea di ogni versione e quella del deposito.
 * L'impronta stampata sul PDF depositato resta quella del file inviato. Nomi inventati: il «Mario Esempio» dei testi non è un utente quando si scrivono, lo diventa dopo il deposito.
 */
class AnonimizzazioneIstantaneeTest extends TestCase
{
    use RefreshDatabase;

    private const NOME = 'Mario Esempio';

    private User $admin;

    private User $tesoriere;

    private Iniziativa $iniziativa;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo('2017-04-20 10:00');
        ImpostazioniAssociazione::updateOrCreate(['dal_esercizio' => 2016], ['denominazione' => 'Contrada La Torre', 'codice_fiscale' => '00000000000', 'numero_runts' => '12345']);
        $this->admin = $this->utenteCon('Amministratore', [], ['name' => 'Anna Verdi']);
        $this->tesoriere = $this->utenteCon('Tesoriere', [], ['name' => 'Tina Neri']);
    }

    private function come(User $utente): static
    {
        $this->flushSession();

        return $this->actingAs($utente)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    /** Un esercizio 2016 con una raccolta occasionale, una liberalità e una destinazione dell'avanzo che nominano `NOME`, scritti senza passare dal mascheratore (non era un utente). */
    private function esercizio2016(): void
    {
        // Le tabelle delle voci del Modello D e delle righe delle raccolte sono quelle dei dati iniziali, copiate al 2016 (come farebbe l'apertura dell'esercizio).
        foreach (['voci_modello_d', 'righe_raccolta'] as $tabella) {
            foreach (DB::table($tabella)->where('esercizio', 2026)->get() as $riga) {
                DB::table($tabella)->insert(['esercizio' => 2016] + Arr::except((array) $riga, ['id', 'esercizio']));
            }
        }
        $cassa = Conto::factory()->create(['nome' => 'Cassa contanti', 'aperto_il' => '2016-01-01', 'saldo_iniziale' => 0]);
        $imputa = function (string $verso, int $importo, string $data, array $imputazione) use ($cassa) {
            $m = Movimento::factory()->create(['conto_id' => $cassa->id, 'verso' => $verso, 'importo' => $importo, 'data' => $data, 'inserito_da' => $this->tesoriere->id, 'stato' => 'confermato']);
            Imputazione::create(['movimento_id' => $m->id, 'importo' => $importo] + $imputazione);
        };
        $festa = ['area' => 'A', 'iniziativa_id' => Iniziativa::where('nome', 'Festa della Torre')->value('id'), 'attivita_id' => Attivita::where('nome', 'Lettera i (art. 5 CTS)')->value('id')];
        $imputa('entrata', 80000, '2016-06-01', $festa + ['tipologia_id' => Tipologia::where('nome', 'Somministrazione')->value('id')]);
        $imputa('uscita', 35000, '2016-06-02', $festa + ['tipologia_id' => Tipologia::where('nome', 'Acquisti per la somministrazione')->value('id')]);

        $this->iniziativa = Iniziativa::create(['nome' => 'Notte delle lanterne']);
        $raccolta = ['area' => 'C', 'attivita_id' => Attivita::where('raccolta', 'occasionale')->value('id'), 'iniziativa_id' => $this->iniziativa->id];
        $imputa('entrata', 50000, '2016-05-10', $raccolta + ['tipologia_id' => Tipologia::where('nome', 'Erogazioni liberali')->value('id')]);
        $imputa('uscita', 12000, '2016-05-10', $raccolta + ['tipologia_id' => Tipologia::where('nome', 'Materiale di comunicazione')->value('id')]);
        $r = RaccoltaOccasionale::create([
            'iniziativa_id' => $this->iniziativa->id, 'esercizio' => 2016, 'dal' => '2016-05-10', 'al' => '2016-05-10', 'occasione' => 'Festa di '.self::NOME, 'beni_servizi' => 'Torte di '.self::NOME,
            'descrizione' => 'Banchetto con '.self::NOME, 'luogo' => 'Casa di '.self::NOME, 'modalita' => 'Offerte a '.self::NOME, 'finalita' => 'Per '.self::NOME, 'dettaglio_costi' => 'Rimborso a '.self::NOME,
            'motivazione' => 'Ha deciso '.self::NOME,
        ]);
        $r->liberalita()->create(['descrizione' => 'Cesti di '.self::NOME, 'quantita' => 4, 'valore' => 8000, 'criterio' => 'Prezzo di listino', 'documento' => 'dichiarazione di '.self::NOME]);
        DestinazioneAvanzo::create(['esercizio' => 2016, 'descrizione' => 'Fondo per '.self::NOME, 'importo' => 1000, 'nota' => 'Deciso da '.self::NOME]);
    }

    private function improntaStampata(): string
    {
        $testo = TestoDelPdf::estrai($this->come($this->tesoriere)->get('/esercizi/2016/deposito.pdf')->assertOk()->getContent());
        $this->assertSame(1, preg_match('/impronta ([0-9A-F]{8})/', $testo, $m), $testo);

        return $m[1];
    }

    private function approva(): void
    {
        $this->come($this->tesoriere)->post('/esercizi/2016/approvazione', ['data' => '2017-04-20'])->assertSessionHasNoErrors();
    }

    private function testi(): array
    {
        return [
            'raccolte' => $this->come($this->tesoriere)->get('/esercizi/2016/raccolte/'.$this->iniziativa->id)->assertOk()->getContent(),
            'raccolta pdf' => TestoDelPdf::estrai($this->come($this->tesoriere)->get('/esercizi/2016/raccolte/'.$this->iniziativa->id.'/pdf')->assertOk()->getContent()),
            'deposito pdf' => TestoDelPdf::estrai($this->come($this->tesoriere)->get('/esercizi/2016/deposito.pdf')->assertOk()->getContent()),
        ];
    }

    public function test_dopo_l_anonimizzazione_pagine_e_pdf_non_mostrano_il_nome_e_l_impronta_depositata_resta_quella_del_file_inviato(): void
    {
        $this->esercizio2016();
        $this->approva();
        $this->come($this->admin)->post('/esercizi/2016/riapertura', ['motivazione' => 'Errore nel Modello D'])->assertSessionHasNoErrors(); // la versione 1 resta nello storico
        $this->approva();
        $impronta = $this->improntaStampata();
        $this->come($this->tesoriere)->post('/esercizi/2016/deposito', ['data' => '2017-04-20', 'impronta' => $impronta])->assertSessionHasNoErrors();
        $this->assertSame($impronta, Deposito::impronta(2016));
        foreach ($this->testi() as $nome => $testo) {
            $this->assertStringContainsString(self::NOME, $testo, "$nome: prima dell'anonimizzazione il nome c'è");
        }

        $this->travelTo('2027-02-10 10:00');
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]); // il dizionario del mascheratore sono gli utenti
        $this->come($this->admin)->post(route('anonimizzazione.conferma', 2016))->assertSessionHasNoErrors();

        foreach ($this->testi() as $nome => $testo) {
            $this->assertStringNotContainsString('Esempio', $testo, $nome);
        }
        $this->come($this->tesoriere)->get('/esercizi/2016/raccolte')->assertOk()->assertDontSeeText('Esempio');
        foreach (['istantanea', 'istantanea_deposito'] as $colonna) {
            $this->assertStringNotContainsString('Esempio', DB::table('versioni_esercizio')->pluck($colonna)->join(' '), $colonna);
        }
        $piede = $this->testi()['deposito pdf'];
        $this->assertStringContainsString("impronta $impronta", $piede);
        $this->assertStringContainsString('anonimizzato il 10/02/2027', $piede);
        $this->assertSame($impronta, VersioneEsercizio::vigente(2016)->impronta_deposito);
        $this->assertSame(2, VersioneEsercizio::where('esercizio', 2016)->count());
        $this->assertSame(['Festa di [nome]', 'Cesti di [nome]', 'Fondo per [nome]'], [
            Deposito::salvata(2016)['prospetti']['raccolte']['raccolte'][0]['relazione']['campi']['occasione'],
            Deposito::salvata(2016)['prospetti']['raccolte']['raccolte'][0]['liberalita'][0]['descrizione'],
            Deposito::salvata(2016)['prospetti']['rendiconto']['destinazione']['righe'][0]['descrizione'],
        ]);
        $this->assertSame('depositato', DatiEsercizio::per(2016)->stato);
    }

    public function test_un_deposito_di_prima_della_colonna_fissa_l_impronta_prima_di_mascherare(): void
    {
        $this->esercizio2016();
        $this->approva();
        $impronta = $this->improntaStampata();
        $this->come($this->tesoriere)->post('/esercizi/2016/deposito', ['data' => '2017-04-20', 'impronta' => $impronta])->assertSessionHasNoErrors();
        VersioneEsercizio::vigente(2016)->forceFill(['impronta_deposito' => null])->save(); // un deposito di prima di #96

        $this->travelTo('2027-02-10 10:00');
        $this->utenteCon('Consigliere', [], ['name' => self::NOME]);
        $this->come($this->admin)->post(route('anonimizzazione.conferma', 2016))->assertSessionHasNoErrors();

        $this->assertSame($impronta, VersioneEsercizio::vigente(2016)->impronta_deposito);
        $this->assertStringContainsString("impronta $impronta", $this->testi()['deposito pdf']);
    }

    public function test_senza_anonimizzazione_il_piede_non_cambia_con_o_senza_la_colonna(): void
    {
        $this->esercizio2016();
        $this->approva();
        $impronta = $this->improntaStampata();
        $this->come($this->tesoriere)->post('/esercizi/2016/deposito', ['data' => '2017-04-20', 'impronta' => $impronta])->assertSessionHasNoErrors();
        $conColonna = Deposito::piede(Deposito::istantanea(2016));
        VersioneEsercizio::vigente(2016)->forceFill(['impronta_deposito' => null])->save();

        $this->assertSame($conColonna, Deposito::piede(Deposito::istantanea(2016)));
        $this->assertStringEndsWith("impronta $impronta", $conColonna);
    }
}
