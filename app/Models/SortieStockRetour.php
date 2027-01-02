<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Retour d'une partie d'une ligne remise (STK-048) : entrée au site de la sortie, à la valeur
 * unitaire figée de la ligne. Jamais modifié ni supprimé.
 */
class SortieStockRetour extends Model
{
    use HasUlids;

    protected $table = 'sortie_stock_retours';

    protected $fillable = [
        'organization_id', 'sortie_stock_id', 'sortie_stock_ligne_id', 'quantite', 'date', 'motif',
        'valeur_unitaire', 'montant', 'mouvement_stock_id', 'created_by', 'operation_id', 'operation_empreinte',
    ];

    protected function casts(): array
    {
        return [
            'quantite' => 'integer',
            'date' => 'date',
            'valeur_unitaire' => 'decimal:4',
            'montant' => 'decimal:2',
        ];
    }

    public function sortie(): BelongsTo
    {
        return $this->belongsTo(SortieStock::class, 'sortie_stock_id');
    }

    public function ligne(): BelongsTo
    {
        return $this->belongsTo(SortieStockLigne::class, 'sortie_stock_ligne_id');
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
