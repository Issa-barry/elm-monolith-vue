<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Paiement de salaire supprimé, conservé avec son identité (ADR 0073, lot 2 ; même règle que
 * l'ADR 0069 pour les fiches) : même identifiant que le paiement, sa clé d'opération et son détail.
 * Une clé archivée ne recrée jamais de paiement. Écriture : PaiementSalaireService::annulerPaiement,
 * avec le motif obligatoire depuis le 02/12/2026 (décision D9 ; vide pour les annulations antérieures).
 */
class PaiePaiementAnnule extends Model
{
    protected $table = 'paie_paiements_annules';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'montant' => 'decimal:2',
        'date_paiement' => 'date',
        'paye_le' => 'datetime',
        'annule_le' => 'datetime',
    ];
}
