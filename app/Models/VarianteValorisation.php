<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valorisation au CUMP d'une variante ouverte, à l'échelle de l'organisation (ADR 0079, STK-020).
 * Modifiée seulement par ValorisationStockService, sous verrou, dans la transaction du mouvement.
 */
class VarianteValorisation extends Model
{
    use HasUlids;

    protected $table = 'variante_valorisations';

    protected $fillable = [
        'organization_id',
        'produit_variante_id',
        'quantite',
        'valeur',
        'cump',
        'ouverte_le',
    ];

    protected function casts(): array
    {
        return [
            'quantite' => 'integer',
            'valeur' => 'decimal:2',
            'cump' => 'decimal:4',
            'ouverte_le' => 'datetime',
        ];
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProduitVariante::class, 'produit_variante_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
