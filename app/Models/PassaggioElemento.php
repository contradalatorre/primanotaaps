<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un elemento esterno di un passaggio (glossario): ciò che sta fuori dall'app. Si registra lo stato, chi l'ha segnato e una nota: mai credenziali, codici o PIN. */
class PassaggioElemento extends Model
{
    protected $table = 'passaggio_elementi';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['segnato_il' => 'datetime'];
    }

    public function passaggio(): BelongsTo
    {
        return $this->belongsTo(Passaggio::class);
    }

    public function segnatoDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'segnato_da');
    }

    public function etichettaStato(): string
    {
        return Passaggio::STATI_ELEMENTO[$this->stato];
    }
}
