<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * La nota dell'esercizio (glossario, #67): il parere dell'AI sui test, con data, autore (chi l'ha chiesto) e dati di partenza. Una volta scritta non si cambia
 * né si cancella: l'unica scrittura ammessa è l'archiviazione. Il registro delle modifiche tiene chi l'ha scritta e chi l'ha archiviata.
 */
class NotaEsercizio extends Model
{
    protected $table = 'note_esercizio';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['esercizio' => 'integer', 'dati_partenza' => 'array', 'archiviata_il' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $nota) {
            if (array_diff(array_keys($nota->getDirty()), ['archiviata_il', 'archiviata_da', 'updated_at']) !== []) {
                throw new LogicException('Una nota dell’esercizio non si modifica: si archivia.');
            }
        });
        static::deleting(fn () => throw new LogicException('Una nota dell’esercizio non si cancella: si archivia.'));
    }

    public function autore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function archiviataDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archiviata_da');
    }

    public function archiviata(): bool
    {
        return $this->archiviata_il !== null;
    }

    /** Le note di un esercizio, dalla più recente. */
    public function scopeDellEsercizio(Builder $query, int $anno): void
    {
        $query->where('esercizio', $anno)->orderByDesc('id');
    }

    /** Quello che il registro conserva: il testo e i dati di partenza stanno nella nota, che non cambia. */
    public function istantanea(): array
    {
        return ['esercizio' => $this->esercizio, 'archiviata' => $this->archiviata() ? 'sì' : 'no'];
    }
}
