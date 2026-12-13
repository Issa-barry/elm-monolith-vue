<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contrôle du nombre de commandes entre deux pleins (DEPCARB-009) : actif à 3 dès le déploiement
 * (décision du 13/12/2026). Pour chaque organisation existante qui ne l'a pas encore réglé, écrit le
 * réglage par défaut et la date réelle d'activation (celle du déploiement), lue par la carte
 * « Anomalies de ravitaillement » (RegleRavitaillement::controleEnVigueurDepuis()). Réglage modifiable
 * ensuite dans Paramètres → Dépenses ; aucune donnée existante modifiée ni supprimée.
 */
return new class extends Migration
{
    private const LIGNES = [
        'depenses_controle_frequence_carburant_actif' => ['1', 'boolean', 'Controler le nombre de commandes entre deux pleins d\'un vehicule'],
        'depenses_commandes_entre_pleins' => ['3', 'integer', 'Nombre de commandes entre deux pleins d\'un vehicule'],
        'depenses_controle_frequence_carburant_depuis' => [null, 'string', 'Activation du controle du nombre de commandes entre deux pleins'],
    ];

    public function up(): void
    {
        $maintenant = now()->toDateTimeString();

        foreach (DB::table('organizations')->pluck('id') as $orgId) {
            $existantes = DB::table('parametres')
                ->where('organization_id', $orgId)
                ->whereIn('cle', array_keys(self::LIGNES))
                ->pluck('cle')
                ->all();
            if ($existantes !== []) {
                continue;
            }

            foreach (self::LIGNES as $cle => [$valeur, $type, $description]) {
                DB::table('parametres')->insert([
                    'id' => (string) Str::ulid(),
                    'organization_id' => $orgId,
                    'cle' => $cle,
                    'valeur' => $valeur ?? $maintenant,
                    'type' => $type,
                    'groupe' => 'depenses',
                    'description' => $description,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ]);
            }
            // Cache de Parametre::get() (une valeur absente peut y être mémorisée).
            foreach (array_keys(self::LIGNES) as $cle) {
                Cache::forget("parametre_{$orgId}_{$cle}");
            }
        }
    }

    public function down(): void
    {
        // Réglage métier : conservé au retour arrière (aucune suppression de données).
    }
};
