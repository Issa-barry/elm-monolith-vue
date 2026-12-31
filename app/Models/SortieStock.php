<?php

namespace App\Models;

use App\Enums\DestinationSortie;
use App\Enums\MotifSortieStock;
use App\Enums\StatutSortieStock;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bon de sortie de stock (ADR 0079, lot 3) : sortie physique d'un site vers un véhicule ou vers un
 * usage interne. Créé, validé, remis, annulé ou retourné seulement par SortieStockService.
 *
 * Imputation (STK-043) déduite par le serveur et figée à la remise : retenue sur le propriétaire du
 * véhicule, ou charge interne. Les retenues sur les fiches arrivent au lot 4.
 */
class SortieStock extends Model
{
    use HasUlids;

    public const PREFIXE_NUMERO = 'BS';

    public const IMPUTATION_RETENUE_PROPRIETAIRE = 'retenue_proprietaire';

    public const IMPUTATION_CHARGE_INTERNE = 'charge_interne';

    protected $table = 'sorties_stock';

    protected $fillable = [
        'organization_id', 'numero', 'site_id', 'destination', 'vehicule_id', 'site_beneficiaire_id',
        'motif', 'motif_precision', 'date_intervention', 'date_remise', 'observations', 'statut',
        'created_by', 'contenu_modifie_par', 'contenu_modifie_at', 'operation_id', 'operation_empreinte',
        'validee_par', 'validee_at', 'montant_estime_validation', 'regle_validation_snapshot',
        'remise_par', 'remise_at', 'annulee_par', 'annulee_at', 'motif_annulation',
        'site_nom', 'vehicule_immatriculation', 'vehicule_categorie', 'proprietaire_id', 'proprietaire_nom',
        'site_beneficiaire_nom', 'imputation', 'montant', 'comptabilisee_at', 'comptabilisation_erreur',
    ];

    protected $appends = ['statut_label'];

    protected function casts(): array
    {
        return [
            'statut' => StatutSortieStock::class,
            'destination' => DestinationSortie::class,
            'motif' => MotifSortieStock::class,
            'date_intervention' => 'date',
            'date_remise' => 'date',
            'contenu_modifie_at' => 'datetime',
            'validee_at' => 'datetime',
            'remise_at' => 'datetime',
            'annulee_at' => 'datetime',
            'comptabilisee_at' => 'datetime',
            'montant_estime_validation' => 'decimal:2',
            'montant' => 'decimal:2',
            'regle_validation_snapshot' => 'array',
        ];
    }

    public function getStatutLabelAttribute(): string
    {
        return $this->statut?->label() ?? '';
    }

    public function libelleMotif(): string
    {
        return $this->motif === MotifSortieStock::AUTRE && $this->motif_precision
            ? 'Autre : '.$this->motif_precision
            : (string) $this->motif?->label();
    }

    public function estDemandee(): bool
    {
        return $this->statut === StatutSortieStock::DEMANDEE;
    }

    public function estValidee(): bool
    {
        return $this->statut === StatutSortieStock::VALIDEE;
    }

    public function estRemise(): bool
    {
        return $this->statut === StatutSortieStock::REMISE;
    }

    public function estAnnulee(): bool
    {
        return $this->statut === StatutSortieStock::ANNULEE;
    }

    /**
     * Mention des retours d'une sortie remise (décision du 31/12/2026) : « Retour partiel » ou
     * « Retour intégral » selon les quantités retournées, null sans retour. Simple présentation :
     * le statut reste « Remise ».
     */
    public function libelleEtatRetour(): ?string
    {
        if (! $this->estRemise()) {
            return null;
        }
        $retournee = (int) $this->lignes->sum('qte_retournee');
        if ($retournee <= 0) {
            return null;
        }

        return $retournee >= (int) $this->lignes->sum('quantite') ? 'Retour intégral' : 'Retour partiel';
    }

    public function versVehicule(): bool
    {
        return $this->destination === DestinationSortie::VEHICULE;
    }

    /** Bénéficiaire lisible : figé après la remise, courant avant. */
    public function libelleBeneficiaire(): string
    {
        if ($this->versVehicule()) {
            return 'Véhicule '.($this->vehicule_immatriculation ?? $this->vehicule?->immatriculation ?? '—');
        }

        return 'Usage interne — '.($this->site_beneficiaire_nom ?? $this->siteBeneficiaire?->nom ?? '—');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function vehicule(): BelongsTo
    {
        return $this->belongsTo(Vehicule::class)->withTrashed();
    }

    public function siteBeneficiaire(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_beneficiaire_id')->withTrashed();
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(SortieStockLigne::class);
    }

    public function retours(): HasMany
    {
        return $this->hasMany(SortieStockRetour::class);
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

    public function remetteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'remise_par');
    }

    public function annulateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulee_par');
    }
}
