<?php

namespace App\Console\Commands;

use App\Models\RegistroAccesso;
use Illuminate\Console\Command;

/**
 * Cancella le righe del registro degli accessi più vecchie di 12 mesi (#27, #65).
 * La riga `amministratore_iniziale` resta: è la memoria della concessione una tantum del ruolo iniziale (`AccessoController`), e senza di lei dopo un anno
 * l'elenco `AMMINISTRATORI_INIZIALI` tornerebbe a scattare. È una riga con IP e user agent di una persona, ma una sola per installazione.
 */
class AccessiPota extends Command
{
    protected $signature = 'accessi:pota';

    protected $description = 'Cancella le righe del registro degli accessi oltre i 12 mesi (tranne l’amministratore iniziale)';

    public function handle(): int
    {
        $cancellate = RegistroAccesso::where('created_at', '<', now()->subMonths(12))->where('evento', '!=', 'amministratore_iniziale')->delete();
        $this->info("Righe del registro degli accessi cancellate: $cancellate");

        return self::SUCCESS;
    }
}
