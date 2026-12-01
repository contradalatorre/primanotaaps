<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // L'anonimizzazione di un esercizio (#69, #27): la conferma dell'Amministratore, sulla riga dei dati dell'esercizio, che è già la serratura di ogni scrittura.
        Schema::table('dati_esercizio', function (Blueprint $table) {
            $table->dateTime('anonimizzato_il')->nullable();
            $table->foreignId('anonimizzato_da')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dati_esercizio', function (Blueprint $table) {
            $table->dropConstrainedForeignId('anonimizzato_da');
            $table->dropColumn('anonimizzato_il');
        });
    }
};
