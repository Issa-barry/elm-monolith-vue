<?php

namespace App\Support\Depenses;

/**
 * Colonnes de l'export CSV des dépenses avec les imputations issues du stock (ADR 0083,
 * DEPIMP-033) : les 14 colonnes actuelles, suivies des colonnes propres aux deux origines.
 *
 * Pour une ligne issue du stock, « Montant (GNF) » et « Dépenses (GNF) » restent vides : une somme
 * de ces colonnes dans un tableur n'additionne jamais les deux familles ; les montants du bon sont
 * uniquement dans « Valeur remise », « Valeur retournée » et « Net imputable ».
 */
final class ExportCsvDepensesConsolidees
{
    /** Les 14 colonnes de l'export actuel (origine `saisies`), inchangées. */
    public const ENTETES_DEPENSES_SAISIES = [
        'Référence', 'Date', 'Type', 'Catégorie', 'Concerné', 'Téléphone concerné',
        'Véhicule', 'Montant (GNF)', 'Dépenses (GNF)', 'Statut', 'Site',
        'Saisi par', 'Validé par', 'Commentaire',
    ];

    public const ENTETES = [
        ...self::ENTETES_DEPENSES_SAISIES,
        'Origine', 'Valeur remise (GNF)', 'Valeur retournée (GNF)', 'Net imputable (GNF)',
        "Statut d'imputation", 'Statut comptable', "Date d'intervention", 'Document source',
        'Nombre de produits',
    ];

    /**
     * @param  array<string, mixed>  $ligne  ligne de ListeConsolideeDepenses::toutesLesLignes
     * @return list<string>
     */
    public static function ligne(array $ligne): array
    {
        if (($ligne['origine'] ?? null) === 'stock') {
            return [
                (string) $ligne['numero'],
                (string) $ligne['date_remise'],
                (string) $ligne['type']['libelle'],
                (string) $ligne['type']['categorie_label'],
                (string) ($ligne['proprietaire_nom'] ?? ''),
                (string) ($ligne['beneficiaire_telephone'] ?? ''),
                (string) ($ligne['vehicule_immatriculation'] ?? ''),
                '',
                '',
                (string) $ligne['statut_label'],
                (string) ($ligne['site']['nom'] ?? ''),
                (string) ($ligne['user']['name'] ?? ''),
                (string) ($ligne['validateur']['name'] ?? ''),
                '',
                (string) $ligne['origine_label'],
                self::montant($ligne['valeur_remise']),
                self::montant($ligne['valeur_retournee']),
                self::montant($ligne['net_imputable']),
                (string) ($ligne['statut_imputation_label'] ?? ''),
                (string) $ligne['statut_comptable_label'],
                (string) ($ligne['date_intervention'] ?? ''),
                (string) $ligne['numero'],
                (string) $ligne['nombre_produits'],
            ];
        }

        return [
            (string) $ligne['id'],
            (string) $ligne['date_depense'],
            (string) ($ligne['type']['libelle'] ?? ''),
            (string) ($ligne['type']['categorie_label'] ?? ''),
            (string) ($ligne['beneficiaire_label'] ?? ''),
            (string) ($ligne['beneficiaire_telephone'] ?? ''),
            (string) ($ligne['vehicule_nom'] ?? ''),
            self::montant($ligne['montant']),
            '0',
            (string) $ligne['statut_label'],
            (string) ($ligne['site']['nom'] ?? ''),
            (string) ($ligne['user']['name'] ?? ''),
            (string) ($ligne['validateur']['name'] ?? ''),
            (string) ($ligne['commentaire'] ?? ''),
            (string) ($ligne['origine_label'] ?? 'Saisie'),
            '',
            '',
            self::montant($ligne['net_imputable'] ?? null),
            '',
            '',
            '',
            '',
            '',
        ];
    }

    /** Montant au format de l'export actuel (« 120 000 ») ; vide quand il est sans objet. */
    private static function montant(mixed $valeur): string
    {
        return $valeur === null ? '' : number_format((float) $valeur, 0, ',', ' ');
    }
}
