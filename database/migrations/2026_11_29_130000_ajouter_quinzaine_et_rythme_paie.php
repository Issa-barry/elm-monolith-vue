<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paie par quinzaine (ADR 0073), lot 1 :
 * - `quinzaine` sur les transmissions RH et les périodes de paie : 0 = mois entier (rythme mensuel,
 *   toutes les lignes existantes), 1 = du 1er au 15, 2 = du 16 à la fin du mois. Les index uniques
 *   incluent désormais la quinzaine ;
 * - `paie_rythmes` : historique du rythme de paie de chaque organisation (mensuel par défaut).
 *
 * Non destructive : aucune donnée existante n'est modifiée (valeur par défaut 0). Le retour arrière
 * est refusé, avant toute modification, dès qu'une quinzaine ou un choix de rythme existe : il
 * supprimerait cet historique, et deux quinzaines d'un même mois violeraient l'ancien index unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transmissions_paie', function (Blueprint $table) {
            $table->unsignedTinyInteger('quinzaine')->default(0)->after('mois');
        });
        Schema::table('transmissions_paie', function (Blueprint $table) {
            // Nouvel index d'abord : la clé étrangère organization_id garde toujours un index.
            $table->unique(['organization_id', 'annee', 'mois', 'quinzaine', 'version'], 'transmission_paie_periode_version_unique');
        });
        Schema::table('transmissions_paie', function (Blueprint $table) {
            $table->dropUnique('transmission_paie_version_unique');
        });

        Schema::table('paie_periodes', function (Blueprint $table) {
            $table->unsignedTinyInteger('quinzaine')->default(0)->after('annee');
        });
        Schema::table('paie_periodes', function (Blueprint $table) {
            $table->unique(['organization_id', 'mois', 'annee', 'quinzaine'], 'paie_periodes_org_mois_annee_quinzaine_unique');
        });
        Schema::table('paie_periodes', function (Blueprint $table) {
            $table->dropUnique('paie_periodes_org_mois_annee_unique');
        });

        Schema::create('paie_rythmes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            // mensuel | quinzaine
            $table->string('rythme', 20);
            // Premier jour du premier mois concerné.
            $table->date('applicable_du');
            $table->foreignUlid('defini_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'applicable_du'], 'paie_rythmes_org_applicable_du_unique');
        });
    }

    public function down(): void
    {
        $quinzaines = DB::table('transmissions_paie')->where('quinzaine', '!=', 0)->exists()
            || DB::table('paie_periodes')->where('quinzaine', '!=', 0)->exists();
        $rythmes = Schema::hasTable('paie_rythmes') && DB::table('paie_rythmes')->exists();
        if ($quinzaines || $rythmes) {
            throw new RuntimeException('Retour arrière refusé : des paies par quinzaine ou des choix de rythme de paie existent. Sauvegardez puis supprimez ces données avant de relancer.');
        }

        Schema::dropIfExists('paie_rythmes');

        Schema::table('paie_periodes', function (Blueprint $table) {
            $table->unique(['organization_id', 'mois', 'annee'], 'paie_periodes_org_mois_annee_unique');
        });
        Schema::table('paie_periodes', function (Blueprint $table) {
            $table->dropUnique('paie_periodes_org_mois_annee_quinzaine_unique');
            $table->dropColumn('quinzaine');
        });

        Schema::table('transmissions_paie', function (Blueprint $table) {
            $table->unique(['organization_id', 'annee', 'mois', 'version'], 'transmission_paie_version_unique');
        });
        Schema::table('transmissions_paie', function (Blueprint $table) {
            $table->dropUnique('transmission_paie_periode_version_unique');
            $table->dropColumn('quinzaine');
        });
    }
};
