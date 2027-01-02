<?php

namespace App\Models;

use App\Enums\CategorieVehicule;
use App\Services\Commission\FicheSiteResponsableService;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicule extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'site_id',
        'nom_vehicule',
        'marque',
        'modele',
        'immatriculation',
        'type_vehicule_id',
        'capacite_packs',
        'capacite_bouteilles',
        // Limites de la charge totale (ADR 0084, TRL-012) : absentes = non contrôlées, jamais zéro.
        'charge_utile_kg',
        'volume_utile_m3',
        'derogation_impayes_autorisee',
        'seuil_derogation_impayes',
        'proprietaire_id',
        'parrain_id',
        'categorie',
        'livraison_vente',
        'livraison_logistique',
        'livraison_grossiste',
        'photo_path',
        'is_active',
    ];

    /**
     * `immatriculation_normalisee` n'est jamais dans $fillable : elle est recalculée
     * automatiquement à chaque sauvegarde (cf. booted() ci-dessous), jamais confiée à
     * l'appelant — un seul endroit peut la faire diverger de `immatriculation`, jamais aucun.
     */
    protected static function booted(): void
    {
        static::saving(function (self $vehicule) {
            $vehicule->immatriculation_normalisee = self::normaliserImmatriculation($vehicule->immatriculation);
        });

        // Une commission non payée se paie au site actuel du véhicule (06/10/2026) : toute
        // réaffectation doit passer par le modèle (jamais un update() de requête) pour arriver ici.
        static::updated(function (self $vehicule) {
            if ($vehicule->wasChanged('site_id')) {
                app(FicheSiteResponsableService::class)->resynchroniserPourVehicule($vehicule->organization_id, $vehicule->id);
            }
        });
    }

    /**
     * Clé de comparaison stricte pour détecter les doublons "même plaque, saisie différemment"
     * (tirets/espaces/points/casse ignorés) — ex : "BK-4627-02", "bk 4627 02" et "BK.4627.02"
     * normalisent tous vers "BK462702". Utilisée pour l'unicité par organisation (cf. migration
     * add_immatriculation_normalisee_to_vehicules_table) et par ImportFlotteParser pour
     * retrouver un véhicule existant quel que soit le format saisi dans le fichier.
     */
    public static function normaliserImmatriculation(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_strtoupper(trim($value), 'UTF-8');

        return preg_replace('/[^A-Z0-9]/u', '', $value) ?? '';
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'categorie' => CategorieVehicule::class,
            'livraison_vente' => 'boolean',
            'livraison_logistique' => 'boolean',
            'livraison_grossiste' => 'boolean',
            'capacite_packs' => 'integer',
            'capacite_bouteilles' => 'integer',
            'charge_utile_kg' => 'float',
            'volume_utile_m3' => 'float',
            'derogation_impayes_autorisee' => 'boolean',
            'seuil_derogation_impayes' => 'integer',
        ];
    }

    protected $appends = ['photo_url', 'type_label', 'usage_label', 'categorie_label'];

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? '/storage/'.$this->photo_path : null;
    }

    public function getTypeLabelAttribute(): string
    {
        return $this->relationLoaded('typeVehicule') && $this->typeVehicule
            ? $this->typeVehicule->nom
            : '';
    }

    public function getCategorieLabelAttribute(): string
    {
        return $this->categorie?->label() ?? '';
    }

    /**
     * Libellé d'usage affiché dans la gestion des véhicules (Index/Show) — dérivé des trois
     * booléens plutôt que stocké, pour une seule source de vérité. "Usage non défini" est
     * le cas d'un véhicule créé par import flotte sans qu'aucun usage n'ait été saisi dans
     * le fichier (cf. ImportFlotteParser) — jamais possible via le formulaire manuel, qui
     * exige toujours au moins un usage (cf. VehiculeController::ensureAuMoinsUnUsage()).
     */
    public function getUsageLabelAttribute(): string
    {
        $usages = array_keys(array_filter([
            'Vente' => $this->livraison_vente,
            'Logistique' => $this->livraison_logistique,
            'Grossiste' => $this->livraison_grossiste,
        ]));

        return $usages === [] ? 'Usage non défini' : implode(' + ', $usages);
    }

    /**
     * Un véhicule sans aucun usage n'a pas sa place dans les opérations métier — déjà
     * garanti par scopeLivraisonVente()/scopeLivraisonLogistique()/scopeLivraisonGrossiste()
     * ci-dessous (qui l'excluent tous), cette méthode ne fait que centraliser la lecture de cet
     * état pour l'UI et les contrôles applicatifs.
     */
    public function aAuMoinsUnUsage(): bool
    {
        return $this->livraison_vente || $this->livraison_logistique || $this->livraison_grossiste;
    }

    // ── Relations ─────────────────────────────────────────────────────────────

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function typeVehicule(): BelongsTo
    {
        return $this->belongsTo(TypeVehicule::class, 'type_vehicule_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function proprietaire(): BelongsTo
    {
        return $this->belongsTo(Proprietaire::class);
    }

    /**
     * Parrain (phase 1, sans commission ni historique — cf. docs/parrainage-vehicule.md) :
     * pointeur simple, remplacé sans trace du précédent en cas de changement, sur le même
     * modèle que proprietaire().
     */
    public function parrain(): BelongsTo
    {
        return $this->belongsTo(Parrain::class);
    }

    public function equipe(): HasOne
    {
        return $this->hasOne(EquipeLivraison::class, 'vehicule_id');
    }

    public function frais(): HasMany
    {
        return $this->hasMany(VehiculeFrais::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(CommissionLogistique::class);
    }

    /**
     * Capacité maximale de chargement par catégorie de produit (Sachet eau, Bouteille...),
     * propre à ce véhicule — seule et unique source de vérité, aucun héritage depuis le type
     * (décision produit du 17/08/2026, cf. VehiculeCapaciteService::capacitesParCategorie()).
     */
    public function capacites(): HasMany
    {
        return $this->hasMany(VehiculeCapacite::class);
    }

    /**
     * Ventes rattachées à ce véhicule (colonne directe commandes_ventes.vehicule_id, pas de
     * relation inverse jusqu'ici) — cf. onglet Situation, VehiculeSituationVentesService.
     */
    public function commandesVentes(): HasMany
    {
        return $this->hasMany(CommandeVente::class);
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    /**
     * Véhicules sélectionnables pour une vente/PDV — remplace l'ancien filtre
     * `categorie = 'externe'` (cf. CommandeVenteFormBuilder, Ventes\IndexPdvController).
     */
    public function scopeLivraisonVente($query)
    {
        return $query->where('livraison_vente', true);
    }

    /**
     * Véhicules sélectionnables pour un transfert logistique — remplace l'ancien filtre
     * `categorie = 'interne'` (cf. TransfertLogistiqueController).
     */
    public function scopeLivraisonLogistique($query)
    {
        return $query->where('livraison_logistique', true);
    }

    /**
     * Véhicules sélectionnables pour une livraison à un client grossiste (processus de commission
     * transfert_grossiste, ADR 0023) — usage propre, indépendant de Vente et de Logistique.
     */
    public function scopeLivraisonGrossiste($query)
    {
        return $query->where('livraison_grossiste', true);
    }

    // ── Métier ────────────────────────────────────────────────────────────────

    /**
     * Somme taux propriétaire + taux membres équipe.
     * Doit être égale à 100 pour que les commissions soient générées.
     */
    public function sommeTauxTotale(): float
    {
        if (! $this->equipe) {
            return 0.0;
        }

        return (float) $this->equipe->taux_commission_proprietaire + $this->equipe->sommeTaux();
    }
}
