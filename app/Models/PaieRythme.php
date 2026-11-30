<?php

namespace App\Models;

use App\Enums\RythmePaie;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rythme de paie d'une organisation à partir d'un mois (ADR 0073). Le rythme d'un mois est celui de
 * la dernière entrée dont la date d'application est antérieure ou égale au 1er du mois ; sans entrée,
 * la paie est mensuelle. Écritures : App\Services\Rh\Paie\RythmePaieService.
 */
class PaieRythme extends Model
{
    use HasUlids;

    protected $table = 'paie_rythmes';

    protected $fillable = ['organization_id', 'rythme', 'applicable_du', 'defini_par'];

    protected function casts(): array
    {
        return [
            'rythme' => RythmePaie::class,
            'applicable_du' => 'date',
        ];
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'defini_par');
    }
}
