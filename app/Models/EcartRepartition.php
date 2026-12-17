<?php

namespace App\Models;

use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Part d'un écart attribuée à un motif (ADR 0081). Motif, quantité, commentaire et traitement ne
 * changent jamais ; seul le statut de régularisation évolue, d'après ses décisions.
 */
class EcartRepartition extends Model
{
    use HasUlids;

    public const REGULARISATION_EN_ATTENTE = 'en_attente';

    /** Toute la quantité de la part est couverte par des décisions non compensées. */
    public const REGULARISATION_REGULARISEE = 'regularisee';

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

    /** Quantité de la part que n'a encore couverte aucune décision non compensée (REGUL-010). */
    public function quantiteEnAttente(): int
    {
        $decidee = (int) $this->regularisations()->whereNull('compensee_par_id')->sum('quantite');

        return max(0, $this->quantite - $decidee);
    }
}
