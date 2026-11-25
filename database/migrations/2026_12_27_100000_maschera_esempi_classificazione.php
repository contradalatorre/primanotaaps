<?php

use App\Mascheratore;
use App\Models\EsempioClassificazione;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Gli esempi già caricati prima del mascheratore (#65): i nomi di persona nella descrizione e nella causale si tolgono anche da quelli. */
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
