<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Contrôle CI de l'organisation du code (docs/refactor-controllers-mono-action.md, audit du
 * 28/11/2026) : un contrôleur par action, aucun appel entre contrôleurs, aucun nouveau service à
 * la racine de app/Services.
 *
 * Les listes d'exceptions figent l'existant : elles ne font que rétrécir. Un fichier mis au
 * standard doit en être retiré (le test échoue sinon), et aucun nouveau fichier n'y est ajouté
 * sans décision documentée.
 */
class OrganisationArchitectureTest extends TestCase
{
    private const A_DECOUPER = 'Multi-actions existant : à découper en contrôleurs __invoke() selon docs/refactor-controllers-mono-action.md.';

    private const A_RENOMMER = 'Action unique existante : à renommer en __invoke() (renommage trivial).';

    private const FONCTION_PARTAGEE = 'Fonction publique partagée portée par un contrôleur : à sortir vers app/Support ou app/Enums.';

    private const APPEL_A_SORTIR = 'Appelle une fonction d\'un autre contrôleur : à remplacer par app/Support ou app/Enums.';

    private const SUPPORT_E2E = 'Support des tests E2E : routes déclarées seulement si APP_ENV=e2e.';

    /** Méthodes publiques admises en plus de __invoke() : constructeur, interface HasMiddleware. */
    private const METHODES_ADMISES = ['__construct', '__invoke', 'middleware'];

    /** @var array<string, string> fichier => raison */
    private const CONTROLEURS_NON_CONFORMES = [
        'app/Http/Controllers/Api/Backoffice/Logistique/CommissionsController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Api/Backoffice/Logistique/TransfertsController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Api/Client/VehiculesController.php' => self::FONCTION_PARTAGEE,
        'app/Http/Controllers/Api/Produits/ProduitController.php' => self::A_DECOUPER,
        'app/Http/Controllers/CashbackController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionAjustementController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionConsultantController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionLogistiqueController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionProprietaireController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionSiteController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CommissionVenteController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/CompteTresorerieController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/ControleEncaissementsController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/FinancementAgenceController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/HistoriqueActionsController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/InterAgencesController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/JournalFinancierController.php' => self::A_RENOMMER,
        'app/Http/Controllers/Comptabilite/MouvementFondsController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/PaiementFicheController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/PaiementFichePaiementController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/PaiementPeriodeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/RemisesAgencesController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/SalaireController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/SituationTresorerieController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Comptabilite/SoldeOuvertureTresorerieController.php' => self::A_DECOUPER,
        'app/Http/Controllers/ContratController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Divers/IndexCommunicationController.php' => self::FONCTION_PARTAGEE,
        'app/Http/Controllers/EmployeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/EquipeLivraisonController.php' => self::A_DECOUPER,
        'app/Http/Controllers/FonctionRhController.php' => self::A_DECOUPER,
        'app/Http/Controllers/FournisseurController.php' => self::A_DECOUPER,
        'app/Http/Controllers/ImportFlotteController.php' => self::A_DECOUPER,
        'app/Http/Controllers/ImportVehiculesMajController.php' => self::A_DECOUPER,
        'app/Http/Controllers/LivreurController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PackingController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PaieController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PaiePaiementController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PaieVariableController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Parrains/CompteParrainController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Parrains/ParrainController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PieceIdentiteController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PrestataireController.php' => self::A_DECOUPER,
        'app/Http/Controllers/PropositionVehiculeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/ProprietaireController.php' => self::A_DECOUPER,
        'app/Http/Controllers/ReceptionValidationAdminController.php' => self::A_RENOMMER,
        'app/Http/Controllers/Rh/AffectationRemunerationController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Rh/MotifsAbsence/MotifAbsenceController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Rh/SaisieRemunerationController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Rh/TransmissionPaieController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/CommissionRegleController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/ModuleController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/OrganisationController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/ReconfigurationPartagesController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/StockAjustementController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Settings/ThemeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Testing/CommissionE2eDiagnosticController.php' => self::SUPPORT_E2E,
        'app/Http/Controllers/Testing/CommissionE2eFixturesController.php' => self::SUPPORT_E2E,
        'app/Http/Controllers/TransfertLogistiqueController.php' => self::A_DECOUPER,
        'app/Http/Controllers/TransfertStatutController.php' => self::A_DECOUPER,
        'app/Http/Controllers/TypeVehiculeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/VehiculeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Vehicules/Parrain/ParrainRedirection.php' => 'Classe utilitaire, pas un contrôleur : à déplacer hors de app/Http/Controllers.',
        'app/Http/Controllers/Ventes/DemanderCodeAnnulationExceptionnelleController.php' => self::FONCTION_PARTAGEE,
        'app/Http/Controllers/Ventes/Precommandes/AnnulationPrecommandeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Ventes/Precommandes/PreparationPrecommandeController.php' => self::A_DECOUPER,
        'app/Http/Controllers/Ventes/Precommandes/RemboursementPrecommandeController.php' => self::FONCTION_PARTAGEE,
        'app/Http/Controllers/Ventes/Regularisation/RecapitulatifRegularisationVenteController.php' => self::FONCTION_PARTAGEE,
        'app/Http/Controllers/VersementCommissionLogistiqueController.php' => self::A_RENOMMER,
        'app/Http/Controllers/VersementController.php' => self::A_DECOUPER,
    ];

    /** @var array<string, string> fichier => raison */
    private const APPELS_ENTRE_CONTROLEURS = [
        'app/Http/Controllers/Api/Client/CommissionsCompteController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Api/Client/VehiculesRattachesController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/EquipeLivraisonController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Rh/Absences/HistoriqueAbsenceController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Rh/AffectationRemunerationController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Rh/TransmissionPaieController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Rh/TypesRemuneration/HistoriqueTypeRemunerationController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Settings/ReconfigurationPartagesController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/VehiculeController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/ConfirmerAnnulationExceptionnelleController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/Precommandes/AnnulationPrecommandeController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/Precommandes/RetraitPrecommandeController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/Regularisation/ConfirmerRegularisationVenteController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/Regularisation/DemanderCodeRegularisationVenteController.php' => self::APPEL_A_SORTIR,
        'app/Http/Controllers/Ventes/Regularisation/RemboursementRegularisationVenteController.php' => self::APPEL_A_SORTIR,
    ];

    /** @var list<string> services présents à la racine de app/Services au 28/11/2026 */
    private const SERVICES_RACINE_EXISTANTS = [
        'AnnulationExceptionnelleService.php',
        'AuditLogService.php',
        'CashbackEligibiliteService.php',
        'CashbackService.php',
        'CommandeVenteActiviteService.php',
        'CommandeVenteRetourService.php',
        'CommandeVenteService.php',
        'CommissionAdjustmentService.php',
        'CommissionEnveloppePartAllocationService.php',
        'CommissionLogistiqueService.php',
        'CommissionPaymentService.php',
        'CommissionSearchService.php',
        'CommissionStatusResolver.php',
        'CommissionTriggerService.php',
        'CommissionVenteCalculatorService.php',
        'DepenseImputationService.php',
        'DerogationImpayesService.php',
        'DroitAjustementStockService.php',
        'DroitCreationDepenseService.php',
        'ExpoPushNotificationService.php',
        'GrossisteTarifResolver.php',
        'ImageService.php',
        'InstallationService.php',
        'MatriculeService.php',
        'MediaService.php',
        'ModuleService.php',
        'MouvementStockMotifService.php',
        'MouvementStockService.php',
        'OtpService.php',
        'PaieCalculService.php',
        'PdvCheckoutService.php',
        'PeriodeCalculatorService.php',
        'PeriodeComptableService.php',
        'PeriodePaiementService.php',
        'PeriodePayabilityChecker.php',
        'PeriodeValidationService.php',
        'PhoneCountryInfo.php',
        'PhoneNormalizer.php',
        'PieceIdentiteService.php',
        'PieceIdentiteStorageService.php',
        'PrixUsineResolver.php',
        'PrixVenteNatureResolver.php',
        'ProduitService.php',
        'ProduitSeuilAlerteService.php',
        'PropositionConversionService.php',
        'ReferenceNumeroService.php',
        'RegistrationService.php',
        'RoleNamingService.php',
        'SavedFilterService.php',
        'SiteNamingService.php',
        'SiteScopeService.php',
        'SolvabiliteService.php',
        'StockReservationService.php',
        'StockStatutService.php',
        'TableauDeBordService.php',
        'TelephoneOwnerLookupService.php',
        'ThemePolicyService.php',
        'TransfertActiviteService.php',
        'TransfertEcartReceptionService.php',
        'TransfertLogistiqueService.php',
        'TransfertRetourService.php',
        'UserInvitationService.php',
        'VarianteService.php',
        'VehiculeCapaciteService.php',
        'VehiculeCommandeContext.php',
        'VehiculeCommandeContextResolver.php',
    ];

    public function test_chaque_controleur_ne_porte_qu_une_action_invoke(): void
    {
        $fautifs = [];

        foreach ($this->fichiersPhp('app/Http/Controllers') as $fichier) {
            if ($fichier === 'app/Http/Controllers/Controller.php') {
                continue;
            }

            $code = $this->codeSansCommentaires($fichier);

            if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+\w+/m', $code) !== 1) {
                continue;
            }

            preg_match_all('/^\s*(?:(?:final|abstract)\s+)*public\s+(?:static\s+)?function\s+&?(\w+)/m', $code, $methodes);

            $conforme = in_array('__invoke', $methodes[1], true)
                && array_diff($methodes[1], self::METHODES_ADMISES) === [];

            if (! $conforme) {
                $fautifs[] = $fichier;
            }
        }

        $this->comparer(
            $fautifs,
            self::CONTROLEURS_NON_CONFORMES,
            'Contrôleur hors convention : une seule méthode publique __invoke() par contrôleur, rangé dans app/Http/Controllers/<Domaine>/ (docs/refactor-controllers-mono-action.md).',
        );
    }

    public function test_aucun_controleur_n_appelle_un_autre_controleur(): void
    {
        $appel = '/(?:\bnew\s+[\w\\\\]*Controller\b|\bapp\(\s*[\w\\\\]*Controller::class|(?<![\w\\\\])[\w\\\\]*Controller::(?!class\b)\w+\s*\()/';
        $fautifs = [];

        foreach ($this->fichiersPhp('app/Http/Controllers') as $fichier) {
            if (preg_match($appel, $this->codeSansCommentaires($fichier)) === 1) {
                $fautifs[] = $fichier;
            }
        }

        $this->comparer(
            $fautifs,
            self::APPELS_ENTRE_CONTROLEURS,
            'Appel d\'un contrôleur depuis un autre : une règle, un libellé ou une validation partagés vont dans app/Support/<Domaine> ou app/Enums, jamais dans un contrôleur.',
        );
    }

    public function test_aucun_nouveau_service_a_la_racine_de_app_services(): void
    {
        $presents = array_map('basename', glob($this->racine().'/app/Services/*.php') ?: []);
        sort($presents);

        $this->assertSame(
            [],
            array_values(array_diff($presents, self::SERVICES_RACINE_EXISTANTS)),
            'Nouveau service à la racine de app/Services : range-le dans le dossier de son domaine (app/Services/<Domaine>/).',
        );
        $this->assertSame(
            [],
            array_values(array_diff(self::SERVICES_RACINE_EXISTANTS, $presents)),
            'Service rangé dans un dossier de domaine ou supprimé : retire-le de SERVICES_RACINE_EXISTANTS.',
        );
    }

    /**
     * @param  list<string>  $fautifs
     * @param  array<string, string>  $exceptions
     */
    private function comparer(array $fautifs, array $exceptions, string $consigne): void
    {
        $nouveaux = array_values(array_diff($fautifs, array_keys($exceptions)));
        $inutiles = array_values(array_diff(array_keys($exceptions), $fautifs));

        $this->assertSame([], $nouveaux, $consigne."\nFichiers :\n- ".implode("\n- ", $nouveaux));
        $this->assertSame(
            [],
            $inutiles,
            "Exception devenue inutile (fichier mis au standard, déplacé ou supprimé) : retire-la de la liste d'OrganisationArchitectureTest.\n- ".implode("\n- ", $inutiles),
        );
    }

    private function codeSansCommentaires(string $fichier): string
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents($this->racine().'/'.$fichier)) as $jeton) {
            if (is_array($jeton) && in_array($jeton[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($jeton) ? $jeton[1] : $jeton;
        }

        return $code;
    }

    /**
     * @return list<string> chemins relatifs à la racine, séparateur /
     */
    private function fichiersPhp(string $dossier): array
    {
        $fichiers = [];
        $iterateur = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->racine().'/'.$dossier));

        foreach ($iterateur as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $fichiers[] = str_replace('\\', '/', substr($fichier->getPathname(), strlen($this->racine()) + 1));
            }
        }

        sort($fichiers);

        return $fichiers;
    }

    private function racine(): string
    {
        return dirname(__DIR__, 3);
    }
}
