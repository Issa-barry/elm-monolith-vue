<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décisions de régularisation des parts « À régulariser » (ADR 0081, REGUL-001 à 010) : une ligne par
 * décision, jamais réécrite ; une décision s'annule par compensation. Le retour au site source après
 * la réception (D18) est la première décision enregistrée ; les autres viennent avec la fiche du
 * transfert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecarts_regularisations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('ecart_repartition_id')->constrained('ecarts_repartitions')->restrictOnDelete();
            $table->string('decision', 40);
            $table->unsignedInteger('quantite');
            // Origine des mouvements de la décision (ligne de retour pour D18) : null sans mouvement.
            $table->nullableUlidMorphs('source');
            $table->string('commentaire', 500)->nullable();
            $table->foreignUlid('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decide_at');
            // Compensation (REGUL-005) : la décision qui annule celle-ci.
            $table->ulid('compensee_par_id')->nullable();
            $table->timestamp('compensee_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'decision'], 'ecarts_regul_org_decision_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecarts_regularisations');
    }
};
