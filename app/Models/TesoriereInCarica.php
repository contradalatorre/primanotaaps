<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Il tesoriere in carica (glossario): la riga più recente è quella di adesso, le altre sono la storia. */
class TesoriereInCarica extends Model
{
    protected $table = 'tesorieri_in_carica';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['dal' => 'datetime'];
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function attuale(): ?self
    {
        return static::with('utente')->orderByDesc('id')->first();
    }

    /** Chi era in carica in un momento (data e ora): un prospetto approvato porta chi l'ha predisposto, non chi è in carica oggi. Vuoto se allora nessuno era stato indicato. */
    public static function il(CarbonInterface $quando): ?self
    {
        return static::with('utente')->where('dal', '<=', $quando->toDateTimeString())->orderByDesc('id')->first();
    }
}
