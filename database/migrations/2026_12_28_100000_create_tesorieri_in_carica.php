<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Il tesoriere in carica (#70, glossario): uno solo alla volta, distinto dai permessi del ruolo Tesoriere. Una riga per ogni cambio:
        // quello di adesso è l'ultima, le altre sono la storia. Cambia solo con un passaggio di consegne; al primo avvio lo indica l'Amministratore.
        Schema::create('tesorieri_in_carica', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->dateTime('dal'); // con l'ora: una presa in carico nello stesso giorno di un'approvazione, ma dopo, non cambia chi l'ha predisposta
            $table->unsignedBigInteger('passaggio_id')->nullable(); // il passaggio che l'ha fatto in carica; vuoto per quello indicato al primo avvio
            $table->foreignId('indicato_da')->nullable()->constrained('users'); // solo al primo avvio
            // Il primo avvio avviene una volta sola: 1 per la riga indicata dall'Amministratore, vuoto per le altre. L'unicità lo fa rispettare anche a due richieste
            // insieme, senza bloccare righe che non ci sono (su MySQL due blocchi su un intervallo vuoto si aspettano a vicenda).
            $table->unsignedTinyInteger('iniziale')->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tesorieri_in_carica');
    }
};
