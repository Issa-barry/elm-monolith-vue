<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Trace, jamais modifiée, de l'ouverture de la valorisation d'une variante (ADR 0079) : quantités
 * constatées par site et en transit, CUMP retenu, motif et justificatif.
 */
class ValorisationOuverture extends Model
{
    use HasUlids;

    public const ORIGINE_DECLAREE = 'declaree';

    public const ORIGINE_RECEPTION_ACHAT = 'reception_achat';

    protected $table = 'valorisation_ouvertures';

    protected $fillable = [
        'organization_id',
        'produit_variante_id',
        'origine',
        'quantite_sites',
        'quantite_transit',
        'quantite',
        'cump',
        'valeur',
        'motif',
        'justificatif',
        'detail_sites',
        'source_type',
        'source_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantite_sites' => 'integer',
            'quantite_transit' => 'integer',
            'quantite' => 'integer',
            'cump' => 'decimal:4',
            'valeur' => 'decimal:2',
            'detail_sites' => 'array',
        ];
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProduitVariante::class, 'produit_variante_id');
    }

    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function libelleOrigine(): string
    {
        return $this->origine === self::ORIGINE_RECEPTION_ACHAT ? 'Première réception d\'achat' : 'Ouverture déclarée';
    }
}
