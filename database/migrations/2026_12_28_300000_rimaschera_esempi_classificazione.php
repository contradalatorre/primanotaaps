<?php

use App\Mascheratore;
use App\Models\EsempioClassificazione;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Gli esempi già caricati si mascherano di nuovo con le regole di #93 (nomi prima di un ente, persone con virgola o barra, nomi lunghi). Idempotente: un testo già mascherato non cambia. */
    public function up(): void
    {
        $mascheratore = Mascheratore::degliUtenti();
        EsempioClassificazione::query()->chunkById(200, function ($esempi) use ($mascheratore) {
            foreach ($esempi as $e) {
                $e->forceFill(['descrizione' => $mascheratore->maschera($e->descrizione), 'causale' => $e->causale === null ? null : $mascheratore->maschera($e->causale)])->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        // Un testo mascherato non si ricostruisce.
    }
};
