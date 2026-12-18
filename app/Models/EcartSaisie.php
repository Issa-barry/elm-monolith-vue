<?php

namespace App\Models;

use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\SensEcart;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Saisie d'un écart au journal (ADR 0081, JOURNAL-001) : jamais supprimée ni réécrite. Seule une
 * saisie active peut passer, une fois, au statut remplacé ou annulé.
 */
class EcartSaisie extends Model
{
    use HasUlids;

    public const STATUT_ACTIF = 'actif';

    /** Réception invalidée : une nouvelle saisie suivra (JOURNAL-002). */
    public const STATUT_REMPLACE = 'remplace';

    /** Opération annulée pour erreur de saisie (JOURNAL-003). */
    public const STATUT_ANNULE = 'annule';

    private const CHAMPS_ANNULATION = ['statut', 'annule_par_id', 'annule_at', 'annulation_motif', 'updated_at'];

    protected $table = 'ecarts_saisies';

    protected $fillable = [
        'organization_id',
        'etape',
        'ligne_type',
        'ligne_id',
        'operation_type',
        'operation_id',
        'produit_variante_id',
        'site_id',
        'site_origine_id',
        'quantite_reference',
        'quantite_saisie',
        'ecart',
        'sens',
        'quantite_excedent',
        'passage',
        'auteur_id',
        'equipe_livraison_id',
        'vehicule_id',
        'constate_at',
        'statut',
        'annule_par_id',
        'annule_at',
        'annulation_motif',
    ];

    protected function casts(): array
    {
        return [
            'etape' => EtapeEcart::class,
            'sens' => SensEcart::class,
            'quantite_reference' => 'integer',
            'quantite_saisie' => 'integer',
            'ecart' => 'integer',
            'quantite_excedent' => 'integer',
            'passage' => 'integer',
            'constate_at' => 'datetime',
            'annule_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $saisie) {
            $hors = array_diff(array_keys($saisie->getDirty()), self::CHAMPS_ANNULATION);
            if ($hors !== [] || $saisie->getOriginal('statut') !== self::STATUT_ACTIF) {
                throw new LogicException('Une saisie du journal des écarts ne se modifie pas : seule une saisie active peut être remplacée ou annulée, une fois.');
            }
        });

        static::deleting(function () {
            throw new LogicException('Une saisie du journal des écarts ne se supprime pas.');
        });
    }

    public function repartitions(): HasMany
    {
        return $this->hasMany(EcartRepartition::class, 'ecart_saisie_id')->orderBy('rang');
    }

    public function ligne(): MorphTo
    {
        return $this->morphTo();
    }

    public function operation(): MorphTo
    {
        return $this->morphTo();
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auteur_id');
    }

    public function estActive(): bool
    {
        return $this->statut === self::STATUT_ACTIF;
    }
}
