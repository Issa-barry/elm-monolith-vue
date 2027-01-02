<?php

namespace App\Models;

use App\Enums\StatutTransfertStock;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Transfert de stock entre deux sites de l'organisation (ADR 0079, lot 5, STK-030 à STK-036). Écrit
 * uniquement par TransfertStockService. Ni véhicule, ni équipe, ni commission.
 */
class TransfertStock extends Model
{
    use HasUlids;

    public const PREFIXE_NUMERO = 'TS';

    protected $table = 'transferts_stock';

    protected $fillable = [
        'organization_id', 'numero', 'site_source_id', 'site_destination_id', 'statut', 'observations',
        'created_by', 'contenu_modifie_par', 'contenu_modifie_at',
        'validee_par', 'validee_at',
        'expediee_par', 'expediee_at', 'date_expedition', 'motif_reliquat',
        'recue_par', 'recue_at', 'date_reception',
        'cloturee_non_recue_par', 'cloturee_non_recue_at', 'motif_non_recu',
        'annulee_par', 'annulee_at', 'motif_annulation',
    ];

    protected $appends = ['statut_label'];

    protected function casts(): array
    {
        return [
            'statut' => StatutTransfertStock::class,
            'contenu_modifie_at' => 'datetime',
            'validee_at' => 'datetime',
            'expediee_at' => 'datetime',
            'date_expedition' => 'date',
            'recue_at' => 'datetime',
            'date_reception' => 'date',
            'cloturee_non_recue_at' => 'datetime',
            'annulee_at' => 'datetime',
        ];
    }

    public function getStatutLabelAttribute(): ?string
    {
        return $this->statut?->label();
    }

    public function estDemande(): bool
    {
        return $this->statut === StatutTransfertStock::DEMANDE;
    }

    public function estValide(): bool
    {
        return $this->statut === StatutTransfertStock::VALIDE;
    }

    public function estAnnule(): bool
    {
        return $this->statut === StatutTransfertStock::ANNULE;
    }

    public function estExpedie(): bool
    {
        return $this->statut === StatutTransfertStock::EXPEDIE;
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(TransfertStockLigne::class);
    }

    public function siteSource(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_source_id');
    }

    public function siteDestination(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_destination_id');
    }

    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function modificateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contenu_modifie_par');
    }

    public function validateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validee_par');
    }

    public function expediteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'expediee_par');
    }

    public function receptionnaire(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recue_par');
    }

    public function cloturateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cloturee_non_recue_par');
    }

    public function annulateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulee_par');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
