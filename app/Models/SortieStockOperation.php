<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Clé d'opération (ADR 0069) d'une étape de la sortie qui ne crée pas de ligne propre : validation,
 * remise, annulation (STK-052). Enregistrée dans la transaction de l'étape ; un rejeu de la même clé
 * rend le résultat d'origine, y compris le refus d'une remise au-delà du plafond. Jamais modifiée.
 */
class SortieStockOperation extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $table = 'sortie_stock_operations';

    protected $fillable = [
        'organization_id', 'sortie_stock_id', 'action', 'operation_id', 'operation_empreinte', 'refus', 'created_by',
    ];

    public function sortie(): BelongsTo
    {
        return $this->belongsTo(SortieStock::class, 'sortie_stock_id');
    }
}
