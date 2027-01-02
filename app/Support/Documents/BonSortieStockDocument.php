<?php

namespace App\Support\Documents;

use App\Models\Organization;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\User;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\Sorties\PresentationSortieStock;

/**
 * Bon de sortie de stock (ADR 0079, STK-049), au modèle officiel. Filigrane « NON VALIDÉ » tant que
 * la sortie n'est pas validée, « ANNULÉ » si elle est annulée. Une fois remise, bénéficiaire,
 * propriétaire, catégories et valeurs viennent des données figées à la remise ; avant, les valeurs
 * sont estimées au coût moyen du jour. Une sortie remise montre la quantité retournée par ligne et
 * chaque retour enregistré dans la chronologie de l'encadré.
 */
final class BonSortieStockDocument
{
    private const DATE_HEURE = PresentationSortieStock::DATE_HEURE;

    public static function depuis(SortieStock $sortie, Organization $organisation): DocumentPdf
    {
        $sortie->loadMissing(['lignes.variante.produit', 'site', 'vehicule.proprietaire', 'siteBeneficiaire', 'demandeur.personne', 'validateur.personne', 'remetteur.personne', 'annulateur.personne', 'retours.ligne', 'retours.auteur.personne']);
        $remise = $sortie->estRemise();
        // Tout bon non remis (demandé, validé, annulé — décision du 26/12/2026 pour l'annulé) : valeur
        // estimée ligne par ligne au coût moyen du jour (SOR-014), même source que le total estimé.
        // Simple présentation : rien n'est sorti, retenu ni comptabilisé. Remise : valeurs figées.
        $couts = $remise ? null : app(SortieStockService::class)->coutsMoyensCourants($sortie->lignes);

        $beneficiaire = $sortie->versVehicule()
            ? array_values(array_filter([
                'Véhicule : '.PresentationSortieStock::libelleVehicule($sortie),
                'Propriétaire : '.($sortie->proprietaire_nom ?? $sortie->vehicule?->proprietaire?->nom_affichage ?? '—'),
                $remise ? 'Imputation : retenue sur le propriétaire' : null,
            ]))
            : array_values(array_filter([
                'Usage interne',
                $sortie->site_beneficiaire_nom ?? $sortie->siteBeneficiaire?->nom ?? '—',
                $remise ? 'Imputation : charge interne' : null,
            ]));

        return new DocumentPdf(
            type: 'bon_sortie_stock',
            vue: 'pdf.bon_sortie_stock',
            titre: 'BON DE SORTIE DE STOCK',
            reference: (string) $sortie->numero,
            organisation: IdentiteOrganisation::depuis($organisation),
            lignesAgence: ['Site de sortie : '.($sortie->site_nom ?? $sortie->site?->nom ?? '—')],
            metadonnees: [
                ['cle' => 'DATE D’INTERVENTION', 'valeur' => (string) $sortie->date_intervention?->format('d/m/Y')],
                ['cle' => 'DATE DE REMISE', 'valeur' => $sortie->date_remise?->format('d/m/Y') ?? '—'],
                ['cle' => 'BON N°', 'valeur' => (string) $sortie->numero],
                ['cle' => 'STATUT', 'valeur' => (string) $sortie->statut_label],
                ...($sortie->libelleEtatRetour() !== null
                    ? [['cle' => 'RETOURS', 'valeur' => (string) $sortie->libelleEtatRetour()]]
                    : []),
            ],
            parties: [
                ['titre' => 'BÉNÉFICIAIRE', 'lignes' => $beneficiaire],
                [
                    'titre' => 'MOTIF',
                    'lignes' => [$sortie->libelleMotif(), 'Demandé par '.self::nom($sortie->demandeur)],
                ],
            ],
            colonnes: $remise ? self::colonnesRemise() : DocumentPdf::colonnesStandard('Désignation', 'Valeur estimée'),
            lignes: $sortie->lignes->map(function (SortieStockLigne $ligne) use ($remise, $couts) {
                [$unitaire, $montant] = self::valeursLigne($ligne, $couts);

                return [
                    'cellules' => array_values(array_filter([
                        $ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante),
                        (string) $ligne->quantite,
                        $remise ? (string) $ligne->qte_retournee : null,
                        $unitaire !== null ? DocumentPdf::montant($unitaire) : '—',
                        $montant !== null ? DocumentPdf::montant($montant) : '—',
                    ], fn (?string $cellule) => $cellule !== null)),
                    'detail' => self::detailLigne($ligne),
                ];
            })->values()->all(),
            totaux: [
                ['cle' => $remise ? 'TOTAL' : 'TOTAL ESTIMÉ', 'valeur' => self::total($sortie)],
            ],
            notes: $sortie->observations ?: null,
            encadre: self::encadre($sortie),
            filigrane: match (true) {
                $sortie->estAnnulee() => 'ANNULÉ',
                $sortie->estDemandee() => 'NON VALIDÉ',
                default => null,
            },
            infoPied: 'Généré le '.now()->format(self::DATE_HEURE),
        );
    }

    /** Une fois la sortie remise, la quantité retournée a sa colonne, comme sur la fiche. */
    private static function colonnesRemise(): array
    {
        return [
            ['libelle' => 'Désignation', 'numerique' => false, 'largeur' => '38%'],
            ['libelle' => 'Quantité', 'numerique' => true, 'largeur' => '12%'],
            ['libelle' => 'Retournée', 'numerique' => true, 'largeur' => '13%'],
            ['libelle' => 'Prix unitaire', 'numerique' => true, 'largeur' => '18%'],
            ['libelle' => 'Valeur', 'numerique' => true, 'largeur' => '19%'],
        ];
    }

    /**
     * Prix unitaire et valeur d'une ligne : estimés au coût moyen du jour ($couts, bon non remis),
     * sinon ceux figés sur la ligne (remise).
     *
     * @param  array<string, float|null>|null  $couts
     * @return array{0: float|string|null, 1: float|string|null}
     */
    private static function valeursLigne(SortieStockLigne $ligne, ?array $couts): array
    {
        if ($couts === null) {
            return [$ligne->valeur_unitaire, $ligne->montant];
        }
        $unitaire = $couts[(string) $ligne->produit_variante_id] ?? null;

        return [$unitaire, $unitaire !== null ? round($ligne->quantite * $unitaire, 2) : null];
    }

    private static function detailLigne(SortieStockLigne $ligne): ?string
    {
        $details = array_filter([
            $ligne->reference_snapshot ? 'Réf. '.$ligne->reference_snapshot : null,
            $ligne->numero_serie ? 'N° de série '.$ligne->numero_serie : null,
            $ligne->repere ? 'Repère '.$ligne->repere : null,
            $ligne->categorie_nom ? 'Catégorie '.$ligne->categorie_nom : null,
        ]);

        return $details === [] ? null : implode(' · ', $details);
    }

    private static function total(SortieStock $sortie): string
    {
        if ($sortie->estRemise()) {
            return $sortie->montant !== null ? DocumentPdf::montant($sortie->montant) : 'Valeur inconnue';
        }
        if ($sortie->estValidee() && $sortie->montant_estime_validation !== null) {
            return DocumentPdf::montant($sortie->montant_estime_validation);
        }
        [$montant, $inconnu] = app(SortieStockService::class)->montantEstime($sortie->lignes);

        return DocumentPdf::montant($montant).($inconnu ? ' (partiel)' : '');
    }

    /** @return array{ton: 'ok'|'attention'|'danger', titre: string, lignes: list<string>} */
    private static function encadre(SortieStock $sortie): array
    {
        if ($sortie->estAnnulee()) {
            return [
                'ton' => 'danger',
                'titre' => 'Sortie annulée',
                'lignes' => array_values(array_filter([
                    $sortie->motif_annulation ?: null,
                    $sortie->annulee_at ? 'Le '.$sortie->annulee_at->format(self::DATE_HEURE).' par '.self::nom($sortie->annulateur) : null,
                ])),
            ];
        }

        if ($sortie->estDemandee()) {
            return [
                'ton' => 'attention',
                'titre' => 'En attente de validation',
                'lignes' => [
                    self::demandee($sortie),
                    'Ce bon n’autorise aucune sortie tant qu’il n’a pas été validé.',
                ],
            ];
        }

        $regle = $sortie->regle_validation_snapshot ?? [];
        $lignes = [
            self::demandee($sortie),
            'Validée le '.$sortie->validee_at?->format(self::DATE_HEURE).' par '.self::nom($sortie->validateur)
                .($regle ? ' — rôle '.($regle['role_label'] ?? $regle['role'] ?? '').', '
                    .(($regle['plafond_illimite'] ?? false) ? 'sans limite' : 'plafond '.DocumentPdf::montant($regle['plafond'] ?? 0)) : ''),
        ];
        if ($sortie->estRemise()) {
            $lignes[] = 'Remise enregistrée le '.$sortie->remise_at?->format(self::DATE_HEURE).' par '.self::nom($sortie->remetteur)
                .' — pièces remises le '.$sortie->date_remise?->format('d/m/Y');
            foreach ($sortie->retours->sortBy('created_at') as $retour) {
                $lignes[] = self::retour($retour);
            }
        }

        return [
            'ton' => 'ok',
            'titre' => $sortie->estRemise() ? 'Sortie remise' : 'Sortie validée, à remettre',
            'lignes' => $lignes,
        ];
    }

    private static function retour(SortieStockRetour $retour): string
    {
        return 'Retour de '.$retour->quantite.' × '.($retour->ligne?->libelle_snapshot ?? '—')
            .' le '.$retour->date?->format('d/m/Y').', enregistré le '.$retour->created_at?->format(self::DATE_HEURE)
            .' par '.self::nom($retour->auteur).' — motif : '.$retour->motif;
    }

    private static function demandee(SortieStock $sortie): string
    {
        return 'Demandée le '.$sortie->created_at?->format(self::DATE_HEURE).' par '.self::nom($sortie->demandeur);
    }

    private static function nom(?User $user): string
    {
        return $user ? trim(($user->prenom ?? '').' '.($user->nom ?? '')) : '—';
    }
}
