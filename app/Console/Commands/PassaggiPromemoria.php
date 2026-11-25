<?php

namespace App\Console\Commands;

use App\Consegne\Avvisi;
use Illuminate\Console\Command;

/** Il promemoria mensile sul passaggio di consegne (#70): parte da `CompitiPeriodici` il primo del mese, solo se restano riserve aperte o elementi in sospeso. */
class PassaggiPromemoria extends Command
{
    protected $signature = 'passaggi:promemoria';

    protected $description = 'Ricorda al tesoriere in carica e agli Amministratori le riserve aperte e gli elementi esterni in sospeso';

    public function handle(): int
    {
        $this->info('Email mandate: '.Avvisi::promemoria());

        return self::SUCCESS;
    }
}
