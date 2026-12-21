<?php

namespace App\Models;

use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Part d'un écart attribuée à un motif (ADR 0081). Motif, quantité, commentaire, traitement,
 * caractère d'excédent et traitement proposé à la réception ne changent jamais ; seul le statut de
 * régularisation évolue, d'après ses décisions.
 */
class EcartRepartition extends Model
{
    use HasUlids;

    public const REGULARISATION_EN_ATTENTE = 'en_attente';

    /** Toute la quantité de la part est couverte par des décisions non compensées. */
    public const REGULARISATION_REGULARISEE = 'regularisee';

    /** Toute la quantité est couverte, uniquement par des classements sans suite. */
    public const REGULARISATION_CLASSEE_SANS_SUITE = 'classee_sans_suite';

    /** Surplus renvoyé au site source dont l'arrivée n'est pas encore confirmée. */
    public const REGULARISATION_RETOUR_EN_COURS = 'retour_en_cours';

    /** Statuts d'un surplus qui n'est pas encore traité : ils bloquent la clôture du transfert. */
    public const STATUTS_NON_TRAITES = [self::REGULARISATION_EN_ATTENTE, self::REGULARISATION_RETOUR_EN_COURS];

    private const CHAMPS_MODIFIABLES = ['regularisation_statut', 'updated_at'];

    protected $table = 'ecarts_repartitions';

    protected $fillable = [
        'organization_id',
        'ecart_saisie_id',
        'rang',
        'motif',
        'quantite',
        'commentaire',
        'traitement',
        'inventaire_a_faire',
        'est_excedent',
        'traitement_propose',
        'traitement_propose_commentaire',
        'regularisation_statut',
    ];

    protected function casts(): array
    {
        return [
            'motif' => MotifEcart::class,
            'traitement' => TraitementEcart::class,
            'quantite' => 'integer',
            'rang' => 'integer',
            'inventaire_a_faire' => 'boolean',
            'est_excedent' => 'boolean',
            'traitement_propose' => TraitementSurplus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $repartition) {
            if (array_diff(array_keys($repartition->getDirty()), self::CHAMPS_MODIFIABLES) !== []) {
                throw new LogicException('Une répartition du journal des écarts ne se modifie pas.');
            }
        });

        static::deleting(function () {
            throw new LogicException('Une répartition du journal des écarts ne se supprime pas.');
        });
    }

    public function saisie(): BelongsTo
    {
        return $this->belongsTo(EcartSaisie::class, 'ecart_saisie_id');
    }

    public function regularisations(): HasMany
    {
        return $this->hasMany(EcartRegularisation::class, 'ecart_repartition_id');
    }

    /**
     * Décisions en vigueur : ni compensées, ni compensations elles-mêmes (une compensation ne couvre
     * aucune quantité, elle en libère).
     */
    public function decisionsEnVigueur(): HasMany
    {
        return $this->regularisations()
            ->whereNull('compensee_par_id')
            ->where('decision', '!=', DecisionRegularisation::COMPENSATION->value);
    }

    /** Quantité de la part que n'a encore couverte aucune décision non compensée (REGUL-010). */
    public function quantiteEnAttente(): int
    {
        $decidee = (int) $this->decisionsEnVigueur()->sum('quantite');

        return max(0, $this->quantite - $decidee);
    }

    /**
     * Statut relu des décisions en vigueur, après une décision ou une compensation : en attente tant
     * qu'une quantité reste à décider, classée sans suite si seuls des classements sans suite la
     * couvrent, régularisée sinon.
     */
    public function actualiserStatutRegularisation(): void
    {
        if ($this->quantiteEnAttente() > 0) {
            $statut = self::REGULARISATION_EN_ATTENTE;
        } elseif ($this->decisionsEnVigueur()
            ->where('decision', DecisionRegularisation::RETOUR_SURPLUS->value)
            ->whereNull('arrivee_confirmee_at')
            ->exists()) {
            $statut = self::REGULARISATION_RETOUR_EN_COURS;
        } else {
            $autre = $this->decisionsEnVigueur()
                ->where('decision', '!=', DecisionRegularisation::CLASSEE_SANS_SUITE->value)
                ->exists();
            $statut = $autre ? self::REGULARISATION_REGULARISEE : self::REGULARISATION_CLASSEE_SANS_SUITE;
        }

        if ($this->regularisation_statut !== $statut) {
            $this->update(['regularisation_statut' => $statut]);
        }
    }

    public function statutRegularisationLabel(): ?string
    {
        return match ($this->regularisation_statut) {
            self::REGULARISATION_EN_ATTENTE => 'En attente',
            self::REGULARISATION_REGULARISEE => 'Régularisé',
            self::REGULARISATION_CLASSEE_SANS_SUITE => 'Classé sans suite',
            self::REGULARISATION_RETOUR_EN_COURS => 'Retour en cours',
            default => null,
        };
    }
}
