<?php

namespace App\Models;

use App\Enums\TypeVariablePaie;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaieVariable extends Model
{
    use HasUlids;

    protected $fillable = [
        'paie_ligne_id',
        'depense_id',
        'type',
        'libelle',
        'montant',
        'montant_retenu',
        'reste_reportable',
        'date_origine',
        'reportee_de_id',
        'origine_id',
        'note',
    ];

    protected $casts = [
        'type' => TypeVariablePaie::class,
        'montant' => 'decimal:2',
        'montant_retenu' => 'decimal:2',
        'reste_reportable' => 'decimal:2',
        'date_origine' => 'date',
    ];

    public function ligne(): BelongsTo
    {
        return $this->belongsTo(PaieLigne::class, 'paie_ligne_id');
    }

    public function depense(): BelongsTo
    {
        return $this->belongsTo(Depense::class);
    }

    /** Première retenue de la chaîne de reports (vide pour une retenue d'origine, ADR 0075). */
    public function origine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'origine_id');
    }

    /** Reprend le solde d'une retenue d'une période validée (ADR 0075). */
    public function estUnReport(): bool
    {
        return $this->reportee_de_id !== null;
    }
}
