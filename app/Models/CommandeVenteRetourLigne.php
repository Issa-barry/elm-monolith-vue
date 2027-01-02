<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Détail par ligne de commande d'un CommandeVenteRetour. Sert aussi de source
 * (`source_type`/`source_id`) au mouvement de stock d'entrée qui réintègre la part saine à la
 * réception (cf. MouvementStockService::reintegrerRetour(), ADR 0082). Les quantités de la
 * réception restent nulles tant que le retour attend.
 */
class CommandeVenteRetourLigne extends Model
{
    use HasUlids;

    protected $table = 'commande_vente_retour_lignes';

    protected $fillable = [
        'commande_vente_retour_id',
        'commande_vente_ligne_id',
        'variante_id',
        'quantite_retournee',
        'quantite_recue_saine',
        'quantite_cassee',
        'quantite_perdue',
        'quantite_restee_client',
        'quantite_refus_annule',
        'quantite_autre',
        'justification_autre',
        'quantite_mise_de_cote',
        'prix_unitaire',
        'montant_retourne',
        'libelle_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'quantite_retournee' => 'integer',
            'quantite_recue_saine' => 'integer',
            'quantite_cassee' => 'integer',
            'quantite_perdue' => 'integer',
            'quantite_restee_client' => 'integer',
            'quantite_refus_annule' => 'integer',
            'quantite_autre' => 'integer',
            'quantite_mise_de_cote' => 'integer',
            'prix_unitaire' => 'decimal:2',
            'montant_retourne' => 'decimal:2',
        ];
    }

    public function retour(): BelongsTo
    {
        return $this->belongsTo(CommandeVenteRetour::class, 'commande_vente_retour_id');
    }

    public function ligne(): BelongsTo
    {
        return $this->belongsTo(CommandeVenteLigne::class, 'commande_vente_ligne_id');
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(ProduitVariante::class, 'variante_id');
    }
}
