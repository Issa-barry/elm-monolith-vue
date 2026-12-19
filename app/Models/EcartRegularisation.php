<?php

namespace App\Models;

use App\Support\Stock\Ecarts\DecisionRegularisation;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Décision de régularisation d'une part d'écart (ADR 0081, REGUL-005, JOURNAL-001) : jamais
 * supprimée ni réécrite. Seule sa compensation est renseignée, une fois.
 */
class EcartRegularisation extends Model
{
    use HasUlids;

    private const CHAMPS_COMPENSATION = ['compensee_par_id', 'compensee_at', 'updated_at'];

    protected $table = 'ecarts_regularisations';

    protected $fillable = [
        'organization_id',
        'ecart_repartition_id',
        'decision',
        'quantite',
        'source_type',
        'source_id',
        'commentaire',
        'auteur_id',
        'decide_at',
        'compensee_par_id',
        'compensee_at',
    ];

    protected function casts(): array
    {
        return [
            'decision' => DecisionRegularisation::class,
            'quantite' => 'integer',
            'decide_at' => 'datetime',
            'compensee_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $regularisation) {
            $hors = array_diff(array_keys($regularisation->getDirty()), self::CHAMPS_COMPENSATION);
            if ($hors !== [] || $regularisation->getOriginal('compensee_par_id') !== null) {
                throw new LogicException('Une décision de régularisation ne se modifie pas : elle se compense, une fois.');
            }
        });

        static::deleting(function () {
            throw new LogicException('Une décision de régularisation ne se supprime pas.');
        });
    }

    public function repartition(): BelongsTo
    {
        return $this->belongsTo(EcartRepartition::class, 'ecart_repartition_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }

    /** Décision de compensation qui a annulé celle-ci (REGUL-005). */
    public function compensation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'compensee_par_id');
    }

    public function estCompensee(): bool
    {
        return $this->compensee_par_id !== null;
    }
}
