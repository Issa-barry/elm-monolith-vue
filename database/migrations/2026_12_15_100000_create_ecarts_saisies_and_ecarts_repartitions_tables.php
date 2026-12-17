<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal des écarts de quantités (ADR 0081) : une saisie par ligne d'opération, étape et passage,
 * et une répartition par motif. Aucune ligne n'est supprimée ni réécrite : seuls les champs
 * d'annulation d'une saisie sont renseignés, une fois. Tables nouvelles, aucune reprise de données :
 * les écarts antérieurs restent lisibles sur les lignes de vente et de transfert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ecarts_saisies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('etape', 30);
            $table->ulidMorphs('ligne');
            $table->ulidMorphs('operation');
            $table->foreignUlid('produit_variante_id')->constrained('produit_variantes')->restrictOnDelete();
            $table->foreignUlid('site_id')->constrained('sites')->restrictOnDelete();
            $table->foreignUlid('site_origine_id')->nullable()->constrained('sites')->nullOnDelete();
            $table->unsignedInteger('quantite_reference');
            $table->unsignedInteger('quantite_saisie');
            $table->integer('ecart');
            $table->string('sens', 20);
            $table->unsignedInteger('quantite_excedent')->default(0);
            $table->unsignedSmallInteger('passage');
            $table->foreignUlid('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('equipe_livraison_id')->nullable()->constrained('equipes_livraison')->nullOnDelete();
            $table->foreignUlid('vehicule_id')->nullable()->constrained('vehicules')->nullOnDelete();
            $table->timestamp('constate_at');
            $table->string('statut', 20)->default('actif');
            $table->foreignUlid('annule_par_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('annule_at')->nullable();
            $table->string('annulation_motif', 500)->nullable();
            $table->timestamps();

            // Deux validations simultanées de la même étape ne peuvent pas écrire le même passage.
            $table->unique(['ligne_type', 'ligne_id', 'etape', 'passage'], 'ecarts_saisies_ligne_etape_passage_unique');
            $table->index(['organization_id', 'etape', 'constate_at'], 'ecarts_saisies_org_etape_date_idx');
        });

        Schema::create('ecarts_repartitions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('ecart_saisie_id')->constrained('ecarts_saisies')->restrictOnDelete();
            // Ordre de la saisie, pour relire la répartition telle qu'elle a été déclarée.
            $table->unsignedSmallInteger('rang')->default(0);
            $table->string('motif', 40);
            $table->unsignedInteger('quantite');
            $table->string('commentaire', 500)->nullable();
            $table->string('traitement', 20);
            $table->boolean('inventaire_a_faire')->default(false);
            $table->string('regularisation_statut', 20)->nullable();
            $table->timestamps();

            $table->unique(['ecart_saisie_id', 'motif'], 'ecarts_repartitions_saisie_motif_unique');
            $table->index(['organization_id', 'traitement', 'regularisation_statut'], 'ecarts_repartitions_org_traitement_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecarts_repartitions');
        Schema::dropIfExists('ecarts_saisies');
    }
};
