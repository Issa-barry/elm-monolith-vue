<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Circuit unique de transfert, lot 1 (ADR 0084). Ajouts seulement, aucune donnée existante modifiée :
 *  - `equipe_figee_at` (TRL-010) : date à laquelle l'équipe a été figée au départ. Vide pour un
 *    transfert déjà parti, dont la commission garde la règle précédente ;
 *  - `cloture_automatique` (TRL-029) : réception approuvée après la mise en service de la nouvelle
 *    clôture. Faux pour tous les transferts existants, qui ne se clôturent jamais par effet indirect ;
 *  - clé d'opération de l'annulation d'une régularisation (TRL-038, ADR 0069).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transferts_logistiques', function (Blueprint $table) {
            $table->timestamp('equipe_figee_at')->nullable();
            $table->boolean('cloture_automatique')->default(false);
        });

        Schema::table('ecarts_regularisations', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable();
            $table->char('operation_empreinte', 64)->nullable();
            // `operation_id` en tête : sous MySQL, un index commençant par `organization_id`
            // remplacerait celui de la clé étrangère et bloquerait le retour arrière (erreur 1553).
            $table->unique(['operation_id', 'organization_id'], 'ecarts_regularisations_operation_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ecarts_regularisations', function (Blueprint $table) {
            $table->dropUnique('ecarts_regularisations_operation_unique');
            $table->dropColumn(['operation_id', 'operation_empreinte']);
        });

        Schema::table('transferts_logistiques', function (Blueprint $table) {
            $table->dropColumn(['equipe_figee_at', 'cloture_automatique']);
        });
    }
};
