<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La nota dell'esercizio (#67, #17): il parere dell'AI sui test, con i dati mascherati da cui è partito. Non si modifica e non si cancella (il modello lo rifiuta):
        // si archivia. Non è una `note` di movimento (messaggio breve e modificabile dall'autore per 24 ore, con menzioni e dubbi) e un esercizio non ha un oggetto a cui attaccarla
        // (la riga di `dati_esercizio` nasce alla prima scrittura).
        Schema::create('note_esercizio', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('esercizio')->index();
            $table->foreignId('user_id')->constrained('users'); // chi l'ha chiesta
            $table->text('testo');
            $table->json('dati_partenza'); // quello che è stato mandato all'AI, mascherato
            $table->string('modello');
            $table->dateTime('archiviata_il')->nullable();
            $table->foreignId('archiviata_da')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('note_esercizio');
    }
};
