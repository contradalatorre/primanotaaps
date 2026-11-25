<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Il passaggio di consegne (#70, #28): dal tesoriere in carica al successivo, avviato da un Amministratore, firmato dall'uscente (consegnato) e dal nuovo (preso in carico).
        Schema::create('passaggi_consegne', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uscente_id')->constrained('users');
            $table->foreignId('nuovo_id')->constrained('users');
            $table->foreignId('avviato_da')->constrained('users');
            $table->string('stato')->default('avviato'); // avviato → consegnato → preso_in_carico; oppure annullato
            // Uno alla volta: 1 finché il passaggio è avviato o consegnato, vuoto dopo. L'unicità lo fa rispettare anche a due avvii insieme.
            $table->unsignedTinyInteger('in_corso')->nullable()->unique();
            $table->text('lettera')->nullable(); // la lettera di consegna dell'uscente (glossario)
            $table->dateTime('avviato_il');
            $table->boolean('senza_uscente')->default(false); // consegna firmata da un Amministratore al posto dell'uscente
            $table->dateTime('consegnato_il')->nullable();
            $table->foreignId('consegnato_da')->nullable()->constrained('users');
            $table->dateTime('preso_in_carico_il')->nullable();
            $table->dateTime('annullato_il')->nullable();
            $table->foreignId('annullato_da')->nullable()->constrained('users');
            $table->text('motivo_annullamento')->nullable();
            // Cosa ne è dell'uscente alla presa in carico, scelto da un Amministratore prima: `tesoriere` (con scadenza), `consigliere` o `nessuno`.
            $table->string('esito_uscente')->nullable();
            $table->date('uscente_scade_il')->nullable();
            $table->json('istantanea')->nullable(); // la pagina fissata alla presa in carico
            $table->string('drive_id')->nullable(); // il PDF dell'istantanea sul drive condiviso; vuoto se il caricamento non è riuscito
            $table->timestamps();
        });

        // Gli elementi esterni (glossario): ciò che sta fuori dall'app e va passato. Lo stato e una nota, mai credenziali.
        Schema::create('passaggio_elementi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('passaggio_id')->constrained('passaggi_consegne')->cascadeOnDelete();
            $table->string('nome');
            $table->unsignedSmallInteger('ordine');
            $table->string('stato')->default('in_sospeso'); // passato, non_serve, in_sospeso
            $table->text('nota')->nullable();
            $table->foreignId('segnato_da')->nullable()->constrained('users');
            $table->dateTime('segnato_il')->nullable();
            $table->timestamps();
        });

        // Le riserve (glossario): un punto che il nuovo non accetta così com'è, legato a una voce della pagina; aperta finché non si scioglie.
        Schema::create('passaggio_riserve', function (Blueprint $table) {
            $table->id();
            $table->foreignId('passaggio_id')->constrained('passaggi_consegne')->cascadeOnDelete();
            $table->string('voce'); // `conta:<id del conto>`, `elemento:<id>`, `lettera` o una delle voci fisse della pagina
            $table->text('testo');
            $table->boolean('automatica')->default(false); // nata dalla consegna senza l'uscente
            $table->foreignId('creata_da')->constrained('users');
            $table->dateTime('sciolta_il')->nullable();
            $table->foreignId('sciolta_da')->nullable()->constrained('users');
            $table->text('nota_scioglimento')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passaggio_riserve');
        Schema::dropIfExists('passaggio_elementi');
        Schema::dropIfExists('passaggi_consegne');
    }
};
