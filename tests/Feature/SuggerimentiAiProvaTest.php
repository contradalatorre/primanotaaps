<?php

namespace Tests\Feature;

use App\Models\Conto;
use App\Models\ImportEstratto;
use App\Models\ImpostazioniAssociazione;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\ConSpazioDiProva;
use Tests\TestCase;

/** L'automatismo dei suggerimenti AI (#66) non esce dallo spazio di prova (ADR 0003): niente chiamate esterne, niente consumi sul database vero. */
class SuggerimentiAiProvaTest extends TestCase
{
    use ConSpazioDiProva, RefreshDatabase;

    public function test_nello_spazio_di_prova_la_conferma_dell_import_non_chiama_l_ai_nemmeno_a_risposta_data(): void
    {
        config(['services.anthropic.key' => 'chiave-inventata']);
        $this->httpDaCapo(['api.anthropic.com/*' => Http::response(['content' => [], 'usage' => []])]);
        ImpostazioniAssociazione::query()->update(['ai_automatico' => true]);
        $id = 'import-e-revisione';
        $utente = $this->utenteCon('Tesoriere'); // chi può chiedere i suggerimenti sul database vero: senza il permesso la callback si fermerebbe da sola
        $this->actingAs($utente)->post(route('impara.avvia', $id));
        $nelloSpazio = fn (callable $f) => $this->prova()->per($utente, null, $f);

        $this->post(route('prova.estratto', $nelloSpazio(fn () => Conto::where('tipo', 'banca')->value('id'))));
        $this->post(route('import.conferma', $nelloSpazio(fn () => ImportEstratto::latest('id')->value('id'))))->assertRedirect();

        $this->assertSame('confermato', $nelloSpazio(fn () => ImportEstratto::latest('id')->value('stato')));
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('consumi_ai')->count());
    }
}
