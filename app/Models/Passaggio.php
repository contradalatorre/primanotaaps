<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un passaggio di consegne (glossario): avviato → consegnato → preso in carico, o annullato. La pagina fissata alla presa in carico è `istantanea`. */
class Passaggio extends Model
{
    protected $table = 'passaggi_consegne';

    protected $guarded = [];

    public const STATI = ['avviato' => 'avviato', 'consegnato' => 'consegnato', 'preso_in_carico' => 'preso in carico', 'annullato' => 'annullato'];

    /** Le voci da cui parte l'elenco degli elementi esterni (#28); un nuovo passaggio riparte da quelle dell'ultimo (`Passaggi::avvia`). */
    public const ELEMENTI_PREDEFINITI = ['Deleghe e firma sul conto', 'Nowbanking', 'PayPal', 'Satispay', 'Nexi', 'Account Anthropic', 'Aruba', 'Workspace', 'Cassa contanti fisica', 'Giustificativi cartacei', 'Cartella del Drive'];

    public const STATI_ELEMENTO = ['passato' => 'passato', 'non_serve' => 'non serve', 'in_sospeso' => 'in sospeso'];

    protected function casts(): array
    {
        return [
            'senza_uscente' => 'boolean', 'avviato_il' => 'datetime', 'consegnato_il' => 'datetime', 'preso_in_carico_il' => 'datetime', 'annullato_il' => 'datetime',
            'uscente_scade_il' => 'date', 'istantanea' => 'array',
        ];
    }

    public function uscente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uscente_id');
    }

    public function nuovo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nuovo_id');
    }

    public function avviatoDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'avviato_da');
    }

    public function consegnatoDa(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consegnato_da');
    }

    public function elementi(): HasMany
    {
        return $this->hasMany(PassaggioElemento::class)->orderBy('ordine')->orderBy('id');
    }

    public function riserve(): HasMany
    {
        return $this->hasMany(PassaggioRiserva::class)->orderBy('id');
    }

    /**
     * La conta congiunta di una cassa per questo passaggio: una conta di cassa con i due nomi, quelli dell'uscente e del nuovo (in un ordine o nell'altro), scritta dopo
     * l'avvio e con la data della consegna (#28: «alla data della consegna», senza tolleranza): finché non è firmata è oggi, dopo è il giorno della firma. È la conta di sempre
     * (`ConteDiCassa::registra`, con `contata_con`): non c'è un secondo modo di contare.
     */
    public function contaCongiunta(Conto $conto): ?ContaDiCassa
    {
        $parti = [$this->uscente_id, $this->nuovo_id];

        return $conto->conte()->whereIn('contata_da', $parti)->whereIn('contata_con', $parti)->where('created_at', '>=', $this->avviato_il)->whereDate('data', ($this->consegnato_il ?? now())->toDateString())
            ->with('contataDa', 'contataCon')->latest('id')->first()?->setRelation('conto', $conto);
    }

    /** In corso: avviato o consegnato, cioè la tesoreria non è ancora passata. */
    public function inCorso(): bool
    {
        return in_array($this->stato, ['avviato', 'consegnato'], true);
    }

    public function etichettaStato(): string
    {
        return self::STATI[$this->stato];
    }
}
