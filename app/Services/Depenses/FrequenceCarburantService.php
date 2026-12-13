<?php

namespace App\Services\Depenses;

use App\Models\CommandeVente;
use App\Models\TransfertLogistique;
use App\Models\Vehicule;
use App\Support\Depenses\CompteurCommandesRavitaillement as Compteur;
use App\Support\Depenses\RegleRavitaillement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Contrôle de saisie de la fréquence des pleins (DEPCARB-009, cf. docs/depenses-carburant-commande.md) :
 * entre deux dépenses de carburant, un véhicule doit avoir fait au moins N commandes, N étant réglé
 * dans Paramètres → Dépenses (RegleRavitaillement). Le compteur est la définition partagée avec la
 * carte « Anomalies de ravitaillement » (CompteurCommandesRavitaillement) : rien n'est stocké, tout
 * est recalculé à chaque contrôle.
 *
 * Le contrôle porte sur le plein précédent **et** sur le plein suivant la commande choisie : une
 * dépense saisie en retard ne s'intercale pas entre deux pleins existants. Un véhicule sans autre
 * plein peut prendre son premier plein dès sa première commande.
 */
final class FrequenceCarburantService
{
    /** Message de refus pour la commande choisie, null si le plein est permis. */
    public function verifier(string $orgId, string $vehiculeId, CommandeVente|TransfertLogistique $commande, ?string $exceptDepenseId = null): ?string
    {
        return $this->blocages($orgId, $vehiculeId, collect([$commande]), $exceptDepenseId)[$this->cleCommande($commande)] ?? null;
    }

    /**
     * Même contrôle, à appeler dans la transaction qui enregistre la dépense : verrouille le véhicule
     * (deux pleins du même véhicule enregistrés en même temps s'attendent) puis relit ses pleins par
     * une lecture verrouillante, qui voit la dépense que l'autre transaction vient de valider.
     */
    public function verrouillerEtVerifier(string $orgId, ?string $vehiculeId, ?string $commandeVenteId, ?string $transfertLogistiqueId, ?string $exceptDepenseId = null): ?string
    {
        if (! $vehiculeId || (! $commandeVenteId && ! $transfertLogistiqueId) || ! RegleRavitaillement::actif($orgId)) {
            return null;
        }

        Vehicule::whereKey($vehiculeId)->lockForUpdate()->first(['id']);

        $commande = $commandeVenteId
            ? CommandeVente::where('organization_id', $orgId)->find($commandeVenteId)
            : TransfertLogistique::where('organization_id', $orgId)->find($transfertLogistiqueId);

        if (! $commande) {
            return null;
        }

        return $this->blocages($orgId, $vehiculeId, collect([$commande]), $exceptDepenseId, true)[$this->cleCommande($commande)] ?? null;
    }

    /**
     * Motif de refus de chaque commande, indexé par `vente:<id>` / `transfert:<id>` ; une commande
     * permise est absente du résultat. Nombre de requêtes indépendant du nombre de commandes.
     *
     * @param  Collection<int, CommandeVente|TransfertLogistique>  $commandes
     * @return array<string, string>
     */
    public function blocages(string $orgId, string $vehiculeId, Collection $commandes, ?string $exceptDepenseId = null, bool $verrouiller = false): array
    {
        if ($commandes->isEmpty() || ! RegleRavitaillement::actif($orgId)) {
            return [];
        }

        $pleins = Compteur::pleinsVehicule($orgId, $vehiculeId, $exceptDepenseId, $verrouiller);
        if ($pleins->isEmpty()) {
            return [];
        }

        $voisins = $commandes->mapWithKeys(function (CommandeVente|TransfertLogistique $c) use ($pleins) {
            $rang = Compteur::rang($c->created_at, $c->id);

            return [$this->cleCommande($c) => [
                'rang' => $rang,
                'precedent' => $pleins->last(fn (array $p) => $p['rang'] < $rang),
                'suivant' => $pleins->first(fn (array $p) => $p['rang'] > $rang),
            ]];
        });

        $debut = $voisins->map(fn (array $v) => $v['precedent']['rang'] ?? $v['rang'])->min();
        $commandesVehicule = Compteur::commandes($orgId, [$vehiculeId], CarbonImmutable::parse(substr($debut, 0, 19)))
            ->get($vehiculeId, []);
        $seuil = RegleRavitaillement::seuil($orgId);
        $commandesTexte = fn (int $n) => $n.' commande'.($n > 1 ? 's' : '');

        $blocages = [];
        foreach ($voisins as $cle => $v) {
            if ($v['precedent'] !== null && ($faites = Compteur::compter($commandesVehicule, $v['precedent']['rang'], $v['rang'])) < $seuil) {
                $blocages[$cle] = 'le véhicule doit faire encore '.$commandesTexte($seuil - $faites)
                    .' avant son prochain plein (dernier plein le '.$v['precedent']['date'].' sur '.$v['precedent']['reference']
                    .' ; '.$commandesTexte($seuil).' entre deux pleins).';
            } elseif ($v['suivant'] !== null && Compteur::compter($commandesVehicule, $v['rang'], $v['suivant']['rang']) < $seuil) {
                $blocages[$cle] = 'un plein est déjà enregistré le '.$v['suivant']['date'].' sur '.$v['suivant']['reference']
                    .', moins de '.$commandesTexte($seuil).' après celle-ci.';
            }
        }

        return $blocages;
    }

    public function cleCommande(CommandeVente|TransfertLogistique $commande): string
    {
        return ($commande instanceof CommandeVente ? 'vente:' : 'transfert:').$commande->id;
    }
}
