<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ligne d'un transfert de stock : une variante et ses quantités demandée, validée (réservée),
 * expédiée (sortie du site source) et reçue (entrée au site destinataire). Source de la réservation
 * et des deux mouvements de stock.
 */
class TransfertStockLigne extends Model
{
    use HasUlids;

    protected $table = 'transfert_stock_lignes';

    protected $fillable = [
        'organization_id', 'transfert_stock_id', 'produit_variante_id', 'libelle_snapshot',
        'qte_demandee', 'qte_validee', 'qte_expediee', 'qte_recue', 'motif_ecart', 'valeur_unitaire',
        'mouvement_sortie_id', 'mouvement_entree_id',
    ];

    protected function casts(): array
    {
        return [
            'qte_demandee' => 'integer',
            'qte_validee' => 'integer',
            'qte_expediee' => 'integer',
            'qte_recue' => 'integer',
            'valeur_unitaire' => 'decimal:4',
        ];
    }

    public function transfert(): BelongsTo
    {
        return $this->belongsTo(TransfertStock::class, 'transfert_stock_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProduitVariante::class, 'produit_variante_id')->withTrashed();
    }
}
