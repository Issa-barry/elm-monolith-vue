<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Ligne d'un bon de sortie : une variante et sa quantité. Source de la réservation (validation) et
 * du mouvement de sortie (remise). Catégorie, destination résolue et valeur sont figées à la remise.
 */
class SortieStockLigne extends Model
{
    use HasUlids;

    protected $table = 'sortie_stock_lignes';

    protected $fillable = [
        'organization_id', 'sortie_stock_id', 'produit_variante_id', 'quantite', 'qte_retournee',
        'numero_serie', 'repere', 'libelle_snapshot', 'reference_snapshot', 'categorie_id', 'categorie_nom',
        'destination_resolue', 'valeur_unitaire', 'montant', 'mouvement_stock_id',
    ];

    protected function casts(): array
    {
        return [
            'quantite' => 'integer',
            'qte_retournee' => 'integer',
            'valeur_unitaire' => 'decimal:4',
            'montant' => 'decimal:2',
        ];
    }

    public function quantiteRetournable(): int
    {
        return max(0, $this->quantite - $this->qte_retournee);
    }

    public function sortie(): BelongsTo
    {
        return $this->belongsTo(SortieStock::class, 'sortie_stock_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProduitVariante::class, 'produit_variante_id')->withTrashed();
    }

    public function retours(): HasMany
    {
        return $this->hasMany(SortieStockRetour::class);
    }
}
