<?php

namespace App\Console\Commands;

use App\DatiPersonali\Anonimizzazione;
use Illuminate\Console\Command;

/** L'avviso di anonimizzazione (#69): parte da `CompitiPeriodici` il primo del mese; il comando decide se è il mese giusto. */
class AnonimizzazioneAvvisa extends Command
{
    protected $signature = 'anonimizzazione:avvisa';

    protected $description = 'Avvisa Amministratori e tesoriere in carica degli esercizi finiti da 10 anni ancora da anonimizzare (a gennaio, poi ogni mese da aprile)';

    public function handle(): int
    {
        $this->info('Email mandate: '.Anonimizzazione::avvisa());

        return self::SUCCESS;
    }
}
