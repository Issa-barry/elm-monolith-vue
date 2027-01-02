<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0084, lot 2 : mode de transport, libellé figé des lignes et charge totale du véhicule (poids et
 * volume). Aucune mesure n'est préremplie (section 13) : sans saisie, seul le contrôle par catégorie
 * s'applique. Les transferts qui ont déjà un véhicule sont, par définition, en mode « flotte ».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transferts_logistiques', function (Blueprint $table) {
            $table->string('mode_transport', 20)->nullable()->after('equipe_livraison_id');
            $table->string('transporteur_nom', 150)->nullable()->after('mode_transport');
            $table->string('transporteur_telephone', 30)->nullable()->after('transporteur_nom');
            $table->string('transport_reference', 100)->nullable()->after('transporteur_telephone');
            $table->decimal('poids_depart_kg', 14, 3)->nullable()->after('transport_reference');
            $table->decimal('volume_depart_m3', 14, 5)->nullable()->after('poids_depart_kg');
            $table->json('controle_charge')->nullable()->after('volume_depart_m3');
        });

        Schema::table('transfert_lignes', function (Blueprint $table) {
            $table->string('produit_libelle', 500)->nullable()->after('variante_id');
        });

        Schema::table('vehicules', function (Blueprint $table) {
            $table->decimal('charge_utile_kg', 10, 3)->nullable();
            $table->decimal('volume_utile_m3', 10, 5)->nullable();
        });

        Schema::table('produit_variantes', function (Blueprint $table) {
            $table->decimal('poids_kg', 10, 3)->nullable();
            $table->decimal('volume_m3', 10, 5)->nullable();
        });

        DB::table('transferts_logistiques')
            ->whereNotNull('vehicule_id')
            ->whereNull('mode_transport')
            ->update(['mode_transport' => 'flotte']);
    }

    public function down(): void
    {
        Schema::table('produit_variantes', fn (Blueprint $table) => $table->dropColumn(['poids_kg', 'volume_m3']));
        Schema::table('vehicules', fn (Blueprint $table) => $table->dropColumn(['charge_utile_kg', 'volume_utile_m3']));
        Schema::table('transfert_lignes', fn (Blueprint $table) => $table->dropColumn('produit_libelle'));
        Schema::table('transferts_logistiques', fn (Blueprint $table) => $table->dropColumn([
            'mode_transport', 'transporteur_nom', 'transporteur_telephone', 'transport_reference',
            'poids_depart_kg', 'volume_depart_m3', 'controle_charge',
        ]));
    }
};
