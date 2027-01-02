<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransfertActivite extends Model
{
    use HasUlids;

    protected $table = 'transfert_activites';

    protected $fillable = [
        'transfert_logistique_id',
        'user_id',
        'action',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
    ];

    // ── Relations ─────────────────────────────────────────────────────────────

    public function transfert(): BelongsTo
    {
        return $this->belongsTo(TransfertLogistique::class, 'transfert_logistique_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static array $labels = [
        'creation' => 'a créé le transfert',
        'chargement_demarre' => 'a démarré le chargement',
        'chargement_valide' => 'a validé le chargement',
        'reception_validee' => 'a validé la réception',
        'reception_invalidee' => 'a invalidé la réception',
        'cloture' => 'a clôturé le transfert',
        'annule' => 'a annulé le transfert',
        'commission_generee' => 'a généré la commission logistique',
        'versement_effectue' => 'a effectué un versement',
        'validation_admin_accord' => 'a approuvé la réception (commission générée)',
        'validation_admin_refus' => 'a refusé la réception',
        'validation_admin_auto' => 'a réceptionné le transfert (commission générée automatiquement, approbation non requise)',
        'validation_admin_auto_sans_ecart' => 'a réceptionné le transfert sans écart (accord automatique : aucun produit fabriqué)',
        'transport_modifie' => 'a modifié le transport',
        'retour_enregistre' => 'a enregistré un retour au site source',
        'retourne' => 'a enregistré le retour total au site source (transfert retourné)',
        'destination_changee' => 'a changé la destination du transfert',
        'reception_saisie_effacee' => 'a effacé la réception commencée par l\'ancienne destination',
        'regularisation_decidee' => 'a régularisé un écart de réception',
        'regularisation_compensee' => 'a compensé une régularisation d\'écart',
        'surplus_arrivee_confirmee' => 'a confirmé l\'arrivée au site source d\'un surplus retourné',
    ];

    public function getActionLabelAttribute(): string
    {
        return self::$labels[$this->action] ?? $this->action;
    }
}
