<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // L'impronta stampata nel piede del PDF depositato al RUNTS (#96): l'anonimizzazione maschera l'istantanea del deposito e l'impronta ricalcolata cambierebbe,
        // mentre il file firmato e inviato porta quella di allora. Nulla per i depositi di prima: `Deposito::piede` la ricalcola, e `Anonimizzazione` la fissa prima di mascherare.
        Schema::table('versioni_esercizio', function (Blueprint $table) {
            $table->string('impronta_deposito', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('versioni_esercizio', function (Blueprint $table) {
            $table->dropColumn('impronta_deposito');
        });
    }
};
