<?php

use App\Support\Depenses\RegistreTypesDepense;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Libellé unique et référence des types de dépense (ADR 0076, docs/depenses-concernes.md).
 *
 * - `reference` : numérotée ici par organisation, du plus ancien au plus récent, types supprimés
 *   compris (une référence n'est jamais réutilisée). Reste nullable pour ne pas reconstruire la
 *   table sous SQLite ; le modèle la renseigne toujours à la création.
 * - `libelle_normalise` : libellé sans majuscules, accents ni espaces en trop, NULL pour un type
 *   supprimé, qui libère ainsi son libellé.
 *
 * Aucun doublon n'est corrigé automatiquement : s'il en reste, la migration s'arrête avant toute
 * modification et les liste. Le rattrapage se fait au cas par cas (renommage ou fusion).
 */
return new class extends Migration
{
    public function up(): void
    {
        $types = DB::table('depense_types')
            ->orderBy('organization_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'organization_id', 'code', 'libelle', 'deleted_at']);

        $this->refuserDoublons($types);

        Schema::table('depense_types', function (Blueprint $table) {
            $table->unsignedInteger('reference')->nullable()->after('organization_id');
            $table->string('libelle_normalise', 150)->nullable()->after('libelle');
        });

        $numeros = [];
        foreach ($types as $type) {
            $numeros[$type->organization_id] = ($numeros[$type->organization_id] ?? 0) + 1;

            DB::table('depense_types')->where('id', $type->id)->update([
                'reference' => $numeros[$type->organization_id],
                'libelle_normalise' => $type->deleted_at === null
                    ? RegistreTypesDepense::normaliserLibelle((string) $type->libelle)
                    : null,
            ]);
        }

        Schema::table('depense_types', function (Blueprint $table) {
            $table->unique(['organization_id', 'reference'], 'depense_types_org_reference_unique');
            $table->unique(['organization_id', 'libelle_normalise'], 'depense_types_org_libelle_unique');
        });
    }

    public function down(): void
    {
        Schema::table('depense_types', function (Blueprint $table) {
            $table->dropUnique('depense_types_org_reference_unique');
            $table->dropUnique('depense_types_org_libelle_unique');
        });

        Schema::table('depense_types', function (Blueprint $table) {
            $table->dropColumn(['reference', 'libelle_normalise']);
        });
    }

    private function refuserDoublons(Collection $types): void
    {
        $doublons = $types
            ->whereNull('deleted_at')
            ->groupBy(fn ($t) => $t->organization_id.'|'.RegistreTypesDepense::normaliserLibelle((string) $t->libelle))
            ->filter(fn (Collection $groupe) => $groupe->count() > 1)
            ->map(fn (Collection $groupe) => "« {$groupe->first()->libelle} » (organisation {$groupe->first()->organization_id}) : codes ".$groupe->pluck('code')->implode(', '))
            ->values();

        if ($doublons->isNotEmpty()) {
            throw new RuntimeException(
                "Types de dépense en doublon : renommer ou fusionner avant de migrer (docs/depenses-concernes.md).\n"
                .$doublons->implode("\n")
            );
        }
    }
};
