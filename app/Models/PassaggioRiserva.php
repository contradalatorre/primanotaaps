<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una riserva (glossario): un punto che il nuovo tesoriere non accetta così com'è, legato a una voce della pagina; resta aperta finché non la scioglie, con data e nota. */
class PassaggioRiserva extends Model
{
    protected $table = 'passaggio_riserve';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['automatica' => 'boolean', 'sciolta_il' => 'datetime'];
    }

    public function passaggio(): BelongsTo
    {
        return $this->belongsTo(Passaggio::class);
    }

    public function creataDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creata_da');
    }

    public function sciolta(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sciolta_da');
    }

    public function scopeAperte(Builder $query): void
    {
        $query->whereNull('sciolta_il');
    }
}
