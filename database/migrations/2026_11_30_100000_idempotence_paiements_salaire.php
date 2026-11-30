<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotence des paiements de salaire (ADR 0073, lot 2 ; même mécanisme que l'ADR 0069 pour les
 * fiches) :
 * - `operation_id` / `operation_empreinte` sur `paie_paiements` : la clé d'opération envoyée par
 *   l'écran (en-tête Idempotency-Key) et l'empreinte de ses paramètres. Une même opération ne paie
 *   qu'une fois une ligne de paie (index unique). Vides pour l'historique ;
 * - `paie_paiements_annules` : un paiement supprimé y est copié avec son identifiant et sa clé. Une
 *   clé d'un paiement annulé ne recrée jamais de paiement.
 *
 * Non destructive. Le retour arrière laisse intacts les paiements et leurs montants ; il ne retire
 * que les clés d'opération et refuse de supprimer une archive de paiements annulés non vide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paie_paiements', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable()->after('created_by');
            $table->string('operation_empreinte', 64)->nullable()->after('operation_id');
            $table->unique(['paie_ligne_id', 'operation_id'], 'paie_paiements_ligne_operation_unique');
            $table->index('operation_id', 'paie_paiements_operation_idx');
        });

        Schema::create('paie_paiements_annules', function (Blueprint $table) {
            // Même identifiant que le paiement supprimé (et donc que la source de sa pièce contrepassée).
            $table->ulid('id')->primary();
            $table->ulid('organization_id');
            $table->ulid('paie_ligne_id');
            $table->ulid('site_id')->nullable();
            $table->decimal('montant', 15, 2);
            $table->date('date_paiement')->nullable();
            $table->string('mode_paiement', 20)->nullable();
            $table->string('moyen_paiement_detail', 50)->nullable();
            $table->string('reference_paiement', 190)->nullable();
            $table->ulid('compte_tresorerie_id')->nullable();
            $table->text('note')->nullable();
            $table->ulid('created_by')->nullable();
            $table->string('operation_id', 64)->nullable();
            $table->string('operation_empreinte', 64)->nullable();
            $table->timestamp('paye_le')->nullable();
            $table->ulid('annule_par')->nullable();
            $table->timestamp('annule_le');
            $table->timestamps();

            $table->index(['organization_id', 'operation_id'], 'paie_paiements_annules_operation_idx');
            $table->index('paie_ligne_id', 'paie_paiements_annules_ligne_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('paie_paiements_annules') && DB::table('paie_paiements_annules')->exists()) {
            throw new RuntimeException('Retour arrière refusé : la table paie_paiements_annules contient des paiements annulés. Sauvegardez-la puis videz-la avant de relancer.');
        }

        Schema::dropIfExists('paie_paiements_annules');

        Schema::table('paie_paiements', function (Blueprint $table) {
            $table->dropUnique('paie_paiements_ligne_operation_unique');
            $table->dropIndex('paie_paiements_operation_idx');
            $table->dropColumn(['operation_id', 'operation_empreinte']);
        });
    }
};
