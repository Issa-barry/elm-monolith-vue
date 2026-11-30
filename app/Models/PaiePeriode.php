<?php

namespace App\Models;

use App\Enums\StatutPeriodePaie;
use App\Support\Rh\Paie\PeriodePaie;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaiePeriode extends Model
{
    use HasUlids, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'mois',
        'annee',
        // 0 = mois entier, 1 = du 1er au 15, 2 = du 16 à la fin du mois (ADR 0073).
        'quinzaine',
        'statut',
        'notes',
        'transmission_paie_id',
        'reprise_par',
        'reprise_le',
    ];

    protected $casts = [
        'mois' => 'integer',
        'annee' => 'integer',
        'quinzaine' => 'integer',
        'statut' => StatutPeriodePaie::class,
        'reprise_le' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(PaieLigne::class, 'paie_periode_id');
    }

    /** Version de la transmission RH reprise dans la période (ADR 0041). */
    public function transmission(): BelongsTo
    {
        return $this->belongsTo(TransmissionPaie::class, 'transmission_paie_id');
    }

    public function repreneur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reprise_par');
    }

    /** Mois entier, ou quinzaine au rythme « deux fois par mois » (ADR 0073). */
    public function periode(): PeriodePaie
    {
        return new PeriodePaie($this->annee, $this->mois, (int) ($this->quinzaine ?? PeriodePaie::MOIS_ENTIER));
    }

    /** « Novembre 2026 » ou « Décembre 2026, 1re quinzaine (1er au 15) ». */
    public function labelPeriode(): string
    {
        return ucfirst($this->periode()->libelle());
    }

    public function peutEtrePayee(): bool
    {
        return in_array($this->statut, [StatutPeriodePaie::VALIDE_RH, StatutPeriodePaie::PAYE], true);
    }
}
