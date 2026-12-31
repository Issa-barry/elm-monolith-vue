<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retour de livraison déclaré, puis réceptionné à l'agence (ADR 0082, section 12) : la déclaration
 * ajuste la facture sans toucher au stock ; la réception répartit la quantité déclarée et seule la
 * part saine entre en stock. Colonnes ajoutées seulement.
 *
 * Reprise de l'historique : tout retour existant (retour de livraison comme régularisation ADR 0043)
 * a déjà réintégré son stock. Il est donc « réceptionné » — valeur par défaut de la colonne, qui
 * s'applique aussi aux régularisations créées ensuite — à la date et par l'auteur de sa
 * déclaration, sa quantité entière comptée saine. Aucun mouvement de stock, aucune facture, aucune
 * commission ni aucun statut de commande n'est modifié ; aucun véhicule n'est bloqué par un ancien
 * retour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commande_vente_retours', function (Blueprint $table) {
            $table->string('statut_reception', 30)->default('receptionne')->after('retour_total');
            $table->timestamp('receptionne_at')->nullable()->after('statut_reception');
            $table->foreignUlid('receptionne_par_id')->nullable()->after('receptionne_at')
                ->constrained('users')->nullOnDelete();
            // Chauffeur de l'équipe du véhicule, figé à la déclaration (l'équipe peut changer ensuite).
            $table->foreignUlid('livreur_id')->nullable()->after('receptionne_par_id')
                ->constrained('livreurs')->nullOnDelete();
            $table->text('commentaire_reception')->nullable()->after('livreur_id');
            $table->boolean('derogation_meme_auteur')->default(false)->after('commentaire_reception');
            $table->string('suivi_commercial', 20)->nullable()->after('derogation_meme_auteur');

            $table->index(['organization_id', 'statut_reception'], 'cv_retours_org_statut_reception_idx');
            $table->index(['organization_id', 'suivi_commercial'], 'cv_retours_org_suivi_commercial_idx');
        });

        Schema::table('commande_vente_retour_lignes', function (Blueprint $table) {
            // Répartition de la quantité déclarée à la réception ; nulles tant que le retour attend.
            $table->unsignedInteger('quantite_recue_saine')->nullable()->after('quantite_retournee');
            $table->unsignedInteger('quantite_cassee')->nullable()->after('quantite_recue_saine');
            $table->unsignedInteger('quantite_perdue')->nullable()->after('quantite_cassee');
            $table->unsignedInteger('quantite_restee_client')->nullable()->after('quantite_perdue');
            $table->unsignedInteger('quantite_refus_annule')->nullable()->after('quantite_restee_client');
            $table->unsignedInteger('quantite_autre')->nullable()->after('quantite_refus_annule');
            $table->text('justification_autre')->nullable()->after('quantite_autre');
            // Revenue en plus de la déclaration, mise de côté hors stock (section 7).
            $table->unsignedInteger('quantite_mise_de_cote')->nullable()->after('justification_autre');
        });

        DB::table('commande_vente_retours')
            ->whereNull('receptionne_at')
            ->update([
                'statut_reception' => 'receptionne',
                'receptionne_at' => DB::raw('created_at'),
                'receptionne_par_id' => DB::raw('created_by'),
            ]);

        DB::table('commande_vente_retour_lignes')
            ->whereNull('quantite_recue_saine')
            ->update([
                'quantite_recue_saine' => DB::raw('quantite_retournee'),
                'quantite_cassee' => 0,
                'quantite_perdue' => 0,
                'quantite_restee_client' => 0,
                'quantite_refus_annule' => 0,
                'quantite_autre' => 0,
                'quantite_mise_de_cote' => 0,
            ]);
    }

    public function down(): void
    {
        Schema::table('commande_vente_retour_lignes', function (Blueprint $table) {
            $table->dropColumn([
                'quantite_recue_saine', 'quantite_cassee', 'quantite_perdue', 'quantite_restee_client',
                'quantite_refus_annule', 'quantite_autre', 'justification_autre', 'quantite_mise_de_cote',
            ]);
        });

        // MySQL a pu faire servir l'un des deux index ci-dessous à la clé étrangère organization_id, en
        // supprimant son index implicite : le rétablir d'abord, sinon leur suppression est refusée.
        if (DB::getDriverName() !== 'sqlite' && ! Schema::hasIndex('commande_vente_retours', 'commande_vente_retours_organization_id_foreign')) {
            Schema::table('commande_vente_retours', function (Blueprint $table) {
                $table->index('organization_id', 'commande_vente_retours_organization_id_foreign');
            });
        }

        Schema::table('commande_vente_retours', function (Blueprint $table) {
            $table->dropIndex('cv_retours_org_statut_reception_idx');
            $table->dropIndex('cv_retours_org_suivi_commercial_idx');
            $table->dropConstrainedForeignId('receptionne_par_id');
            $table->dropConstrainedForeignId('livreur_id');
            $table->dropColumn(['statut_reception', 'receptionne_at', 'commentaire_reception', 'derogation_meme_auteur', 'suivi_commercial']);
        });
    }
};
