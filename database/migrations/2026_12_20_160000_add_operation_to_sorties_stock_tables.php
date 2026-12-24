<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotence des sorties de stock (ADR 0069 appliquée au stock, ADR 0079 STK-052) : clé
 * d'opération envoyée par l'écran et empreinte de la saisie, sur la demande et le retour (qui créent
 * leur ligne), et dans `sortie_stock_operations` pour la validation, la remise et l'annulation (une
 * sortie peut être validée deux fois après une remise refusée : chaque clé garde sa trace). L'index unique est
 * la garantie finale contre deux envois simultanés de la même opération. Colonnes nullables : les
 * bons et retours existants n'ont pas de clé (plusieurs null restent permis par l'index).
 *
 * `operation_id` en tête de l'index : sous MySQL, un index qui commence par `organization_id`
 * remplacerait l'index de la clé étrangère vers l'organisation et ne pourrait plus être supprimé au
 * retour arrière (erreur 1553).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sorties_stock', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable();
            $table->char('operation_empreinte', 64)->nullable();
            $table->unique(['operation_id', 'organization_id'], 'sorties_stock_operation_unique');
        });

        Schema::table('sortie_stock_retours', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable();
            $table->char('operation_empreinte', 64)->nullable();
            $table->unique(['operation_id', 'organization_id'], 'sortie_stock_retours_operation_unique');
        });

        Schema::create('sortie_stock_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sortie_stock_id')->constrained('sorties_stock')->cascadeOnDelete();
            $table->string('action', 20);
            $table->string('operation_id', 64);
            $table->char('operation_empreinte', 64);
            // Refus enregistré avec l'étape (remise au-delà du plafond) : rendu tel quel au rejeu.
            $table->text('refus')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['operation_id', 'organization_id'], 'sortie_stock_operations_operation_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sortie_stock_operations');

        Schema::table('sortie_stock_retours', function (Blueprint $table) {
            $table->dropUnique('sortie_stock_retours_operation_unique');
            $table->dropColumn(['operation_id', 'operation_empreinte']);
        });

        Schema::table('sorties_stock', function (Blueprint $table) {
            $table->dropUnique('sorties_stock_operation_unique');
            $table->dropColumn(['operation_id', 'operation_empreinte']);
        });
    }
};
