<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Trace des ouvertures de valorisation (ADR 0079) : une ligne par variante ouverte, jamais
 * modifiée. Elle garde les quantités constatées au moment de l'ouverture (par site et en transit),
 * le CUMP retenu, le motif et le justificatif. Aucune quantité de stock n'est modifiée par une
 * ouverture.
 *
 * Crée aussi la permission `produits.ouvrir_valorisation`, accordée à aucun rôle : seul le super
 * administrateur peut ouvrir une valorisation tant qu'un rôle ne la reçoit pas depuis l'écran
 * « Rôles et permissions ».
 */
return new class extends Migration
{
    private const PERMISSION = 'produits.ouvrir_valorisation';

    public function up(): void
    {
        Schema::create('valorisation_ouvertures', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('produit_variante_id')->constrained('produit_variantes')->restrictOnDelete();
            // declaree (saisie par un utilisateur) ou reception_achat (première réception d'achat)
            $table->string('origine', 20);
            $table->integer('quantite_sites');
            $table->integer('quantite_transit');
            $table->integer('quantite');
            $table->decimal('cump', 20, 4);
            $table->decimal('valeur', 20, 2);
            $table->text('motif')->nullable();
            $table->string('justificatif', 255)->nullable();
            // Quantités par site constatées à l'ouverture : [{site_id, site_nom, quantite}]
            $table->json('detail_sites');
            $table->nullableUlidMorphs('source');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'produit_variante_id'], 'valorisation_ouvertures_org_variante_unique');
        });

        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * La permission n'est pas retirée : un rôle a pu la recevoir depuis.
     */
    public function down(): void
    {
        Schema::dropIfExists('valorisation_ouvertures');
    }
};
