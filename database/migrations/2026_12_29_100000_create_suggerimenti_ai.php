<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movimenti', function (Blueprint $table) {
            // La proposta dell'AI (#66): {motivazione, sezione, confidenza}. Sta in un movimento proposto come `regola_id` o `storico_movimento_id`: senza nessuno
            // dei tre una proposta è una scelta di una persona. Su un movimento da classificare porta invece {errore}: l'ultimo tentativo non è riuscito e si può riprovare.
            $table->json('proposta_ai')->nullable();
        });

        // Il consumo dell'AI, un mese per riga: si tengono i token e non i centesimi, perché i centesimi si arrotondano una volta sola sul totale del mese
        // (un arrotondamento per chiamata farebbe pagare almeno un centesimo a ognuna). `riservato` è la stima delle chiamate in corso, in centesimi: il tetto vale
        // anche per due richieste che partono insieme.
        Schema::create('consumi_ai', function (Blueprint $table) {
            $table->id();
            $table->string('mese', 7)->unique(); // 2026-06
            $table->unsignedBigInteger('token_input')->default(0);
            $table->unsignedBigInteger('token_output')->default(0);
            $table->unsignedBigInteger('token_cache_scritti')->default(0);
            $table->unsignedBigInteger('token_cache_letti')->default(0);
            $table->unsignedInteger('riservato')->default(0);
            $table->timestamps();
        });

        // Con la validità per esercizio delle altre impostazioni: l'automatismo è spento di serie, il tetto è di 5 €.
        Schema::table('impostazioni_associazione', function (Blueprint $table) {
            $table->boolean('ai_automatico')->default(false);
            $table->unsignedInteger('ai_tetto_mensile')->default(500); // centesimi
        });
    }

    public function down(): void
    {
        Schema::table('impostazioni_associazione', function (Blueprint $table) {
            $table->dropColumn(['ai_automatico', 'ai_tetto_mensile']);
        });
        Schema::dropIfExists('consumi_ai');
        Schema::table('movimenti', function (Blueprint $table) {
            $table->dropColumn('proposta_ai');
        });
    }
};
