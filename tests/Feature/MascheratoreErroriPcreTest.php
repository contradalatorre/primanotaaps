<?php

namespace Tests\Feature;

use App\Mascheratore;
use App\Models\Errore;
use App\Models\EsempioClassificazione;
use App\Models\Tipologia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Se PCRE fallisce il testo non esce in chiaro e l'errore si vede nel registro degli errori (#94): meglio un testo omesso che un nome in chiaro.
 * Un utente con un nome di molte parole non blocca niente. Nomi inventati.
 */
class MascheratoreErroriPcreTest extends TestCase
{
    use RefreshDatabase;

    /** Circa 1.600 persone unite da «E» dopo una formula: lo stack JIT di PCRE non basta. */
    private static function testo_troppo_lungo(): string
    {
        return 'ORD: ROSSI MARIO'.str_repeat(' E ROSSI MARIO', 1600).' saldo';
    }

    public function test_un_errore_di_pcre_non_lascia_il_testo_in_chiaro_e_finisce_nel_registro_degli_errori(): void
    {
        $uscita = (new Mascheratore(['Giulia Bianchi']))->maschera(self::testo_troppo_lungo().' Giulia Bianchi');

        $this->assertStringNotContainsString('ROSSI', $uscita);
        $this->assertStringNotContainsString('Bianchi', $uscita);
        $this->assertSame(Mascheratore::TESTO_OMESSO, $uscita);
        $errore = Errore::sole();
        $this->assertSame('mascheratore', $errore->origine);
        $this->assertStringNotContainsString('ROSSI', json_encode($errore));
    }

    public function test_il_testo_omesso_resta_tale_se_si_maschera_di_nuovo(): void
    {
        $m = new Mascheratore;

        $this->assertSame(Mascheratore::TESTO_OMESSO, $m->maschera(Mascheratore::TESTO_OMESSO));
    }

    public function test_un_utente_con_un_nome_di_sei_parole_non_blocca_il_mascheratore_degli_utenti(): void
    {
        $this->utenteCon('Consigliere', [], ['name' => 'Maria Giovanna Antonietta Rossi Bianchi Verdi']);

        $m = Mascheratore::degliUtenti();

        $this->assertSame('Pagato da [nome]', $m->maschera('Pagato da Verdi Bianchi Rossi Antonietta Giovanna Maria'));
        $this->assertSame('Pagato a Tina', $m->maschera('Pagato a Tina'));
        $this->assertSame(0, Errore::count());
    }

    public function test_la_migrazione_degli_esempi_non_si_blocca_con_un_nome_lungo_e_non_rovina_gli_esempi_di_aziende(): void
    {
        $this->utenteCon('Consigliere', [], ['name' => 'Maria Giovanna Antonietta Rossi Bianchi']);
        $testi = [
            'Rimborso a Bianchi Rossi Antonietta Giovanna Maria' => 'Rimborso a [nome]',
            'A FAVORE DI VIRTUS SIENA ASD' => 'A FAVORE DI VIRTUS SIENA ASD',
            'ORD: AMICI DEL PALIO APS' => 'ORD: AMICI DEL PALIO APS',
            'Fattura da Enel Energia' => 'Fattura da Enel Energia',
            'ORD: ACME SRL;TIPO DI PAGAMENTO: SEPA' => 'ORD: ACME SRL;TIPO DI PAGAMENTO: SEPA',
            'BONIFICO DA AMICI DEI SOCI ODV' => 'BONIFICO DA AMICI DEI SOCI ODV',
            'PAGAMENTO ORD.MATERIALE EDILE ACME SRL' => 'PAGAMENTO ORD.MATERIALE EDILE ACME SRL',
            'BONIFICO DA SOCI E TERZI' => 'BONIFICO DA SOCI E TERZI',
        ];
        foreach (array_keys($testi) as $i => $testo) {
            EsempioClassificazione::create([
                'verso' => 'uscita', 'causale' => $testo, 'descrizione' => $testo, 'data' => '2025-03-0'.($i + 1),
                'tipologia_id' => Tipologia::where('nome', 'Assicurazioni')->value('id'), 'area' => 'E',
            ]);
        }

        foreach ([1, 2] as $_) {
            (require database_path('migrations/2026_12_28_300000_rimaschera_esempi_classificazione.php'))->up();

            $this->assertSame(array_values($testi), EsempioClassificazione::orderBy('data')->pluck('descrizione')->all());
        }
    }
}
