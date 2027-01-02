<?php

use App\Features\ModuleFeature;
use App\Features\TableauDeBordFeature;
use App\Http\Controllers\Account\IndexAccountController;
use App\Http\Controllers\Account\ToggleActiveAccountController;
use App\Http\Controllers\Achats\AnnulerCommandeAchatController;
use App\Http\Controllers\Achats\CloturerCommandeAchatController;
use App\Http\Controllers\Achats\CreateCommandeAchatController;
use App\Http\Controllers\Achats\DestroyCommandeAchatController;
use App\Http\Controllers\Achats\EditCommandeAchatController;
use App\Http\Controllers\Achats\Factures\AnnulerFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\ComptabiliserFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\CreateFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\EditFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\IndexFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\PdfFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\ShowFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\StoreFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\StorePaiementFournisseurController;
use App\Http\Controllers\Achats\Factures\UpdateFactureFournisseurController;
use App\Http\Controllers\Achats\Factures\ValiderFactureFournisseurController;
use App\Http\Controllers\Achats\IndexCommandeAchatController;
use App\Http\Controllers\Achats\PdfCommandeAchatController;
use App\Http\Controllers\Achats\Receptions\IndexReceptionAchatController;
use App\Http\Controllers\Achats\Receptions\StoreReceptionAchatController;
use App\Http\Controllers\Achats\ShowCommandeAchatController;
use App\Http\Controllers\Achats\StoreCommandeAchatController;
use App\Http\Controllers\Achats\UpdateCommandeAchatController;
use App\Http\Controllers\Achats\ValiderCommandeAchatController;
use App\Http\Controllers\Api\Search\GlobalSearchController;
use App\Http\Controllers\Auth\AcceptInvitation\AcceptAcceptInvitationController;
use App\Http\Controllers\Auth\AcceptInvitation\CheckPhoneAcceptInvitationController;
use App\Http\Controllers\Auth\AcceptInvitation\ResendOtpAcceptInvitationController;
use App\Http\Controllers\Auth\AcceptInvitation\ShowAcceptInvitationController;
use App\Http\Controllers\Auth\AcceptInvitation\VerifyOtpAcceptInvitationController;
use App\Http\Controllers\Auth\ForcePasswordChange\ShowForcePasswordChangeController;
use App\Http\Controllers\Auth\ForcePasswordChange\UpdateForcePasswordChangeController;
use App\Http\Controllers\Auth\RegisterLookupController;
use App\Http\Controllers\Auth\RegisterOtpController;
use App\Http\Controllers\Auth\StoreLivreurRegistrationController;
use App\Http\Controllers\CashbackController;
use App\Http\Controllers\Client\EarningsClientDashboardController;
use App\Http\Controllers\Client\IndexClientDashboardController;
use App\Http\Controllers\Client\ProfileClientDashboardController;
use App\Http\Controllers\Client\ProposalsClientDashboardController;
use App\Http\Controllers\Client\QrCodeClientDashboardController;
use App\Http\Controllers\Client\StoreVehicleProposalClientDashboardController;
use App\Http\Controllers\Client\VehicleBalanceClientDashboardController;
use App\Http\Controllers\Client\VehiclesClientDashboardController;
use App\Http\Controllers\Clients\CreateClientController;
use App\Http\Controllers\Clients\DestroyClientController;
use App\Http\Controllers\Clients\DestroyVehiculeClientController;
use App\Http\Controllers\Clients\EditClientController;
use App\Http\Controllers\Clients\IndexClientController;
use App\Http\Controllers\Clients\QualifierClientController;
use App\Http\Controllers\Clients\ShowClientController;
use App\Http\Controllers\Clients\ShowTarifsGrossisteClientController;
use App\Http\Controllers\Clients\StoreClientController;
use App\Http\Controllers\Clients\StoreVehiculeClientController;
use App\Http\Controllers\Clients\UpdateCashbackClientController;
use App\Http\Controllers\Clients\UpdateClientController;
use App\Http\Controllers\Clients\UpdateDerogationClientController;
use App\Http\Controllers\Clients\UpdateTarifsGrossisteClientController;
use App\Http\Controllers\Clients\UpdateVehiculeClientController;
use App\Http\Controllers\Clients\VerifierTelephoneClientController;
use App\Http\Controllers\Comptabilite\ApprovisionnerCaisseAgentController;
use App\Http\Controllers\Comptabilite\CommissionAjustementController;
use App\Http\Controllers\Comptabilite\CommissionConsultantController;
use App\Http\Controllers\Comptabilite\CommissionLogistiqueController as ComptabiliteCommissionLogistiqueController;
use App\Http\Controllers\Comptabilite\CommissionMonitoring\IndexCommissionMonitoringController;
use App\Http\Controllers\Comptabilite\CommissionMonitoring\RelancerCommissionMonitoringController;
use App\Http\Controllers\Comptabilite\CommissionProprietaireController;
use App\Http\Controllers\Comptabilite\CommissionSiteController;
use App\Http\Controllers\Comptabilite\CommissionVenteController as ComptabiliteCommissionVenteController;
use App\Http\Controllers\Comptabilite\CompteTresorerieController;
use App\Http\Controllers\Comptabilite\ControleEncaissementsController;
use App\Http\Controllers\Comptabilite\FinancementAgenceController;
use App\Http\Controllers\Comptabilite\HistoriqueActionsController;
use App\Http\Controllers\Comptabilite\InterAgencesController;
use App\Http\Controllers\Comptabilite\JournalFinancierController;
use App\Http\Controllers\Comptabilite\MouvementFondsController;
use App\Http\Controllers\Comptabilite\PaiementFicheController;
use App\Http\Controllers\Comptabilite\PaiementFicheLotController;
use App\Http\Controllers\Comptabilite\PaiementFichePaiementController;
use App\Http\Controllers\Comptabilite\PaiementPeriodeController;
use App\Http\Controllers\Comptabilite\RemisesAgencesController;
use App\Http\Controllers\Comptabilite\SalaireController;
use App\Http\Controllers\Comptabilite\Salaires\ReprendreTransmissionPaieController;
use App\Http\Controllers\Comptabilite\Salaires\ValiderPeriodePaieController;
use App\Http\Controllers\Comptabilite\SituationTresorerieController;
use App\Http\Controllers\Comptabilite\SoldeOuvertureTresorerieController;
use App\Http\Controllers\Comptabilite\TransfererMobileMoneyAgentController;
use App\Http\Controllers\Comptabilite\VerserCaisseAgentController;
use App\Http\Controllers\Contacts\Categories\AttribuerCategoriesEntrepriseController;
use App\Http\Controllers\Contacts\Categories\AttribuerCategoriesPersonneController;
use App\Http\Controllers\Contacts\Categories\IndexCategoriesController;
use App\Http\Controllers\Contacts\Categories\OrdonnerCategoriesController;
use App\Http\Controllers\Contacts\Categories\StoreCategorieLibreController;
use App\Http\Controllers\Contacts\Categories\StoreSousCategorieController;
use App\Http\Controllers\Contacts\Categories\UpdateCategorieLibreController;
use App\Http\Controllers\Contacts\Categories\UpdateSousCategorieController;
use App\Http\Controllers\Contacts\CreateContactController;
use App\Http\Controllers\Contacts\Entreprises\IndexEntrepriseController;
use App\Http\Controllers\Contacts\Entreprises\ShowEntrepriseController;
use App\Http\Controllers\Contacts\Entreprises\StoreEntrepriseController;
use App\Http\Controllers\Contacts\Entreprises\StoreFonctionEntrepriseController;
use App\Http\Controllers\Contacts\Entreprises\UpdateEntrepriseController;
use App\Http\Controllers\Contacts\Fusions\AnnulerFusionController;
use App\Http\Controllers\Contacts\Fusions\CreateFusionController;
use App\Http\Controllers\Contacts\Fusions\IndexFusionController;
use App\Http\Controllers\Contacts\Fusions\ShowFusionController;
use App\Http\Controllers\Contacts\Fusions\StoreFusionController;
use App\Http\Controllers\Contacts\Interlocuteurs\AccesCommissionsInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\DefinirPrincipalInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\DesactiverInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\ReactiverInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\RechercheTelephoneInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\StoreInterlocuteurController;
use App\Http\Controllers\Contacts\Interlocuteurs\UpdateInterlocuteurController;
use App\Http\Controllers\Contacts\Personnes\IndexPersonneController;
use App\Http\Controllers\Contacts\Personnes\ShowPersonneController;
use App\Http\Controllers\Contacts\Personnes\StoreFonctionPersonneController;
use App\Http\Controllers\Contacts\Personnes\StorePersonneController;
use App\Http\Controllers\Contacts\Personnes\UpdatePersonneController;
use App\Http\Controllers\Contacts\RechercheTelephoneContactController;
use App\Http\Controllers\Depenses\CommandesCarburantDepenseController;
use App\Http\Controllers\Depenses\ConcerneDetailDepenseController;
use App\Http\Controllers\Depenses\CreateDepenseController;
use App\Http\Controllers\Depenses\DestroyDepenseController;
use App\Http\Controllers\Depenses\EditDepenseController;
use App\Http\Controllers\Depenses\ExportCsvDepenseController;
use App\Http\Controllers\Depenses\HistoriqueDepenseController;
use App\Http\Controllers\Depenses\ImprimerDepenseController;
use App\Http\Controllers\Depenses\IndexDepenseController;
use App\Http\Controllers\Depenses\RejeterDepenseController;
use App\Http\Controllers\Depenses\ShowDepenseController;
use App\Http\Controllers\Depenses\SoumettreDepenseController;
use App\Http\Controllers\Depenses\StoreDepenseController;
use App\Http\Controllers\Depenses\SuggestionsDepenseController;
use App\Http\Controllers\Depenses\Types\DestroyDepenseTypeController;
use App\Http\Controllers\Depenses\Types\ExportExcelDepenseTypeController;
use App\Http\Controllers\Depenses\Types\ExportPdfDepenseTypeController;
use App\Http\Controllers\Depenses\Types\Import\AnalyserDepenseTypeImportController;
use App\Http\Controllers\Depenses\Types\Import\ConfirmerDepenseTypeImportController;
use App\Http\Controllers\Depenses\Types\Import\ModeleDepenseTypeImportController;
use App\Http\Controllers\Depenses\Types\IndexDepenseTypeController;
use App\Http\Controllers\Depenses\Types\StoreDepenseTypeController;
use App\Http\Controllers\Depenses\Types\ToggleDepenseTypeController;
use App\Http\Controllers\Depenses\Types\UpdateDepenseTypeController;
use App\Http\Controllers\Depenses\UpdateDepenseController;
use App\Http\Controllers\Depenses\ValiderDepenseController;
use App\Http\Controllers\Depenses\VehiculeDetailDepenseController;
use App\Http\Controllers\Divers\IndexCommunicationController;
use App\Http\Controllers\Divers\IndexDashboardCarburantPneusController;
use App\Http\Controllers\Divers\IndexDashboardCommissionsController;
use App\Http\Controllers\Divers\IndexDashboardController;
use App\Http\Controllers\Divers\IndexDashboardDepensesController;
use App\Http\Controllers\Divers\IndexDashboardEcartsController;
use App\Http\Controllers\Divers\IndexDashboardRhController;
use App\Http\Controllers\Divers\IndexDashboardStockController;
use App\Http\Controllers\Divers\IndexDashboardVehiculesController;
use App\Http\Controllers\Divers\MarkReadContactController;
use App\Http\Controllers\Divers\UnreadCountContactController;
use App\Http\Controllers\EquipeLivraisonController;
use App\Http\Controllers\FournisseurController;
use App\Http\Controllers\ImportVehiculesMajController;
use App\Http\Controllers\InstallWizard\ResolvePhoneInstallWizardController;
use App\Http\Controllers\InstallWizard\SendEmailCodeInstallWizardController;
use App\Http\Controllers\InstallWizard\ShowInstallWizardController;
use App\Http\Controllers\InstallWizard\StoreInstallWizardController;
use App\Http\Controllers\InstallWizard\VerifyEmailCodeInstallWizardController;
use App\Http\Controllers\InstallWizard\VerifyTokenInstallWizardController;
use App\Http\Controllers\LivreurController;
use App\Http\Controllers\Livreurs\UpdateLivreurController;
use App\Http\Controllers\Logistique\ChangerDestinationTransfertController;
use App\Http\Controllers\Logistique\CompenserRegularisationEcartController;
use App\Http\Controllers\Logistique\ConfirmerArriveeSurplusController;
use App\Http\Controllers\Logistique\DeciderRegularisationEcartController;
use App\Http\Controllers\Logistique\EnregistrerRetourTransfertController;
use App\Http\Controllers\Logistique\ModifierTransportTransfertController;
use App\Http\Controllers\Logistique\OuvrirEcartReceptionController;
use App\Http\Controllers\Logistique\OuvrirTransfertRedirigeController;
use App\Http\Controllers\PackingController;
use App\Http\Controllers\PaieController;
use App\Http\Controllers\PaiePaiementController;
use App\Http\Controllers\PaieVariableController;
use App\Http\Controllers\Parrains\CompteParrainController;
use App\Http\Controllers\Parrains\ParrainController;
use App\Http\Controllers\PieceIdentiteController;
use App\Http\Controllers\PrestataireController;
use App\Http\Controllers\Produits\AjusterStockProduitController;
use App\Http\Controllers\Produits\ApercuCategorieProduitController;
use App\Http\Controllers\Produits\ArchiverProduitController;
use App\Http\Controllers\Produits\Categories\ApercuSortiesCategorieController;
use App\Http\Controllers\Produits\Categories\DestroyCategorieController;
use App\Http\Controllers\Produits\Categories\IndexCategorieController;
use App\Http\Controllers\Produits\Categories\StoreCategorieController;
use App\Http\Controllers\Produits\Categories\ToggleCategorieController;
use App\Http\Controllers\Produits\Categories\UpdateCategorieController;
use App\Http\Controllers\Produits\CreateProduitController;
use App\Http\Controllers\Produits\DestroyProduitController;
use App\Http\Controllers\Produits\EditProduitController;
use App\Http\Controllers\Produits\HistoriqueProduitController;
use App\Http\Controllers\Produits\Imports\ConfirmImportProduitsController;
use App\Http\Controllers\Produits\Imports\CreateImportProduitsController;
use App\Http\Controllers\Produits\Imports\IndexImportProduitsController;
use App\Http\Controllers\Produits\Imports\RepriseImportProduitsController;
use App\Http\Controllers\Produits\Imports\RetryImportProduitsController;
use App\Http\Controllers\Produits\Imports\ShowImportProduitsController;
use App\Http\Controllers\Produits\Imports\StoreImportProduitsController;
use App\Http\Controllers\Produits\Imports\TemplateImportProduitsController;
use App\Http\Controllers\Produits\IndexProduitController;
use App\Http\Controllers\Produits\Medias\AssignerVariantesMediaController;
use App\Http\Controllers\Produits\Medias\DefinirPrincipaleMediaController;
use App\Http\Controllers\Produits\Medias\DestroyMediaController;
use App\Http\Controllers\Produits\Medias\ReordonnerMediaController;
use App\Http\Controllers\Produits\Medias\StoreMediaController;
use App\Http\Controllers\Produits\Options\DestroyOptionCatalogueController;
use App\Http\Controllers\Produits\Options\DestroyValeurOptionCatalogueController;
use App\Http\Controllers\Produits\Options\IndexOptionCatalogueController;
use App\Http\Controllers\Produits\Options\StoreOptionCatalogueController;
use App\Http\Controllers\Produits\Options\StoreValeurOptionCatalogueController;
use App\Http\Controllers\Produits\Options\UpdateOptionCatalogueController;
use App\Http\Controllers\Produits\ShowProduitController;
use App\Http\Controllers\Produits\Stock\IndexStockController;
use App\Http\Controllers\Produits\Stock\OuvrirValorisationController;
use App\Http\Controllers\Produits\StoreProduitController;
use App\Http\Controllers\Produits\Types\DestroyProduitTypeController;
use App\Http\Controllers\Produits\Types\IndexProduitTypeController;
use App\Http\Controllers\Produits\Types\StoreProduitTypeController;
use App\Http\Controllers\Produits\Types\ToggleProduitTypeController;
use App\Http\Controllers\Produits\Types\UpdateProduitTypeController;
use App\Http\Controllers\Produits\UpdateProduitController;
use App\Http\Controllers\Produits\Variantes\BulkUpdateProduitVarianteController;
use App\Http\Controllers\Produits\Variantes\IndexProduitVarianteController;
use App\Http\Controllers\Produits\Variantes\UpdateProduitVarianteController;
use App\Http\Controllers\PropositionVehiculeController;
use App\Http\Controllers\ProprietaireController;
use App\Http\Controllers\Proprietaires\EntreprisesCorrespondantesController;
use App\Http\Controllers\Rapports\ExportRapportActiviteController;
use App\Http\Controllers\Rapports\ExportRapportAgencesController;
use App\Http\Controllers\Rapports\IndexMaSituationController;
use App\Http\Controllers\Rapports\IndexRapportActiviteController;
use App\Http\Controllers\Rapports\IndexRapportAgencesController;
use App\Http\Controllers\ReceptionValidationAdminController;
use App\Http\Controllers\Rh\Absences\AnnulerAbsenceController;
use App\Http\Controllers\Rh\Absences\HistoriqueAbsenceController;
use App\Http\Controllers\Rh\Absences\IndexAbsenceController;
use App\Http\Controllers\Rh\Absences\JustificatifAbsenceController;
use App\Http\Controllers\Rh\Absences\ShowAbsenceController;
use App\Http\Controllers\Rh\Absences\StoreAbsenceController;
use App\Http\Controllers\Rh\Absences\UpdateAbsenceController;
use App\Http\Controllers\Rh\AffectationRemunerationController;
use App\Http\Controllers\Rh\Contrats\CreateContratController;
use App\Http\Controllers\Rh\Contrats\DestroyContratController;
use App\Http\Controllers\Rh\Contrats\EditContratController;
use App\Http\Controllers\Rh\Contrats\EnregistrerSignatureContratController;
use App\Http\Controllers\Rh\Contrats\GenererDocumentContratController;
use App\Http\Controllers\Rh\Contrats\IndexContratController;
use App\Http\Controllers\Rh\Contrats\ShowDocumentContratController;
use App\Http\Controllers\Rh\Contrats\StoreContratController;
use App\Http\Controllers\Rh\Contrats\TelechargerContratController;
use App\Http\Controllers\Rh\Contrats\TelechargerDocumentContratController;
use App\Http\Controllers\Rh\Contrats\UpdateContratController;
use App\Http\Controllers\Rh\Employes\AnnulerDepartEmployeController;
use App\Http\Controllers\Rh\Employes\CreateEmployeController;
use App\Http\Controllers\Rh\Employes\DesignerPdgController;
use App\Http\Controllers\Rh\Employes\DestroyEmployeController;
use App\Http\Controllers\Rh\Employes\EditEmployeController;
use App\Http\Controllers\Rh\Employes\EnregistrerDepartEmployeController;
use App\Http\Controllers\Rh\Employes\IndexEmployeController;
use App\Http\Controllers\Rh\Employes\RechercherContactUrgenceController;
use App\Http\Controllers\Rh\Employes\RechercherTelephoneEmployeController;
use App\Http\Controllers\Rh\Employes\ShowEmployeController;
use App\Http\Controllers\Rh\Employes\StoreEmployeController;
use App\Http\Controllers\Rh\Employes\TransfererSiteEmployeController;
use App\Http\Controllers\Rh\Employes\UpdateEmployeController;
use App\Http\Controllers\Rh\Fonctions\IndexFonctionRhController;
use App\Http\Controllers\Rh\Fonctions\StoreFonctionRhController;
use App\Http\Controllers\Rh\Fonctions\ToggleFonctionRhController;
use App\Http\Controllers\Rh\Fonctions\UpdateFonctionRhController;
use App\Http\Controllers\Rh\Imports\AbandonnerImportRhController;
use App\Http\Controllers\Rh\Imports\ConfirmImportRhController;
use App\Http\Controllers\Rh\Imports\CreateImportRhController;
use App\Http\Controllers\Rh\Imports\ErreursImportRhController;
use App\Http\Controllers\Rh\Imports\ExporterDossiersRhController;
use App\Http\Controllers\Rh\Imports\IndexImportRhController;
use App\Http\Controllers\Rh\Imports\ShowImportRhController;
use App\Http\Controllers\Rh\Imports\StoreImportRhController;
use App\Http\Controllers\Rh\ModelesContrat\ChangerStatutModeleContratController;
use App\Http\Controllers\Rh\ModelesContrat\EditModeleContratController;
use App\Http\Controllers\Rh\ModelesContrat\IndexModeleContratController;
use App\Http\Controllers\Rh\ModelesContrat\UpdateModeleContratController;
use App\Http\Controllers\Rh\MotifsAbsence\IndexMotifAbsenceController;
use App\Http\Controllers\Rh\MotifsAbsence\StoreMotifAbsenceController;
use App\Http\Controllers\Rh\MotifsAbsence\ToggleMotifAbsenceController;
use App\Http\Controllers\Rh\MotifsAbsence\UpdateMotifAbsenceController;
use App\Http\Controllers\Rh\Paie\IndexSoldesRetenuesController;
use App\Http\Controllers\Rh\SaisieRemunerationController;
use App\Http\Controllers\Rh\Services\IndexServiceRhController;
use App\Http\Controllers\Rh\Services\StoreServiceRhController;
use App\Http\Controllers\Rh\Services\ToggleServiceRhController;
use App\Http\Controllers\Rh\Services\UpdateServiceRhController;
use App\Http\Controllers\Rh\TransmissionPaieController;
use App\Http\Controllers\Rh\TypesRemuneration\ChangerStatutTypeRemunerationController;
use App\Http\Controllers\Rh\TypesRemuneration\DestroyTypeRemunerationController;
use App\Http\Controllers\Rh\TypesRemuneration\HistoriqueTypeRemunerationController;
use App\Http\Controllers\Rh\TypesRemuneration\IndexTypeRemunerationController;
use App\Http\Controllers\Rh\TypesRemuneration\StoreTypeRemunerationController;
use App\Http\Controllers\Rh\TypesRemuneration\UpdateTypeRemunerationController;
use App\Http\Controllers\Role\CreateRoleController;
use App\Http\Controllers\Role\DestroyRoleController;
use App\Http\Controllers\Role\EditRoleController;
use App\Http\Controllers\Role\IndexRoleController;
use App\Http\Controllers\Role\StoreRoleController;
use App\Http\Controllers\Role\UpdateRoleController;
use App\Http\Controllers\SavedFilters\DestroySavedFilterController;
use App\Http\Controllers\SavedFilters\IndexSavedFilterController;
use App\Http\Controllers\SavedFilters\SetDefaultSavedFilterController;
use App\Http\Controllers\SavedFilters\StoreSavedFilterController;
use App\Http\Controllers\SavedFilters\UpdateSavedFilterController;
use App\Http\Controllers\ScanLivraisonController;
use App\Http\Controllers\ScanProduitController;
use App\Http\Controllers\ScanUserController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Sites\CreateSiteController;
use App\Http\Controllers\Sites\DestroySiteController;
use App\Http\Controllers\Sites\EditSiteController;
use App\Http\Controllers\Sites\Import\AnalyserSiteImportController;
use App\Http\Controllers\Sites\Import\ConfirmerSiteImportController;
use App\Http\Controllers\Sites\Import\ModeleSiteImportController;
use App\Http\Controllers\Sites\IndexSiteController;
use App\Http\Controllers\Sites\Onboarding\ShowOnboardingSiteController;
use App\Http\Controllers\Sites\Onboarding\StoreOnboardingSiteController;
use App\Http\Controllers\Sites\ShowSiteController;
use App\Http\Controllers\Sites\StoreSiteController;
use App\Http\Controllers\Sites\UpdateSiteController;
use App\Http\Controllers\Stock\Sorties\ActiverSortiesStockController;
use App\Http\Controllers\Stock\Sorties\AnnulerSortieStockController;
use App\Http\Controllers\Stock\Sorties\CreateSortieStockController;
use App\Http\Controllers\Stock\Sorties\EditSortieStockController;
use App\Http\Controllers\Stock\Sorties\IndexSortieStockController;
use App\Http\Controllers\Stock\Sorties\PdfSortieStockController;
use App\Http\Controllers\Stock\Sorties\PiecesVehiculeController;
use App\Http\Controllers\Stock\Sorties\RemettreSortieStockController;
use App\Http\Controllers\Stock\Sorties\ShowSortieStockController;
use App\Http\Controllers\Stock\Sorties\StoreRetourSortieStockController;
use App\Http\Controllers\Stock\Sorties\StoreSortieStockController;
use App\Http\Controllers\Stock\Sorties\UpdateSortieStockController;
use App\Http\Controllers\Stock\Sorties\ValiderSortieStockController;
use App\Http\Controllers\Stock\Transferts\AnnulerTransfertStockController;
use App\Http\Controllers\Stock\Transferts\CloturerTransfertStockController;
use App\Http\Controllers\Stock\Transferts\CreateTransfertStockController;
use App\Http\Controllers\Stock\Transferts\EditTransfertStockController;
use App\Http\Controllers\Stock\Transferts\ExpedierTransfertStockController;
use App\Http\Controllers\Stock\Transferts\IndexTransfertStockController;
use App\Http\Controllers\Stock\Transferts\PdfTransfertStockController;
use App\Http\Controllers\Stock\Transferts\ReceptionnerTransfertStockController;
use App\Http\Controllers\Stock\Transferts\ShowTransfertStockController;
use App\Http\Controllers\Stock\Transferts\StoreTransfertStockController;
use App\Http\Controllers\Stock\Transferts\UpdateTransfertStockController;
use App\Http\Controllers\Stock\Transferts\ValiderTransfertStockController;
use App\Http\Controllers\Testing\CommissionE2eDiagnosticController;
use App\Http\Controllers\Testing\CommissionE2eFixturesController;
use App\Http\Controllers\TransfertLogistiqueController;
use App\Http\Controllers\TransfertStatutController;
use App\Http\Controllers\TypeVehiculeController;
use App\Http\Controllers\User\CreateUserController;
use App\Http\Controllers\User\DestroyUserController;
use App\Http\Controllers\User\EditUserController;
use App\Http\Controllers\User\IndexUserController;
use App\Http\Controllers\User\RejectAccountUserController;
use App\Http\Controllers\User\ShowUserController;
use App\Http\Controllers\User\StoreUserController;
use App\Http\Controllers\User\UpdateUserController;
use App\Http\Controllers\User\ValidateAccountUserController;
use App\Http\Controllers\UserInvitation\DestroyUserInvitationController;
use App\Http\Controllers\UserInvitation\ForceDestroyUserInvitationController;
use App\Http\Controllers\UserInvitation\ResendUserInvitationController;
use App\Http\Controllers\UserInvitation\StoreUserInvitationController;
use App\Http\Controllers\VehiculeController;
use App\Http\Controllers\Vehicules\Parrain\DefinirPartParrainController;
use App\Http\Controllers\Vehicules\Parrain\DestroyParrainController;
use App\Http\Controllers\Vehicules\Parrain\PartParrainController;
use App\Http\Controllers\Vehicules\Parrain\RechercherTelephoneParrainController;
use App\Http\Controllers\Vehicules\Parrain\RepartitionsParrainController;
use App\Http\Controllers\Vehicules\Parrain\StoreParrainController;
use App\Http\Controllers\Vehicules\Parrain\UpdateParrainController;
use App\Http\Controllers\Ventes\AnnulerCommandeVenteController;
use App\Http\Controllers\Ventes\AnnulerStatutVenteController;
use App\Http\Controllers\Ventes\AvancerStatutVenteController;
use App\Http\Controllers\Ventes\CheckoutPdvController;
use App\Http\Controllers\Ventes\CheckPartageCommissionCommandeVenteController;
use App\Http\Controllers\Ventes\CheckSolvabiliteCommandeVenteController;
use App\Http\Controllers\Ventes\ConfirmerAnnulationExceptionnelleController;
use App\Http\Controllers\Ventes\ConfirmerArriveeSurplusVenteController;
use App\Http\Controllers\Ventes\CreateCommandeVenteController;
use App\Http\Controllers\Ventes\CreatePrecommandeController;
use App\Http\Controllers\Ventes\DemanderCodeAnnulationExceptionnelleController;
use App\Http\Controllers\Ventes\DestroyCommandeVenteController;
use App\Http\Controllers\Ventes\DestroyEncaissementVenteController;
use App\Http\Controllers\Ventes\EditCommandeVenteController;
use App\Http\Controllers\Ventes\EnregistrerRetourCommandeVenteController;
use App\Http\Controllers\Ventes\ExportCommandeVenteController;
use App\Http\Controllers\Ventes\IndexCommandeVenteController;
use App\Http\Controllers\Ventes\IndexFactureVenteController;
use App\Http\Controllers\Ventes\IndexPdvController;
use App\Http\Controllers\Ventes\Precommandes\AnnulationPrecommandeController;
use App\Http\Controllers\Ventes\Precommandes\LivraisonPrecommandeController;
use App\Http\Controllers\Ventes\Precommandes\ModeRemisePrecommandeController;
use App\Http\Controllers\Ventes\Precommandes\PreparationPrecommandeController;
use App\Http\Controllers\Ventes\Precommandes\RemboursementPrecommandeController;
use App\Http\Controllers\Ventes\Precommandes\RetraitPrecommandeController;
use App\Http\Controllers\Ventes\ReceptionnerRetourCommandeVenteController;
use App\Http\Controllers\Ventes\RechercherFactureAutreAgenceController;
use App\Http\Controllers\Ventes\Regularisation\ConfirmerRegularisationVenteController;
use App\Http\Controllers\Ventes\Regularisation\DemanderCodeRegularisationVenteController;
use App\Http\Controllers\Ventes\Regularisation\MarquerEcartCommissionRegulariseController;
use App\Http\Controllers\Ventes\Regularisation\RecapitulatifRegularisationVenteController;
use App\Http\Controllers\Ventes\Regularisation\RemboursementRegularisationVenteController;
use App\Http\Controllers\Ventes\RelancerCommissionsCommandeVenteController;
use App\Http\Controllers\Ventes\ShowAnnulationExceptionnelleController;
use App\Http\Controllers\Ventes\ShowCommandeVenteController;
use App\Http\Controllers\Ventes\StoreCommandeVenteController;
use App\Http\Controllers\Ventes\StoreEncaissementVenteController;
use App\Http\Controllers\Ventes\StorePrecommandeController;
use App\Http\Controllers\Ventes\TelechargerBonCommandeVenteController;
use App\Http\Controllers\Ventes\TelechargerFactureVenteController;
use App\Http\Controllers\Ventes\UpdateCommandeVenteController;
use App\Http\Controllers\Ventes\ValiderCommandeVenteController;
use App\Http\Controllers\VersementCommissionLogistiqueController;
use App\Http\Controllers\VersementController;
use App\Support\AuthRedirects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ── Inscription multi-étapes (lookup téléphone + vérification OTP) ─────────────
Route::middleware('guest')->group(function () {
    Route::post('/register/lookup', RegisterLookupController::class)
        ->name('register.lookup');
    Route::post('/register/otp/verify', RegisterOtpController::class)
        ->name('register.otp.verify');
    Route::post('/register/livreur', StoreLivreurRegistrationController::class)
        ->name('livreur.register.store');
});

// L'inscription livreur est désormais portée par elm-vitrine (Blade/Alpine,
// appelle ce back-office en server-to-server via api/public/register/*).
// On garde ce GET en simple redirection pour ne pas casser les anciens liens
// (SMS, QR codes...) qui pointaient vers fello.eau-la-maman.com/register/livreur.
// Les endpoints POST /register/lookup, /register/otp/verify et /register/livreur
// restent actifs tant qu'une dépendance externe non confirmée n'est pas écartée.
Route::get('/register/livreur', function () {
    return redirect(rtrim(config('services.vitrine.url'), '/').'/register/livreur');
})->name('livreur.register');

// ── Onboarding via lien d'invitation ─────────────────────────────────────────
Route::get('/invitations/accept/{token}', ShowAcceptInvitationController::class)
    ->name('invitations.accept')
    ->middleware('throttle:20,1');
Route::post('/invitations/accept/{token}/phone', CheckPhoneAcceptInvitationController::class)
    ->name('invitations.accept.phone')
    ->middleware('throttle:otp-send');
Route::post('/invitations/accept/{token}/otp', VerifyOtpAcceptInvitationController::class)
    ->name('invitations.accept.otp')
    ->middleware('throttle:otp-verify');
Route::post('/invitations/accept/{token}/otp/resend', ResendOtpAcceptInvitationController::class)
    ->name('invitations.accept.otp.resend')
    ->middleware('throttle:otp-send');
Route::post('/invitations/accept/{token}', AcceptAcceptInvitationController::class)
    ->name('invitations.accept.store')
    ->middleware('throttle:5,1');

// ── Assistant d'installation ──────────────────────────────────────────────────
// Public (pas de middleware 'auth') mais fortement gardé côté contrôleur — voir
// App\Support\Auth\InstallWizardGuard pour les 3 niveaux de protection (déjà installé, token, rate limit).
Route::middleware('throttle:install')->group(function () {
    Route::get('install', ShowInstallWizardController::class)->name('install.show');
    Route::post('install/token', VerifyTokenInstallWizardController::class)->name('install.token');
    Route::post('install/phone-info', ResolvePhoneInstallWizardController::class)->name('install.phone-info');
    Route::post('install', StoreInstallWizardController::class)->name('install.store');
});
// Vérification de l'email du Super Admin par code (facultatif — cf. InstallWizard\*) :
// throttle dédié email+IP, distinct de `install` (10/min/IP tout court) pour rester cohérent
// avec le anti-spam OTP déjà en place ailleurs (otp-send/otp-verify, cf. Auth\AcceptInvitation\*).
Route::post('install/email/send-code', SendEmailCodeInstallWizardController::class)
    ->name('install.email.send-code')
    ->middleware('throttle:otp-email-send');
Route::post('install/email/verify-code', VerifyEmailCodeInstallWizardController::class)
    ->name('install.email.verify-code')
    ->middleware('throttle:otp-email-verify');

Route::get('/', function (Request $request) {
    $user = $request->user();

    if (! $user) {
        return redirect()->route('login');
    }

    if (! AuthRedirects::hasKnownRole($user)) {
        // Authentifié mais sans rôle client/staff reconnu : AuthRedirects::defaultPathForUser
        // retombe sur route('home') dans ce cas, ce qui bouclerait indéfiniment sur cette
        // route depuis qu'elle ne rend plus la page marketing. On déconnecte proprement.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    return redirect(AuthRedirects::defaultPathForUser($user));
})->name('home');

Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// ── Onboarding du premier site (post-connexion) ────────────────────────────────
// Hors du groupe 'org.site.required' (par construction : c'est justement l'absence de site
// organisation qui amène ici, cf. EnsureOrganizationHasSite — l'appliquer ici créerait une
// boucle de redirection) mais toujours authentifié.
Route::middleware(['auth', 'account.active'])->prefix('onboarding')->name('onboarding.')->group(function () {
    Route::get('site', ShowOnboardingSiteController::class)->name('site.show');
    Route::post('site', StoreOnboardingSiteController::class)->name('site.store');
});

// ── Espace staff (back-office) ──────────────────────────────────────────────
Route::prefix('backoffice')->group(function () {
    // Page d'accueil du back-office (Fortify home, AuthRedirects) : jamais refusée. Stat-Ventes
    // désactivé (ADR 0071) ne masque que ses indicateurs, cf. IndexDashboardController.
    Route::get('dashboard', IndexDashboardController::class)
        ->middleware(['auth', 'account.active', 'password.not-expired', 'verified', 'staff', 'org.site.required', 'require.site'])
        ->name('dashboard');

    Route::middleware(['auth', 'account.active', 'password.not-expired', 'staff', 'org.site.required', 'require.site'])->group(function () {

        Route::get('saved-filters/{scope}', IndexSavedFilterController::class)->name('saved-filters.index');
        Route::post('saved-filters/{scope}', StoreSavedFilterController::class)->name('saved-filters.store');
        Route::put('saved-filters/{scope}/default', SetDefaultSavedFilterController::class)->name('saved-filters.default');
        Route::patch('saved-filters/{scope}/{id}', UpdateSavedFilterController::class)->name('saved-filters.update');
        Route::delete('saved-filters/{scope}/{id}', DestroySavedFilterController::class)->name('saved-filters.destroy');

        // Tableaux de bord « Stat- » : chacun exige que l'organisation l'ait activé (ADR 0071), en plus
        // du module de ses données et de la permission vérifiée par son contrôleur.

        // Tableau de bord Commissions — même droit de lecture et mêmes périmètres d'agence que les écrans commissions.
        Route::get('tableau-de-bord/commissions', IndexDashboardCommissionsController::class)
            ->middleware(['module:'.ModuleFeature::COMPTABILITE, 'tableau-de-bord:'.TableauDeBordFeature::COMMISSIONS])
            ->name('dashboard.commissions');

        // Tableau de bord Dépenses — même droit de lecture et même périmètre que la liste des dépenses.
        Route::get('tableau-de-bord/depenses', IndexDashboardDepensesController::class)
            ->middleware(['module:'.ModuleFeature::DEPENSES, 'tableau-de-bord:'.TableauDeBordFeature::DEPENSES])
            ->name('dashboard.depenses');

        // Tableau de bord Stock — même droit de lecture et même périmètre que la page Stock.
        Route::get('tableau-de-bord/stock', IndexDashboardStockController::class)
            ->middleware(['module:'.ModuleFeature::PRODUITS, 'tableau-de-bord:'.TableauDeBordFeature::STOCK])
            ->name('dashboard.stock');

        // Tableau de bord des écarts de stock — même droit de lecture que les transferts, agences de l'utilisateur.
        Route::get('tableau-de-bord/ecarts', IndexDashboardEcartsController::class)
            ->middleware(['module:'.ModuleFeature::LOGISTIQUE, 'tableau-de-bord:'.TableauDeBordFeature::ECARTS])
            ->name('dashboard.ecarts');

        // Tableau de bord RH — un bloc par liste RH consultable (Employés, Contrats, Absences, Transmission de paie, Paiement salaire), même périmètre d'agences.
        Route::get('tableau-de-bord/rh', IndexDashboardRhController::class)
            ->middleware(['module:'.ModuleFeature::RH, 'tableau-de-bord:'.TableauDeBordFeature::RH])
            ->name('dashboard.rh');

        // Tableau de bord du parc — lecture des véhicules ; chaque bloc d'activité ou de dépenses suit la permission et le module de sa source.
        Route::get('tableau-de-bord/vehicules', IndexDashboardVehiculesController::class)
            ->middleware(['module:'.ModuleFeature::VEHICULES, 'tableau-de-bord:'.TableauDeBordFeature::VEHICULES])
            ->name('dashboard.vehicules');

        // Tableau de bord Carburant & Pneus — même droit de lecture et même périmètre que la liste des dépenses.
        Route::get('tableau-de-bord/carburant-pneus', IndexDashboardCarburantPneusController::class)
            ->middleware(['module:'.ModuleFeature::DEPENSES, 'tableau-de-bord:'.TableauDeBordFeature::CARBURANT_PNEUS])
            ->name('dashboard.carburant-pneus');

        // Rapports (docs/rapports.md) — permission et périmètre vérifiés par RapportPerimetreResolver.
        Route::get('ma-situation', IndexMaSituationController::class)->name('ma-situation');
        Route::get('ma-situation/export', ExportRapportActiviteController::class)->name('ma-situation.export');
        Route::get('rapports/activite', IndexRapportActiviteController::class)->name('rapports.activite');
        Route::get('rapports/activite/export', ExportRapportActiviteController::class)->name('rapports.activite.export');
        Route::get('rapports/agences', IndexRapportAgencesController::class)->name('rapports.agences');
        Route::get('rapports/agences/export', ExportRapportAgencesController::class)->name('rapports.agences.export');

        // Messages de contact
        Route::get('contact-messages/unread-count', UnreadCountContactController::class)->name('contact-messages.unread-count');
        Route::patch('contact-messages/{contactMessage}/read', MarkReadContactController::class)->name('contact-messages.read');

        // Clients
        // Déclarée avant Route::resource() : sinon "verifier-telephone" serait interprété comme
        // le paramètre {client} de la route GET clients/{client} (show), même raison que
        // categories/options avant produits/{produit} plus bas dans ce fichier.
        Route::get('clients/verifier-telephone', VerifierTelephoneClientController::class)
            ->name('clients.verifier-telephone');
        Route::get('clients', IndexClientController::class)->name('clients.index');
        // Lot 7b (ADR 0060) : recherche des entreprises d'un client professionnel, avant {client}.
        Route::get('clients/entreprises-correspondantes', EntreprisesCorrespondantesController::class)
            ->defaults('fonction', 'client')
            ->name('clients.entreprises-correspondantes');
        Route::get('clients/create', CreateClientController::class)->name('clients.create');
        Route::post('clients', StoreClientController::class)->name('clients.store');
        Route::get('clients/{client}', ShowClientController::class)->name('clients.show');
        Route::get('clients/{client}/edit', EditClientController::class)->name('clients.edit');
        Route::match(['put', 'patch'], 'clients/{client}', UpdateClientController::class)->name('clients.update');
        Route::delete('clients/{client}', DestroyClientController::class)->name('clients.destroy');
        Route::patch('clients/{client}/cashback', UpdateCashbackClientController::class)
            ->name('clients.cashback.update');
        // ADR 0066 : qualification commerciale d'un client créé à l'inscription.
        Route::post('clients/{client}/qualification', QualifierClientController::class)
            ->name('clients.qualification');
        Route::patch('clients/{client}/derogation-impayes', UpdateDerogationClientController::class)
            ->name('clients.derogation-impayes.update');
        // Tarifs Grossiste — propres à ce client (cf. CategorieTarifGrossisteController), jamais
        // une page d'administration globale.
        Route::get('clients/{client}/tarifs-grossiste', ShowTarifsGrossisteClientController::class)
            ->name('clients.tarifs-grossiste.show');
        Route::put('clients/{client}/tarifs-grossiste', UpdateTarifsGrossisteClientController::class)
            ->name('clients.tarifs-grossiste.update');
        // Véhicules partenaire (Client::type = PARTENAIRE) — hors flotte gérée, cf. ClientVehicle.
        Route::post('clients/{client}/vehicules', StoreVehiculeClientController::class)
            ->name('clients.vehicules.store');
        Route::put('clients/{client}/vehicules/{vehicule}', UpdateVehiculeClientController::class)
            ->name('clients.vehicules.update');
        Route::delete('clients/{client}/vehicules/{vehicule}', DestroyVehiculeClientController::class)
            ->name('clients.vehicules.destroy');

        // Référentiel Contacts (ADR 0060, lot 2) — lecture seule. Permission et visibilité
        // (organisation, fonctions lisibles, périmètre d'agences des parrains) vérifiées par les
        // contrôleurs.
        Route::get('contacts/personnes', IndexPersonneController::class)->name('contacts.personnes.index');
        // withTrashed : une fiche absorbée par une fusion (lot 9b) redirige vers la fiche conservée.
        Route::get('contacts/personnes/{personne}', ShowPersonneController::class)->withTrashed()->name('contacts.personnes.show');
        Route::get('contacts/entreprises', IndexEntrepriseController::class)->name('contacts.entreprises.index');
        Route::get('contacts/entreprises/{entreprise}', ShowEntrepriseController::class)->withTrashed()->name('contacts.entreprises.show');

        // Lot 3 — création « téléphone d'abord » et ajout explicite d'une fonction (ADR 0060).
        // contacts.create + permission et module de la fonction ; visibilité vérifiée par les contrôleurs.
        Route::get('contacts/nouveau', CreateContactController::class)->name('contacts.create');
        Route::get('contacts/recherche-telephone', RechercheTelephoneContactController::class)->name('contacts.recherche-telephone');
        Route::post('contacts/personnes', StorePersonneController::class)->name('contacts.personnes.store');
        Route::post('contacts/entreprises', StoreEntrepriseController::class)->name('contacts.entreprises.store');
        Route::post('contacts/personnes/{personne}/fonctions', StoreFonctionPersonneController::class)->name('contacts.personnes.fonctions.store');
        Route::post('contacts/entreprises/{entreprise}/fonctions', StoreFonctionEntrepriseController::class)->name('contacts.entreprises.fonctions.store');

        // Lot 4 — interlocuteurs d'une entreprise (ADR 0060). contacts.gerer_interlocuteurs ; entreprise
        // visible vérifiée par les contrôleurs ; scopeBindings : un interlocuteur d'une autre entreprise répond 404.
        Route::scopeBindings()->prefix('contacts/entreprises/{entreprise}/interlocuteurs')->name('contacts.entreprises.interlocuteurs.')->group(function () {
            Route::get('recherche-telephone', RechercheTelephoneInterlocuteurController::class)->name('recherche-telephone');
            Route::post('/', StoreInterlocuteurController::class)->name('store');
            Route::patch('{interlocuteur}', UpdateInterlocuteurController::class)->name('update');
            Route::post('{interlocuteur}/principal', DefinirPrincipalInterlocuteurController::class)->name('principal');
            Route::post('{interlocuteur}/desactiver', DesactiverInterlocuteurController::class)->name('desactiver');
            Route::post('{interlocuteur}/reactiver', ReactiverInterlocuteurController::class)->name('reactiver');
            // COMPTE-006 : consultation des commissions de l'entreprise (rattachements-comptes.gerer).
            Route::post('{interlocuteur}/acces-commissions', AccesCommissionsInterlocuteurController::class)->name('acces-commissions');
        });

        // Lot 6a — catégories de contacts (ADR 0060). Écran : contacts.gerer_categories ;
        // attribution des catégories libres : contacts.update et fiche visible (contrôleurs).
        Route::get('contacts/categories', IndexCategoriesController::class)->name('contacts.categories.index');
        Route::post('contacts/categories/sous-categories', StoreSousCategorieController::class)->name('contacts.categories.sous-categories.store');
        Route::patch('contacts/categories/sous-categories/{sousCategorie}', UpdateSousCategorieController::class)->name('contacts.categories.sous-categories.update');
        Route::post('contacts/categories/libres', StoreCategorieLibreController::class)->name('contacts.categories.libres.store');
        Route::patch('contacts/categories/libres/{categorieLibre}', UpdateCategorieLibreController::class)->name('contacts.categories.libres.update');
        Route::post('contacts/categories/ordre', OrdonnerCategoriesController::class)->name('contacts.categories.ordre');
        // Lot 7a — identité d'une fiche (contacts.update, fiche visible vérifiée par les contrôleurs).
        Route::patch('contacts/personnes/{personne}', UpdatePersonneController::class)->name('contacts.personnes.update');
        Route::patch('contacts/entreprises/{entreprise}', UpdateEntrepriseController::class)->name('contacts.entreprises.update');
        Route::put('contacts/personnes/{personne}/categories', AttribuerCategoriesPersonneController::class)->name('contacts.personnes.categories.update');
        Route::put('contacts/entreprises/{entreprise}/categories', AttribuerCategoriesEntrepriseController::class)->name('contacts.entreprises.categories.update');
        // Lot 9b — fusion manuelle (contacts.fusionner) : écran et simulation, confirmation,
        // historique et annulation. Organisation, visibilité et blocages vérifiés par FusionContacts.
        Route::get('contacts/fusion/{type}/{fiche}', CreateFusionController::class)
            ->whereIn('type', ['personne', 'entreprise'])->name('contacts.fusion.create');
        Route::post('contacts/fusions', StoreFusionController::class)->name('contacts.fusions.store');
        Route::get('contacts/fusions', IndexFusionController::class)->name('contacts.fusions.index');
        Route::get('contacts/fusions/{fusion}', ShowFusionController::class)->name('contacts.fusions.show');
        Route::post('contacts/fusions/{fusion}/annulation', AnnulerFusionController::class)->name('contacts.fusions.annuler');

        // ── Module : PDV ──────────────────────────────────────────────────────────
        // Module a part de Ventes : plusieurs variantes de PDV sont prevues, chacune
        // devant pouvoir etre activee/desactivee independamment des Ventes.
        Route::middleware('module:'.ModuleFeature::PDV)->group(function () {
            Route::get('pdv', IndexPdvController::class)->name('pdv.index');
            Route::post('pdv/checkout', CheckoutPdvController::class)->name('pdv.checkout');
        });

        // ── Module : Ventes ───────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::VENTES)->group(function () {
            Route::get('ventes/check-solvabilite', CheckSolvabiliteCommandeVenteController::class)->name('ventes.check-solvabilite');
            Route::get('ventes/check-partage-commission', CheckPartageCommissionCommandeVenteController::class)->name('ventes.check-partage-commission');
            Route::get('ventes', IndexCommandeVenteController::class)->name('ventes.index');
            Route::get('ventes/create', CreateCommandeVenteController::class)->name('ventes.create');
            // Avant ventes/{vente} : un segment statique doit toujours être déclaré avant la route
            // paramétrée correspondante, sous peine d'être capturé par {vente} (cf. show()).
            Route::get('ventes/export', ExportCommandeVenteController::class)->name('ventes.export');
            Route::post('ventes', StoreCommandeVenteController::class)->name('ventes.store');
            Route::get('ventes/{vente}', ShowCommandeVenteController::class)->name('ventes.show');
            Route::get('ventes/{vente}/edit', EditCommandeVenteController::class)->name('ventes.edit');
            Route::match(['put', 'patch'], 'ventes/{vente}', UpdateCommandeVenteController::class)->name('ventes.update');
            Route::delete('ventes/{vente}', DestroyCommandeVenteController::class)->name('ventes.destroy');
            // Même liste que ventes.index, filtrée sur nature_operation=distribution_client côté
            // contrôleur (déterminé par le nom de route, jamais un paramètre client) — la création
            // reste sur ventes.create/ventes.store, avec le choix de nature sur le formulaire.
            Route::get('distributions', IndexCommandeVenteController::class)->name('distributions.index');
            // Même contrôleur d'export que ventes.export — cf. sa docblock.
            Route::get('distributions/export', ExportCommandeVenteController::class)->name('distributions.export');
            // Même contrôleur/données que ventes.show — seul le composant Inertia rendu diffère
            // (Distributions/Show au lieu de Ventes/Show), choisi côté contrôleur selon
            // nature_operation, jamais par ce nom de route lui-même. Le paramètre {vente} doit
            // rester identique à celui de ventes.show : show(CommandeVente $vente) résout le
            // binding implicite par nom de paramètre, pas par position.
            Route::get('distributions/{vente}', ShowCommandeVenteController::class)->name('distributions.show');
            // Précommandes (ADR 0019) : liste = même contrôleur que ventes.index, filtrée sur
            // est_precommande par nom de route ; création sur ses propres routes, jamais via un
            // sélecteur du formulaire de vente (deux points d'entrée distincts).
            Route::get('precommandes', IndexCommandeVenteController::class)->name('precommandes.index');
            Route::get('precommandes/create', CreatePrecommandeController::class)->name('precommandes.create');
            Route::post('precommandes', StorePrecommandeController::class)->name('precommandes.store');
            // Cycle de vie d'une précommande (ADR 0019, lot 2).
            Route::post('ventes/{commande_vente}/precommande/preparation/lancer', [PreparationPrecommandeController::class, 'lancer'])->name('precommandes.preparation.lancer');
            Route::post('ventes/{commande_vente}/precommande/preparation/valider', [PreparationPrecommandeController::class, 'valider'])->name('precommandes.preparation.valider');
            Route::post('ventes/{commande_vente}/precommande/retrait', RetraitPrecommandeController::class)->name('precommandes.retrait');
            Route::post('ventes/{commande_vente}/precommande/mode-remise', ModeRemisePrecommandeController::class)->name('precommandes.mode_remise');
            Route::post('ventes/{commande_vente}/precommande/livraison/confirmer', LivraisonPrecommandeController::class)->name('precommandes.livraison.confirmer');
            Route::post('ventes/{commande_vente}/precommande/remboursement', RemboursementPrecommandeController::class)->name('precommandes.remboursement');
            Route::post('ventes/{commande_vente}/precommande/annulation/code', [AnnulationPrecommandeController::class, 'demanderCode'])->middleware('throttle:10,1')->name('precommandes.annulation.code');
            Route::post('ventes/{commande_vente}/precommande/annulation', AnnulationPrecommandeController::class)->middleware('throttle:10,1')->name('precommandes.annulation');
            Route::patch('ventes/{commande_vente}/valider', ValiderCommandeVenteController::class)->name('ventes.valider');
            Route::patch('ventes/{commande_vente}/annuler', AnnulerCommandeVenteController::class)->name('ventes.annuler');
            Route::post('ventes/{commande_vente}/statut/avancer', AvancerStatutVenteController::class)->name('ventes.statut.avancer');
            Route::post('ventes/{commande_vente}/statut/annuler', AnnulerStatutVenteController::class)->name('ventes.statut.annuler');
            Route::post('ventes/{commande_vente}/retour', EnregistrerRetourCommandeVenteController::class)->name('ventes.retour.store');
            // Réception à l'agence d'un retour de livraison déclaré (ADR 0082).
            Route::post('ventes/{commande_vente}/retours/{retour}/reception', ReceptionnerRetourCommandeVenteController::class)->name('ventes.retours.reception.store');
            // Surplus refusé par le client à la réception : arrivée au site (ADR 0081, révision du 20/12/2026).
            Route::post('ventes/{commande_vente}/surplus/{regularisation}/arrivee', ConfirmerArriveeSurplusVenteController::class)->name('ventes.surplus.arrivee.store');
            Route::get('ventes/{commande_vente}/annulation-exceptionnelle', ShowAnnulationExceptionnelleController::class)->name('ventes.annulation-exceptionnelle.show');
            Route::post('ventes/{commande_vente}/annulation-exceptionnelle/code', DemanderCodeAnnulationExceptionnelleController::class)->middleware('throttle:10,1')->name('ventes.annulation-exceptionnelle.code');
            Route::post('ventes/{commande_vente}/annulation-exceptionnelle', ConfirmerAnnulationExceptionnelleController::class)->middleware('throttle:10,1')->name('ventes.annulation-exceptionnelle.confirmer');
            // Régularisation après encaissement (ADR 0043).
            Route::post('ventes/{commande_vente}/regularisation/recapitulatif', RecapitulatifRegularisationVenteController::class)->name('ventes.regularisation.recapitulatif');
            Route::post('ventes/{commande_vente}/regularisation/code', DemanderCodeRegularisationVenteController::class)->middleware('throttle:10,1')->name('ventes.regularisation.code');
            Route::post('ventes/{commande_vente}/regularisation', ConfirmerRegularisationVenteController::class)->middleware('throttle:10,1')->name('ventes.regularisation.confirmer');
            Route::post('ventes/{commande_vente}/regularisation/remboursement', RemboursementRegularisationVenteController::class)->name('ventes.regularisation.remboursement');
            Route::post('ventes/{commande_vente}/regularisation/ecarts/{ecart}/regularise', MarquerEcartCommissionRegulariseController::class)->name('ventes.regularisation.ecarts.regularise');
            Route::post('ventes/{commande_vente}/commissions/relancer', RelancerCommissionsCommandeVenteController::class)->name('ventes.commissions.relancer');
            Route::get('ventes/{commande_vente}/pdf', TelechargerBonCommandeVenteController::class)->name('ventes.pdf');
            Route::get('factures', IndexFactureVenteController::class)->name('factures.index');
            // Encaisser dans son agence une commande d'une autre agence (ADR 0012) : recherche par
            // référence exacte, lecture seule — l'encaissement passe par encaissements.store.
            Route::get('factures/autre-agence', RechercherFactureAutreAgenceController::class)->name('factures.autre-agence');
            Route::get('factures/{facture_vente}/pdf', TelechargerFactureVenteController::class)->name('factures.pdf');

            // Encaissements factures
            Route::post('factures/{facture_vente}/encaissements', StoreEncaissementVenteController::class)->name('encaissements.store');
            Route::delete('encaissements/{encaissement_vente}', DestroyEncaissementVenteController::class)->name('encaissements.destroy');
        });

        // ── Module : Achats ───────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::ACHATS)->group(function () {
            // Bons de commande fournisseurs (ADR 0021) : création directe « à valider », validation
            // par plafond du rôle, réceptions multiples.
            // Factures fournisseurs (ADR 0022) — AVANT `achats/{achat}`, dont le joker capturerait
            // `achats/factures`.
            Route::get('achats/factures', IndexFactureFournisseurController::class)->name('achats.factures.index');
            Route::get('achats/factures/create', CreateFactureFournisseurController::class)->name('achats.factures.create');
            Route::post('achats/factures', StoreFactureFournisseurController::class)->name('achats.factures.store');
            Route::get('achats/factures/{facture}', ShowFactureFournisseurController::class)->name('achats.factures.show');
            Route::get('achats/factures/{facture}/edit', EditFactureFournisseurController::class)->name('achats.factures.edit');
            Route::put('achats/factures/{facture}', UpdateFactureFournisseurController::class)->name('achats.factures.update');
            Route::get('achats/factures/{facture}/pdf', PdfFactureFournisseurController::class)->name('achats.factures.pdf');
            Route::patch('achats/factures/{facture}/valider', ValiderFactureFournisseurController::class)->name('achats.factures.valider');
            Route::patch('achats/factures/{facture}/annuler', AnnulerFactureFournisseurController::class)->name('achats.factures.annuler');
            Route::post('achats/factures/{facture}/comptabiliser', ComptabiliserFactureFournisseurController::class)->name('achats.factures.comptabiliser');
            Route::post('achats/factures/{facture}/paiements', StorePaiementFournisseurController::class)->name('achats.factures.paiements.store');

            Route::get('achats', IndexCommandeAchatController::class)->name('achats.index');
            Route::get('achats/create', CreateCommandeAchatController::class)->name('achats.create');
            Route::post('achats', StoreCommandeAchatController::class)->name('achats.store');
            Route::get('achats/{achat}', ShowCommandeAchatController::class)->name('achats.show');
            Route::get('achats/{achat}/edit', EditCommandeAchatController::class)->name('achats.edit');
            Route::put('achats/{achat}', UpdateCommandeAchatController::class)->name('achats.update');
            Route::delete('achats/{achat}', DestroyCommandeAchatController::class)->name('achats.destroy');
            Route::patch('achats/{achat}/valider', ValiderCommandeAchatController::class)->name('achats.valider');
            Route::patch('achats/{achat}/annuler', AnnulerCommandeAchatController::class)->name('achats.annuler');
            Route::patch('achats/{achat}/cloturer', CloturerCommandeAchatController::class)->name('achats.cloturer');
            Route::get('achats/{achat}/pdf', PdfCommandeAchatController::class)->name('achats.pdf');
            Route::post('achats/{achat}/receptions', StoreReceptionAchatController::class)->name('achats.receptions.store');

            // Logistique → Réceptions fournisseurs. Rattaché au module Achats (utilisable sans le
            // module Logistique) et déclaré AVANT le groupe Logistique : son joker
            // `logistique/{transfert_logistique}` capturerait sinon cette URL.
            Route::get('logistique/receptions-fournisseurs', IndexReceptionAchatController::class)->name('logistique.receptions-fournisseurs.index');

            // Fournisseurs — entité séparée de Prestataire, rattachée au contexte Achats.
            Route::resource('fournisseurs', FournisseurController::class);
        });

        // ── Module : Packings ─────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::PACKINGS)->group(function () {
            Route::resource('packings', PackingController::class);
            Route::patch('packings/{packing}/annuler', [PackingController::class, 'annuler'])->name('packings.annuler');
            Route::post('packings/{packing}/versements', [VersementController::class, 'store'])->name('packings.versements.store');
            Route::delete('packings/{packing}/versements/{versement}', [VersementController::class, 'destroy'])->name('packings.versements.destroy');
        });

        // ── Module : Prestataires ─────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::PRESTATAIRES)->group(function () {
            Route::resource('prestataires', PrestataireController::class);
        });

        // ── Module : Véhicules ────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::VEHICULES)->group(function () {
            // Propositions : doit être avant Route::resource('vehicules') pour éviter que
            // vehicules/{vehicule} intercepte /vehicules/propositions en priorité.
            Route::prefix('vehicules/propositions')->name('propositions-vehicules.')->group(function () {
                Route::get('/', [PropositionVehiculeController::class, 'index'])->name('index');
                Route::get('/{propositionVehicule}', [PropositionVehiculeController::class, 'show'])->name('show');
                Route::patch('/{propositionVehicule}/prendre-en-charge', [PropositionVehiculeController::class, 'priseEnCharge'])->name('prendre-en-charge');
                Route::patch('/{propositionVehicule}/demander-complement', [PropositionVehiculeController::class, 'demanderComplement'])->name('demander-complement');
                Route::patch('/{propositionVehicule}/rejeter', [PropositionVehiculeController::class, 'rejeter'])->name('rejeter');
                Route::post('/{propositionVehicule}/valider', [PropositionVehiculeController::class, 'valider'])->name('valider');
            });

            // Import de mise à jour en masse (site, capacités, usages) — doit être avant
            // Route::resource('vehicules') pour la même raison que "propositions" ci-dessus :
            // sinon vehicules/{vehicule} intercepterait vehicules/imports-maj, vehicules/export
            // et vehicules/export-maj. Entièrement séparé de l'import flotte (création) —
            // cf. ImportVehiculesMajController.
            Route::prefix('vehicules/imports-maj')->name('vehicules.imports-maj.')->group(function () {
                Route::get('/', [ImportVehiculesMajController::class, 'index'])->name('index');
                Route::get('/nouveau', [ImportVehiculesMajController::class, 'create'])->name('create');
                Route::post('/', [ImportVehiculesMajController::class, 'store'])->name('store');
                Route::get('/{importVehiculesMaj}', [ImportVehiculesMajController::class, 'show'])->name('show');
                Route::post('/{importVehiculesMaj}/confirmer', [ImportVehiculesMajController::class, 'confirm'])->name('confirm');
                Route::post('/{importVehiculesMaj}/relancer', [ImportVehiculesMajController::class, 'retry'])->name('retry');
            });
            Route::get('vehicules/export', [VehiculeController::class, 'export'])->name('vehicules.export');
            Route::get('vehicules/export-maj', [VehiculeController::class, 'exportMaj'])->name('vehicules.export-maj');

            Route::resource('type-vehicules', TypeVehiculeController::class)->except(['show']);
            Route::resource('vehicules', VehiculeController::class);
            Route::patch('vehicules/{vehicule}/derogation-impayes', [VehiculeController::class, 'updateDerogation'])->name('vehicules.derogation-impayes.update');
            Route::post('vehicules/{vehicule}/frais', [VehiculeController::class, 'storeFrais'])->name('vehicules.frais.store');
            Route::patch('vehicules/{vehicule}/frais/{frais}', [VehiculeController::class, 'updateFrais'])->name('vehicules.frais.update');
            Route::delete('vehicules/{vehicule}/frais/{frais}', [VehiculeController::class, 'destroyFrais'])->name('vehicules.frais.destroy');
            // Parrainage (phase 1, cf. docs/parrainage-vehicule.md) : protégé par les mêmes
            // permissions que le véhicule (vehicules.update), pas de permission dédiée.
            Route::get('vehicules/{vehicule}/parrain/rechercher', RechercherTelephoneParrainController::class)->name('vehicules.parrain.rechercher');
            Route::get('vehicules/{vehicule}/parrain/repartitions', RepartitionsParrainController::class)->name('vehicules.parrain.repartitions');
            Route::get('vehicules/{vehicule}/parrain/part', PartParrainController::class)->name('vehicules.parrain.part');
            Route::put('vehicules/{vehicule}/parrain/part', DefinirPartParrainController::class)->name('vehicules.parrain.part.update');
            Route::post('vehicules/{vehicule}/parrain', StoreParrainController::class)->name('vehicules.parrain.store');
            Route::put('vehicules/{vehicule}/parrain', UpdateParrainController::class)->name('vehicules.parrain.update');
            Route::delete('vehicules/{vehicule}/parrain', DestroyParrainController::class)->name('vehicules.parrain.destroy');
            // Liste et fiche des parrains, compte rattaché (ADR 0050) : un parrain se crée depuis son véhicule.
            Route::get('parrains', [ParrainController::class, 'index'])->name('parrains.index');
            Route::get('parrains/{parrain}', [ParrainController::class, 'show'])->name('parrains.show');
            Route::get('parrains/{parrain}/compte/candidat', [CompteParrainController::class, 'candidat'])->name('parrains.compte.candidat');
            Route::post('parrains/{parrain}/compte', [CompteParrainController::class, 'store'])->name('parrains.compte.store');
            Route::delete('parrains/{parrain}/compte', [CompteParrainController::class, 'destroy'])->name('parrains.compte.destroy');
            // Lot 5 du référentiel Contacts (ADR 0060) : déclarée avant la ressource (joker {proprietaire}).
            Route::get('proprietaires/entreprises-correspondantes', EntreprisesCorrespondantesController::class)
                ->defaults('fonction', 'proprietaire')
                ->name('proprietaires.entreprises-correspondantes');
            Route::resource('proprietaires', ProprietaireController::class);
            Route::post('proprietaires/{proprietaire}/definir-interne', [ProprietaireController::class, 'definirInterne'])
                ->name('proprietaires.definir-interne');

            // Pièces d'identité (propriétaires uniquement pour le moment)
            Route::post('proprietaires/{proprietaire}/pieces-identite', [PieceIdentiteController::class, 'store'])
                ->name('pieces-identite.store');
            Route::put('pieces-identite/{pieceIdentite}', [PieceIdentiteController::class, 'update'])
                ->name('pieces-identite.update');
            Route::get('pieces-identite/{pieceIdentite}/fichiers/{face}', [PieceIdentiteController::class, 'showFile'])
                ->name('pieces-identite.fichier');
            Route::post('pieces-identite/{pieceIdentite}/valider', [PieceIdentiteController::class, 'valider'])
                ->name('pieces-identite.valider');
            Route::post('pieces-identite/{pieceIdentite}/rejeter', [PieceIdentiteController::class, 'rejeter'])
                ->name('pieces-identite.rejeter');
            Route::delete('pieces-identite/{pieceIdentite}', [PieceIdentiteController::class, 'destroy'])
                ->name('pieces-identite.destroy');

            // Livreurs : affectation gérée depuis les Équipes ; identité modifiable depuis la fiche
            Route::get('livreurs', [LivreurController::class, 'index'])->name('livreurs.index');
            Route::post('livreurs', [LivreurController::class, 'store'])->name('livreurs.store');
            Route::put('livreurs/{livreur}', UpdateLivreurController::class)->name('livreurs.update');
            Route::patch('livreurs/{livreur}/toggle', [LivreurController::class, 'toggle'])->name('livreurs.toggle');
            Route::patch('livreurs/{livreur}/approuver', [LivreurController::class, 'approuver'])->name('livreurs.approuver');
            Route::patch('livreurs/{livreur}/desactiver', [LivreurController::class, 'desactiver'])->name('livreurs.desactiver');
            Route::delete('livreurs/{livreur}', [LivreurController::class, 'destroy'])->name('livreurs.destroy');

            // Déclarée avant le resource() : sinon "verifier-telephone" est capturé par
            // equipes-livraison/{equipes_livraison} (route "show") et tente une résolution
            // de modèle avec cette chaîne comme identifiant.
            Route::get('equipes-livraison/verifier-telephone', [EquipeLivraisonController::class, 'verifierTelephone'])
                ->name('equipes-livraison.verifier-telephone');

            // Transfert de véhicule d'un livreur (changement d'équipe) — déclarées avant le
            // resource() pour la même raison que verifier-telephone ci-dessus.
            Route::get('equipes-livraison/transfert-livreur/{livreur}', [EquipeLivraisonController::class, 'transfertDonnees'])
                ->name('equipes-livraison.transfert.donnees');
            Route::get('equipes-livraison/transfert-livreur/{livreur}/vehicule/{vehicule}', [EquipeLivraisonController::class, 'transfertDonneesArrivee'])
                ->name('equipes-livraison.transfert.donnees-arrivee');
            Route::post('equipes-livraison/transfert-livreur/{livreur}', [EquipeLivraisonController::class, 'transferer'])
                ->name('equipes-livraison.transfert.store');

            Route::resource('equipes-livraison', EquipeLivraisonController::class)
                ->only(['index', 'store', 'show', 'update', 'destroy']);
        });

        // ── Module : Produits ─────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::PRODUITS)->group(function () {
            Route::get('produits/stock', IndexStockController::class)->name('produits.stock.index');

            // Déclarées avant produits/{produit} par lisibilité (ULID ne collisionne jamais
            // avec le littéral "categories", mais garde l'ordre explicite).
            Route::get('produits/categories', IndexCategorieController::class)->name('produits.categories.index');
            Route::post('produits/categories', StoreCategorieController::class)->name('produits.categories.store');
            Route::put('produits/categories/{categorie}', UpdateCategorieController::class)->name('produits.categories.update');
            // Aperçu de l'effet d'un changement de réglage ou de parent (ADR 0079, STK-014).
            Route::get('produits/categories/{categorie}/apercu-sorties', ApercuSortiesCategorieController::class)->name('produits.categories.apercu-sorties');
            Route::patch('produits/categories/{categorie}/toggle', ToggleCategorieController::class)->name('produits.categories.toggle');
            Route::delete('produits/categories/{categorie}', DestroyCategorieController::class)->name('produits.categories.destroy');

            // Catalogue d'options réutilisables — indépendant des options réellement portées
            // par chaque produit (cf. ProduitOption), déclarées avant produits/{produit} pour
            // la même raison de lisibilité que categories ci-dessus.
            Route::get('produits/options', IndexOptionCatalogueController::class)->name('produits.options.index');
            Route::post('produits/options', StoreOptionCatalogueController::class)->name('produits.options.store');
            Route::put('produits/options/{option}', UpdateOptionCatalogueController::class)->name('produits.options.update');
            Route::delete('produits/options/{option}', DestroyOptionCatalogueController::class)->name('produits.options.destroy');
            Route::post('produits/options/{option}/valeurs', StoreValeurOptionCatalogueController::class)->name('produits.options.valeurs.store');
            Route::delete('produits/options/{option}/valeurs/{valeur}', DestroyValeurOptionCatalogueController::class)->name('produits.options.valeurs.destroy');

            // Types de produit — CRUD par organisation (remplace l'ancien enum figé), même
            // pattern que categories/options ci-dessus, déclarées avant produits/{produit}.
            Route::get('produits/types', IndexProduitTypeController::class)->name('produits.types.index');
            Route::post('produits/types', StoreProduitTypeController::class)->name('produits.types.store');
            Route::put('produits/types/{type}', UpdateProduitTypeController::class)->name('produits.types.update');
            Route::patch('produits/types/{type}/toggle', ToggleProduitTypeController::class)->name('produits.types.toggle');
            Route::delete('produits/types/{type}', DestroyProduitTypeController::class)->name('produits.types.destroy');

            // Création rapide d'un fournisseur (entité séparée, cf. FournisseurController) depuis
            // le formulaire Produit et le bon de commande — rattachée au module Produits (pas Achats) :
            // elle doit fonctionner même si le module Achats est désactivé pour l'organisation, cf.
            // CreateFournisseurModal.vue. Le CRUD complet reste sous le module Achats (route
            // fournisseurs.* ci-dessus).
            Route::post('produits/fournisseurs', [FournisseurController::class, 'storeRapide'])->name('produits.fournisseurs.store');

            // Import Excel en masse (création + mise à jour), déclarées avant produits/{produit}
            // par lisibilité — même raison que categories/options/types ci-dessus.
            Route::get('produits/imports', IndexImportProduitsController::class)->name('produits.imports.index');
            Route::get('produits/imports/nouveau', CreateImportProduitsController::class)->name('produits.imports.create');
            Route::post('produits/imports', StoreImportProduitsController::class)->name('produits.imports.store');
            Route::get('produits/imports/modele', TemplateImportProduitsController::class)->name('produits.imports.modele');
            Route::get('produits/imports/{importProduits}', ShowImportProduitsController::class)->name('produits.imports.show');
            Route::post('produits/imports/{importProduits}/confirmer', ConfirmImportProduitsController::class)->name('produits.imports.confirm');
            Route::post('produits/imports/{importProduits}/reessayer', RetryImportProduitsController::class)->name('produits.imports.retry');
            Route::get('produits/imports/{importProduits}/reprise', RepriseImportProduitsController::class)->name('produits.imports.reprise');

            Route::get('produits', IndexProduitController::class)->name('produits.index');
            Route::get('produits/create', CreateProduitController::class)->name('produits.create');
            Route::post('produits', StoreProduitController::class)->name('produits.store');
            Route::get('produits/{produit}', ShowProduitController::class)->name('produits.show');
            Route::get('produits/{produit}/edit', EditProduitController::class)->name('produits.edit');
            Route::match(['put', 'patch'], 'produits/{produit}', UpdateProduitController::class)->name('produits.update');
            Route::delete('produits/{produit}', DestroyProduitController::class)->name('produits.destroy');
            Route::post('produits/{produit}/ajuster-stock', AjusterStockProduitController::class)
                ->name('produits.ajuster-stock');
            // Ouverture de la valorisation au CUMP d'une variante (ADR 0079).
            Route::post('produits/{produit}/variantes/{variante}/ouvrir-valorisation', OuvrirValorisationController::class)
                ->name('produits.valorisation.ouvrir');
            // Aperçu de l'effet d'un changement de catégorie sur les sorties (ADR 0079, STK-014).
            Route::get('produits/{produit}/apercu-categorie', ApercuCategorieProduitController::class)
                ->name('produits.apercu-categorie');
            Route::get('produits/{produit}/historique', HistoriqueProduitController::class)
                ->name('produits.historique');
            Route::patch('produits/{produit}/archiver', ArchiverProduitController::class)
                ->name('produits.archiver');
            Route::put('produits/{produit}/variantes/{variante}', UpdateProduitVarianteController::class)
                ->name('produits.variantes.update');
            Route::get('produits/{produit}/variantes', IndexProduitVarianteController::class)
                ->name('produits.variantes.index');
            Route::put('produits/{produit}/variantes', BulkUpdateProduitVarianteController::class)
                ->name('produits.variantes.bulk-update');

            // Bons de sortie de stock vers un véhicule ou un usage interne (ADR 0079, lot 3).
            Route::get('stock/sorties', IndexSortieStockController::class)->name('stock.sorties.index');
            Route::post('stock/sorties/activer', ActiverSortiesStockController::class)->name('stock.sorties.activer');
            Route::get('stock/sorties/create', CreateSortieStockController::class)->name('stock.sorties.create');
            Route::post('stock/sorties', StoreSortieStockController::class)->name('stock.sorties.store');
            Route::get('stock/sorties/{sortie}', ShowSortieStockController::class)->name('stock.sorties.show');
            Route::get('stock/sorties/{sortie}/edit', EditSortieStockController::class)->name('stock.sorties.edit');
            Route::put('stock/sorties/{sortie}', UpdateSortieStockController::class)->name('stock.sorties.update');
            Route::patch('stock/sorties/{sortie}/valider', ValiderSortieStockController::class)->name('stock.sorties.valider');
            Route::patch('stock/sorties/{sortie}/remettre', RemettreSortieStockController::class)->name('stock.sorties.remettre');
            Route::patch('stock/sorties/{sortie}/annuler', AnnulerSortieStockController::class)->name('stock.sorties.annuler');
            Route::post('stock/sorties/{sortie}/retours', StoreRetourSortieStockController::class)->name('stock.sorties.retours.store');
            Route::get('stock/sorties/{sortie}/pdf', PdfSortieStockController::class)->name('stock.sorties.pdf');
            // Onglet « Pièces » de la fiche véhicule (STK-068) : sorties remises vers ce véhicule.
            Route::get('vehicules/{vehicule}/pieces', PiecesVehiculeController::class)->name('stock.sorties.pieces-vehicule');

            // Transferts de stock entre sites (ADR 0079, lot 5) : indépendants du circuit des sorties.
            Route::get('stock/transferts', IndexTransfertStockController::class)->name('stock.transferts.index');
            Route::get('stock/transferts/create', CreateTransfertStockController::class)->name('stock.transferts.create');
            Route::post('stock/transferts', StoreTransfertStockController::class)->name('stock.transferts.store');
            Route::get('stock/transferts/{transfert}', ShowTransfertStockController::class)->name('stock.transferts.show');
            Route::get('stock/transferts/{transfert}/edit', EditTransfertStockController::class)->name('stock.transferts.edit');
            Route::put('stock/transferts/{transfert}', UpdateTransfertStockController::class)->name('stock.transferts.update');
            Route::patch('stock/transferts/{transfert}/valider', ValiderTransfertStockController::class)->name('stock.transferts.valider');
            Route::patch('stock/transferts/{transfert}/expedier', ExpedierTransfertStockController::class)->name('stock.transferts.expedier');
            Route::patch('stock/transferts/{transfert}/receptionner', ReceptionnerTransfertStockController::class)->name('stock.transferts.receptionner');
            Route::patch('stock/transferts/{transfert}/cloturer', CloturerTransfertStockController::class)->name('stock.transferts.cloturer');
            Route::patch('stock/transferts/{transfert}/annuler', AnnulerTransfertStockController::class)->name('stock.transferts.annuler');
            Route::get('stock/transferts/{transfert}/pdf', PdfTransfertStockController::class)->name('stock.transferts.pdf');

            // Galerie photo produit — indépendante du formulaire principal, cf.
            // Produits\Medias\*.
            Route::post('produits/{produit}/medias', StoreMediaController::class)
                ->name('produits.medias.store');
            Route::patch('produits/{produit}/medias/reordonner', ReordonnerMediaController::class)
                ->name('produits.medias.reordonner');
            Route::patch('produits/{produit}/medias/{media}/principale', DefinirPrincipaleMediaController::class)
                ->name('produits.medias.principale');
            Route::delete('produits/{produit}/medias/{media}', DestroyMediaController::class)
                ->name('produits.medias.destroy');
            Route::post('produits/{produit}/medias/{media}/variantes', AssignerVariantesMediaController::class)
                ->name('produits.medias.assigner-variantes');
        });

        // ── Module : Sites ────────────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::SITES)->group(function () {
            Route::get('sites', IndexSiteController::class)->name('sites.index');
            Route::get('sites/create', CreateSiteController::class)->name('sites.create');
            Route::post('sites', StoreSiteController::class)->name('sites.store');
            Route::get('sites/{site}', ShowSiteController::class)->name('sites.show');
            Route::get('sites/{site}/edit', EditSiteController::class)->name('sites.edit');
            Route::match(['put', 'patch'], 'sites/{site}', UpdateSiteController::class)->name('sites.update');
            Route::delete('sites/{site}', DestroySiteController::class)->name('sites.destroy');
            Route::post('sites/{site}/invitations', StoreUserInvitationController::class)
                ->name('sites.invitations.store')
                ->middleware('throttle:10,1');

            // Import en masse — Dialog depuis Sites/Index.vue, cf. app/Http/Controllers/Sites/Import.
            Route::get('sites/import/modele', ModeleSiteImportController::class)
                ->name('sites.import.modele');
            Route::post('sites/import/analyser', AnalyserSiteImportController::class)
                ->name('sites.import.analyser');
            Route::post('sites/import/confirmer', ConfirmerSiteImportController::class)
                ->name('sites.import.confirmer');
        });

        // ── Communications — monitoring SMS/WhatsApp (cf. rapport 07/09/2026, P1) ──
        Route::get('communications', IndexCommunicationController::class)->name('communications.index');

        // ── Comptes — point d'entrée unique de navigation pour la gestion des comptes ──────
        // (super_admin : console plateforme multi-organisation ; autres : délègue à la liste
        // organisation-scopée de UserController, cf. Account\IndexAccountController).
        Route::get('comptes', IndexAccountController::class)->name('comptes.index');
        Route::patch('comptes/{user}/toggle-active', ToggleActiveAccountController::class)->name('comptes.toggle-active');

        // ── Module : Utilisateurs ─────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::UTILISATEURS)->group(function () {
            Route::get('users', IndexUserController::class)->name('users.index');
            Route::get('users/create', CreateUserController::class)->name('users.create');
            Route::post('users', StoreUserController::class)->name('users.store');
            Route::get('users/{user}/edit', EditUserController::class)->name('users.edit');
            Route::get('users/{user}', ShowUserController::class)->name('users.show');
            Route::match(['put', 'patch'], 'users/{user}', UpdateUserController::class)->name('users.update');
            Route::delete('users/{user}', DestroyUserController::class)->name('users.destroy');
            Route::patch('users/{user}/validate', ValidateAccountUserController::class)->name('users.validate');
            Route::patch('users/{user}/reject', RejectAccountUserController::class)->name('users.reject');
            Route::get('roles', IndexRoleController::class)->name('roles.index');
            Route::get('roles/create', CreateRoleController::class)->name('roles.create');
            Route::post('roles', StoreRoleController::class)->name('roles.store');
            Route::get('roles/{role}/edit', EditRoleController::class)->name('roles.edit');
            Route::match(['put', 'patch'], 'roles/{role}', UpdateRoleController::class)->name('roles.update');
            Route::delete('roles/{role}', DestroyRoleController::class)->name('roles.destroy');
            Route::post('invitations/{invitation}/resend', ResendUserInvitationController::class)
                ->name('invitations.resend');
            Route::delete('invitations/{invitation}', DestroyUserInvitationController::class)
                ->name('invitations.destroy');
            Route::delete('invitations/{invitation}/force', ForceDestroyUserInvitationController::class)
                ->name('invitations.force-destroy');
        });

        // ── Module : Cashback clients ─────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::CASHBACK)->group(function () {
            Route::get('cashback', [CashbackController::class, 'index'])->name('cashback.index');
            Route::patch('cashback/{cashbackTransaction}/valider', [CashbackController::class, 'valider'])->name('cashback.valider');
            Route::patch('cashback/{cashbackTransaction}/verser', [CashbackController::class, 'verser'])->name('cashback.verser');
        });

        // ── Module : Dépenses opérationnelles ────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::DEPENSES)->group(function () {
            Route::get('depenses/export/excel', ExportCsvDepenseController::class)->name('depenses.export.excel');
            Route::get('depenses/imprimer', ImprimerDepenseController::class)->name('depenses.imprimer');
            Route::get('depenses/suggestions', SuggestionsDepenseController::class)->name('depenses.suggestions');
            Route::get('depenses/commandes-carburant', CommandesCarburantDepenseController::class)->name('depenses.commandes-carburant');
            Route::get('depenses/concerne-detail', ConcerneDetailDepenseController::class)->name('depenses.concerne-detail');
            Route::get('depenses/vehicule-detail', VehiculeDetailDepenseController::class)->name('depenses.vehicule-detail');

            // ── Types de dépense — sous-page du module Dépenses (déménagée des
            // Paramètres, cf. routes/settings.php pour la redirection de l'ancienne
            // URL). Déclarée avant Route::resource('depenses', ...) ci-dessous pour
            // ne jamais être capturée par son wildcard {depense}.
            Route::get('depenses/types', IndexDepenseTypeController::class)->name('depenses.types.index');
            Route::post('depenses/types', StoreDepenseTypeController::class)->name('depenses.types.store');
            Route::put('depenses/types/{depense_type}', UpdateDepenseTypeController::class)->name('depenses.types.update');
            Route::patch('depenses/types/{depense_type}/toggle', ToggleDepenseTypeController::class)->name('depenses.types.toggle');
            Route::delete('depenses/types/{depense_type}', DestroyDepenseTypeController::class)->name('depenses.types.destroy');
            Route::get('depenses/types/export/excel', ExportExcelDepenseTypeController::class)->name('depenses.types.export.excel');
            Route::get('depenses/types/export/pdf', ExportPdfDepenseTypeController::class)->name('depenses.types.export.pdf');
            Route::get('depenses/types/import/modele', ModeleDepenseTypeImportController::class)->name('depenses.types.import.modele');
            Route::post('depenses/types/import/analyser', AnalyserDepenseTypeImportController::class)->name('depenses.types.import.analyser');
            Route::post('depenses/types/import/confirmer', ConfirmerDepenseTypeImportController::class)->name('depenses.types.import.confirmer');

            Route::get('depenses', IndexDepenseController::class)->name('depenses.index');
            Route::get('depenses/create', CreateDepenseController::class)->name('depenses.create');
            Route::post('depenses', StoreDepenseController::class)->name('depenses.store');
            Route::get('depenses/{depense}', ShowDepenseController::class)->name('depenses.show');
            Route::get('depenses/{depense}/edit', EditDepenseController::class)->name('depenses.edit');
            Route::match(['put', 'patch'], 'depenses/{depense}', UpdateDepenseController::class)->name('depenses.update');
            Route::delete('depenses/{depense}', DestroyDepenseController::class)->name('depenses.destroy');
            Route::patch('depenses/{depense}/soumettre', SoumettreDepenseController::class)->name('depenses.soumettre');
            Route::patch('depenses/{depense}/valider', ValiderDepenseController::class)->name('depenses.valider');
            Route::patch('depenses/{depense}/rejeter', RejeterDepenseController::class)->name('depenses.rejeter');
            Route::get('depenses/{depense}/historique', HistoriqueDepenseController::class)->name('depenses.historique');
        });

        // ── Module : RH (Ressources humaines) ────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::RH)->group(function () {
            // Import des dossiers et contrats (docs/import-dossiers-rh.md) — déclaré AVANT la
            // ressource employes, sinon employes/{employe} intercepterait employes/imports.
            Route::get('employes/export-maj', ExporterDossiersRhController::class)->name('employes.export-maj');
            // « Nouvel employé » commence par le téléphone : déclaré avant la ressource (cf. ci-dessus).
            Route::get('employes/recherche-telephone', RechercherTelephoneEmployeController::class)->name('employes.recherche-telephone');
            Route::get('employes/recherche-contact-urgence', RechercherContactUrgenceController::class)->name('employes.recherche-contact-urgence');
            Route::prefix('employes/imports')->name('employes.imports.')->group(function () {
                Route::get('/', IndexImportRhController::class)->name('index');
                Route::get('nouveau', CreateImportRhController::class)->name('create');
                Route::post('/', StoreImportRhController::class)->name('store');
                Route::get('{importRh}', ShowImportRhController::class)->name('show');
                Route::post('{importRh}/confirmer', ConfirmImportRhController::class)->name('confirm');
                Route::post('{importRh}/abandonner', AbandonnerImportRhController::class)->name('abandon');
                Route::get('{importRh}/erreurs', ErreursImportRhController::class)->name('erreurs');
            });
            // Contrôleurs à action unique (lots RH-1a et RH-1b) ; noms, URI, méthodes et paramètre
            // {employe} identiques à l'ancien Route::resource('employes', ...).
            Route::get('employes', IndexEmployeController::class)->name('employes.index');
            Route::get('employes/create', CreateEmployeController::class)->name('employes.create');
            Route::post('employes', StoreEmployeController::class)->name('employes.store');
            Route::get('employes/{employe}', ShowEmployeController::class)->name('employes.show');
            Route::get('employes/{employe}/edit', EditEmployeController::class)->name('employes.edit');
            Route::match(['put', 'patch'], 'employes/{employe}', UpdateEmployeController::class)->name('employes.update');
            Route::delete('employes/{employe}', DestroyEmployeController::class)->name('employes.destroy');
            Route::patch('employes/{employe}/transferer-site', TransfererSiteEmployeController::class)
                ->name('employes.transferer-site');
            Route::post('employes/{employe}/depart', EnregistrerDepartEmployeController::class)->name('employes.depart.store');
            Route::delete('employes/{employe}/depart', AnnulerDepartEmployeController::class)->name('employes.depart.destroy');
            // PDG de l'organisation, signataire des contrats de travail (ADR 0048).
            Route::post('employes/{employe}/designer-pdg', DesignerPdgController::class)->name('employes.designer-pdg');
            // Pas de create()/edit() : la création/modification se fait exclusivement en popup
            // (écran Fonctions RH ou sélecteur embarqué Employé/validation de compte), mirroring
            // les routes produits/categories — jamais de navigation vers une page dédiée.
            // Fonctions RH : contrôleurs à action unique. Paramètre {fonction_rh} (singulier), lié à
            // $fonctionRh dans les contrôleurs : noms, URI et méthodes identiques à l'ancien
            // Route::resource('fonctions-rh', ...)->parameters(['fonctions-rh' => 'fonction_rh']).
            Route::get('fonctions-rh', IndexFonctionRhController::class)->name('fonctions-rh.index');
            Route::post('fonctions-rh', StoreFonctionRhController::class)->name('fonctions-rh.store');
            Route::match(['put', 'patch'], 'fonctions-rh/{fonction_rh}', UpdateFonctionRhController::class)->name('fonctions-rh.update');
            Route::patch('fonctions-rh/{fonction_rh}/toggle', ToggleFonctionRhController::class)
                ->name('fonctions-rh.toggle');
            // Services RH : référentiel par organisation (permission rh-referentiels.gerer).
            Route::get('services-rh', IndexServiceRhController::class)->name('services-rh.index');
            Route::post('services-rh', StoreServiceRhController::class)->name('services-rh.store');
            Route::put('services-rh/{serviceRh}', UpdateServiceRhController::class)->name('services-rh.update');
            Route::patch('services-rh/{serviceRh}/toggle', ToggleServiceRhController::class)->name('services-rh.toggle');
            // Motifs d'absence : référentiel par organisation (permission rh-referentiels.gerer, docs/rh-absences.md).
            Route::get('motifs-absence', IndexMotifAbsenceController::class)->name('motifs-absence.index');
            Route::post('motifs-absence', StoreMotifAbsenceController::class)->name('motifs-absence.store');
            Route::put('motifs-absence/{motifAbsence}', UpdateMotifAbsenceController::class)->name('motifs-absence.update');
            Route::patch('motifs-absence/{motifAbsence}/toggle', ToggleMotifAbsenceController::class)->name('motifs-absence.toggle');
            // Absences des salariés : saisie, modification, annulation logique (docs/rh-absences.md, ADR 0070).
            Route::prefix('absences')->name('absences.')->group(function () {
                Route::get('/', IndexAbsenceController::class)->name('index');
                Route::post('/', StoreAbsenceController::class)->name('store');
                Route::get('{absence}', ShowAbsenceController::class)->name('show');
                Route::put('{absence}', UpdateAbsenceController::class)->name('update');
                Route::patch('{absence}/annuler', AnnulerAbsenceController::class)->name('annuler');
                Route::get('{absence}/historique', HistoriqueAbsenceController::class)->name('historique');
                Route::get('{absence}/justificatif', JustificatifAbsenceController::class)->name('justificatif');
            });
            // Primes et avantages : référentiel par organisation (docs/primes-avantages.md, ADR 0038).
            Route::prefix('types-remuneration')->name('types-remuneration.')->group(function () {
                Route::get('/', IndexTypeRemunerationController::class)->name('index');
                Route::post('/', StoreTypeRemunerationController::class)->name('store');
                Route::put('{typeRemuneration}', UpdateTypeRemunerationController::class)->name('update');
                Route::delete('{typeRemuneration}', DestroyTypeRemunerationController::class)->name('destroy');
                Route::get('{typeRemuneration}/historique', HistoriqueTypeRemunerationController::class)->name('historique');
                Route::patch('{typeRemuneration}/{action}', ChangerStatutTypeRemunerationController::class)
                    ->whereIn('action', ['valider', 'fermer', 'desactiver', 'reactiver'])
                    ->name('statut');
            });
            // Primes d'un salarié, gérées depuis sa fiche : affectations datées et montants mensuels (ADR 0039, ADR 0052).
            Route::prefix('affectations-remuneration')->name('affectations-remuneration.')->group(function () {
                Route::post('/', [AffectationRemunerationController::class, 'store'])->name('store');
                Route::patch('saisies/{saisie}/valider', [SaisieRemunerationController::class, 'valider'])->name('saisies.valider');
                Route::delete('saisies/{saisie}', [SaisieRemunerationController::class, 'destroy'])->name('saisies.destroy');
                Route::put('{affectation}', [AffectationRemunerationController::class, 'update'])->name('update');
                Route::post('{affectation}/changement-montant', [AffectationRemunerationController::class, 'changerMontant'])->name('changement-montant');
                Route::post('{affectation}/fin', [AffectationRemunerationController::class, 'demanderFin'])->name('fin');
                Route::delete('{affectation}/fin', [AffectationRemunerationController::class, 'retirerDemandeFin'])->name('fin.retirer');
                Route::patch('{affectation}/valider', [AffectationRemunerationController::class, 'valider'])->name('valider');
                Route::patch('{affectation}/annuler', [AffectationRemunerationController::class, 'annuler'])->name('annuler');
                Route::get('{affectation}/historique', [AffectationRemunerationController::class, 'historique'])->name('historique');
                Route::post('{affectation}/saisies', [SaisieRemunerationController::class, 'store'])->name('saisies.store');
            });
            // Transmission mensuelle RH → Comptabilité, figée et versionnée (ADR 0040).
            Route::prefix('transmissions-paie')->name('transmissions-paie.')->group(function () {
                Route::get('/', [TransmissionPaieController::class, 'index'])->name('index');
                Route::post('/', [TransmissionPaieController::class, 'preparer'])->name('preparer');
                Route::get('{transmission}', [TransmissionPaieController::class, 'show'])->name('show');
                Route::get('{transmission}/historique', [TransmissionPaieController::class, 'historique'])->name('historique');
                Route::post('{transmission}/recalculer', [TransmissionPaieController::class, 'recalculer'])->name('recalculer');
                Route::post('{transmission}/abandonner', [TransmissionPaieController::class, 'abandonner'])->name('abandonner');
                Route::post('{transmission}/valider', [TransmissionPaieController::class, 'valider'])->name('valider');
                Route::post('{transmission}/transmettre', [TransmissionPaieController::class, 'transmettre'])->name('transmettre');
                Route::post('{transmission}/annuler-validation', [TransmissionPaieController::class, 'annulerValidation'])->name('annuler-validation');
            });
            // Soldes de retenues à reporter et excédents non récupérés, en lecture (ADR 0075).
            Route::get('soldes-retenues-paie', IndexSoldesRetenuesController::class)->name('soldes-retenues-paie.index');
            // Contrôleurs à action unique (lots C-1 et C-2) ; noms, URI, méthodes et paramètre
            // {contrat} identiques à l'ancien Route::resource('contrats', ...)->except(['show']).
            Route::get('contrats', IndexContratController::class)->name('contrats.index');
            Route::get('contrats/create', CreateContratController::class)->name('contrats.create');
            Route::post('contrats', StoreContratController::class)->name('contrats.store');
            Route::get('contrats/{contrat}/edit', EditContratController::class)->name('contrats.edit');
            Route::match(['put', 'patch'], 'contrats/{contrat}', UpdateContratController::class)->name('contrats.update');
            Route::delete('contrats/{contrat}', DestroyContratController::class)->name('contrats.destroy');
            // Contrat de travail généré (docs/rh-contrat-pdf.md, ADR 0044) ; ?preview=1 = aperçu.
            Route::get('contrats/{contrat}/pdf', TelechargerContratController::class)->name('contrats.pdf');
            Route::get('contrats/{contrat}/document', ShowDocumentContratController::class)->name('contrats.document');
            Route::post('contrats/{contrat}/documents', GenererDocumentContratController::class)->name('contrats.documents.store');
            Route::get('contrats/{contrat}/documents/{document}/pdf', TelechargerDocumentContratController::class)->name('contrats.documents.pdf');
            Route::post('contrats/{contrat}/documents/{document}/signature', EnregistrerSignatureContratController::class)->name('contrats.documents.signature');
            // Modèles de contrat, un par type (Paramètres → RH, permission rh-referentiels.gerer).
            Route::get('modeles-contrat', IndexModeleContratController::class)->name('modeles-contrat.index');
            Route::get('modeles-contrat/{type}/edit', EditModeleContratController::class)->whereIn('type', ['cdi', 'cdd'])->name('modeles-contrat.edit');
            Route::put('modeles-contrat/{type}', UpdateModeleContratController::class)->whereIn('type', ['cdi', 'cdd'])->name('modeles-contrat.update');
            Route::patch('modeles-contrat/{type}/{action}', ChangerStatutModeleContratController::class)
                ->whereIn('type', ['cdi', 'cdd'])->whereIn('action', ['activer', 'desactiver'])->name('modeles-contrat.statut');

            // Paie (legacy — lecture seule, gestion déplacée dans Comptabilité > Salaires)
            Route::get('paie', [PaieController::class, 'index'])->name('paie.index');
            Route::get('paie/{paie}', [PaieController::class, 'show'])->name('paie.show');

            // Variables de paie
            Route::post('paie-lignes/{ligne}/variables', [PaieVariableController::class, 'store'])->name('paie-variables.store');
            Route::put('paie-variables/{variable}', [PaieVariableController::class, 'update'])->name('paie-variables.update');
            Route::delete('paie-variables/{variable}', [PaieVariableController::class, 'destroy'])->name('paie-variables.destroy');

            // Paiements de paie
            Route::post('paie-lignes/{ligne}/paiements', [PaiePaiementController::class, 'store'])->name('paie-paiements.store');
            Route::delete('paie-paiements/{paiement}', [PaiePaiementController::class, 'destroy'])->name('paie-paiements.destroy');
        });

        // ── Module : Comptabilité ─────────────────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::COMPTABILITE)->prefix('comptabilite')->name('comptabilite.')->group(function () {

            Route::middleware('module:'.ModuleFeature::CASHBACK)->group(function () {
                Route::get('commissions/cashback', [CashbackController::class, 'index'])
                    ->name('commissions.cashback.index');
                Route::get('commissions/cashback/{client}', [CashbackController::class, 'show'])
                    ->name('commissions.cashback.show');
            });

            // ── Trésorerie : Financement des agences + Mouvements de fonds ──────────
            // Remplace l'ancien "Besoin de trésorerie" (BesoinTresorerieController) —
            // cf. compte-rendu du chantier Financement des agences (2026-08-22).
            Route::prefix('tresorerie')->name('tresorerie.')->group(function () {
                Route::get('financement', [FinancementAgenceController::class, 'index'])->name('financement.index');
                Route::get('financement/{site}', [FinancementAgenceController::class, 'show'])->name('financement.show');

                Route::get('mouvements', [MouvementFondsController::class, 'index'])->name('mouvements.index');
                Route::get('mouvements/create', [MouvementFondsController::class, 'create'])->name('mouvements.create');
                Route::post('mouvements', [MouvementFondsController::class, 'store'])->name('mouvements.store');
                Route::post('mouvements/{mouvement}/envoyer', [MouvementFondsController::class, 'envoyer'])->name('mouvements.envoyer');
                Route::post('mouvements/{mouvement}/recevoir', [MouvementFondsController::class, 'recevoir'])->name('mouvements.recevoir');
                Route::post('mouvements/{mouvement}/annuler', [MouvementFondsController::class, 'annuler'])->name('mouvements.annuler');
                Route::post('mouvements/{mouvement}/contester', [MouvementFondsController::class, 'contester'])->name('mouvements.contester');
                Route::post('mouvements/{mouvement}/confirmer-retour', [MouvementFondsController::class, 'confirmerRetour'])->name('mouvements.confirmer-retour');

                Route::get('supports', [CompteTresorerieController::class, 'index'])->name('supports.index');
                Route::post('supports', [CompteTresorerieController::class, 'store'])->name('supports.store');
                Route::put('supports/{compteTresorerie}', [CompteTresorerieController::class, 'update'])->name('supports.update');
                Route::post('supports/{compteTresorerie}/valider', [CompteTresorerieController::class, 'valider'])->name('supports.valider');
                Route::delete('supports/{compteTresorerie}', [CompteTresorerieController::class, 'destroy'])->name('supports.destroy');
                Route::post('supports/{compteTresorerie}/verser', VerserCaisseAgentController::class)->name('supports.verser');
                Route::post('supports/{compteTresorerie}/approvisionner', ApprovisionnerCaisseAgentController::class)->name('supports.approvisionner');
                Route::post('supports/{compteTresorerie}/transferer', TransfererMobileMoneyAgentController::class)->name('supports.transferer');

                // Inter-agences (ADR 0012) : dettes nées des encaissements reçus pour une autre agence
                // et leur règlement (création + envoi en une opération).
                Route::get('inter-agences', [InterAgencesController::class, 'index'])->name('inter-agences.index');
                // Contrôle des encaissements (ADR 0036) : anomalies, alertes, traitement contrôlé.
                Route::get('controle-encaissements', [ControleEncaissementsController::class, 'index'])->name('controle-encaissements.index');
                Route::post('controle-encaissements/analyser', [ControleEncaissementsController::class, 'analyser'])->middleware('throttle:6,1')->name('controle-encaissements.analyser');
                Route::get('controle-encaissements/{anomalie}', [ControleEncaissementsController::class, 'show'])->name('controle-encaissements.show');
                Route::post('controle-encaissements/{anomalie}/prendre-en-charge', [ControleEncaissementsController::class, 'prendreEnCharge'])->name('controle-encaissements.prendre-en-charge');
                Route::post('controle-encaissements/{anomalie}/commentaires', [ControleEncaissementsController::class, 'commenter'])->name('controle-encaissements.commenter');
                Route::post('controle-encaissements/{anomalie}/resoudre', [ControleEncaissementsController::class, 'resoudre'])->name('controle-encaissements.resoudre');
                Route::post('controle-encaissements/{anomalie}/fausse-alerte', [ControleEncaissementsController::class, 'fausseAlerte'])->name('controle-encaissements.fausse-alerte');

                Route::get('inter-agences/{debiteur}/{creancier}', [InterAgencesController::class, 'show'])->name('inter-agences.show');
                Route::post('inter-agences/{debiteur}/{creancier}/reglements', [InterAgencesController::class, 'storeReglement'])->name('inter-agences.reglements.store');

                // Remises des agences à la trésorerie principale (ADR 0016) : vue du Trésor principal.
                Route::get('remises', [RemisesAgencesController::class, 'index'])->name('remises.index');
                Route::get('remises/{site}', [RemisesAgencesController::class, 'show'])->name('remises.show');

                Route::get('situation', [SituationTresorerieController::class, 'index'])->name('situation.index');
                Route::get('situation/{site}', [SituationTresorerieController::class, 'show'])->name('situation.show');

                Route::post('soldes-ouverture', [SoldeOuvertureTresorerieController::class, 'store'])->name('soldes-ouverture.store');
                Route::post('soldes-ouverture/{soldeOuverture}/valider', [SoldeOuvertureTresorerieController::class, 'valider'])->name('soldes-ouverture.valider');
            });

            Route::get('fiches/livreurs', [PaiementFicheController::class, 'indexLivreurs'])->name('fiches.livreurs');
            Route::get('fiches/proprietaires', [PaiementFicheController::class, 'indexProprietaires'])->name('fiches.proprietaires');
            Route::get('fiches/salaries', [PaiementFicheController::class, 'indexSalaries'])->name('fiches.salaries');
            Route::get('fiches/parrains', [PaiementFicheController::class, 'indexParrains'])->name('fiches.parrains');
            Route::get('fiches/export/excel', [PaiementFicheController::class, 'exportExcel'])->name('fiches.excel');
            Route::get('fiches/{fiche}', [PaiementFicheController::class, 'show'])->name('fiches.show');
            Route::get('fiches/{fiche}/pdf', [PaiementFicheController::class, 'exportPdf'])->name('fiches.pdf');

            // Paiement groupé (ADR 0068) : plusieurs fiches réglées hors application, marquées payées en une fois.
            Route::post('fiches/paiements/lot', PaiementFicheLotController::class)->name('fiches.paiements.lot');
            Route::post('fiches/{fiche}/paiements', [PaiementFichePaiementController::class, 'store'])->name('fiches.paiements.store');
            Route::delete('fiches-paiements/{paiement}', [PaiementFichePaiementController::class, 'destroy'])->name('fiches.paiements.destroy');

            Route::get('journal', [JournalFinancierController::class, 'index'])->name('journal');

            // ── Monitoring des commissions non générées ──────────────────────────
            Route::get('commissions/monitoring', IndexCommissionMonitoringController::class)
                ->name('commissions.monitoring.index');
            Route::post('commissions/monitoring/relancer', RelancerCommissionMonitoringController::class)
                ->name('commissions.monitoring.relancer');

            // ── Commission livreurs logistique ────────────────────────────────────
            Route::get('commissions/logistique', [ComptabiliteCommissionLogistiqueController::class, 'index'])
                ->name('commissions.logistique.index');
            Route::get('commissions/logistique/export/excel', [ComptabiliteCommissionLogistiqueController::class, 'exportExcel'])
                ->name('commissions.logistique.excel');
            Route::get('commissions/logistique/export/pdf', [ComptabiliteCommissionLogistiqueController::class, 'exportPdf'])
                ->name('commissions.logistique.pdf');
            Route::get('commissions/logistique/livreurs/{livreurId}', [ComptabiliteCommissionLogistiqueController::class, 'showLivreur'])
                ->name('commissions.logistique.livreur');
            Route::post('commissions/logistique/livreurs/{livreurId}/paiements', [ComptabiliteCommissionLogistiqueController::class, 'payerLivreur'])
                ->name('commissions.logistique.livreur.paiements');

            // ── Commission livreurs vente ──────────────────────────────────────────
            Route::get('commissions/vente', [ComptabiliteCommissionVenteController::class, 'index'])
                ->name('commissions.vente.index');
            Route::get('commissions/vente/export/excel', [ComptabiliteCommissionVenteController::class, 'exportExcel'])
                ->name('commissions.vente.excel');
            Route::get('commissions/vente/export/pdf', [ComptabiliteCommissionVenteController::class, 'exportPdf'])
                ->name('commissions.vente.pdf');
            Route::get('commissions/vente/livreurs/{livreurId}', [ComptabiliteCommissionVenteController::class, 'showLivreur'])
                ->name('commissions.vente.livreur');
            // Ajustement/validation directement depuis la liste, sans passer par une période
            // (cf. CommissionAjustementController::ajusterParts()/validerParts()).
            Route::patch('commissions/ajustements/ajuster', [CommissionAjustementController::class, 'ajusterParts'])
                ->name('commissions.ajustements.ajuster');
            Route::post('commissions/ajustements/valider', [CommissionAjustementController::class, 'validerParts'])
                ->name('commissions.ajustements.valider');
            Route::get('commissions/vehicules/{vehiculeId}/repartir', [CommissionAjustementController::class, 'repartirVehicule'])
                ->name('commissions.vehicules.repartir');

            // ── Commission sites ────────────────────────────────────────────────────
            Route::get('commissions/sites', [CommissionSiteController::class, 'index'])
                ->name('commissions.sites.index');
            Route::get('commissions/sites/{siteId}', [CommissionSiteController::class, 'show'])
                ->name('commissions.sites.show');
            Route::get('commissions/sites/export/excel', [CommissionSiteController::class, 'exportExcel'])
                ->name('commissions.sites.excel');
            Route::get('commissions/sites/export/pdf', [CommissionSiteController::class, 'exportPdf'])
                ->name('commissions.sites.pdf');

            // ── Commission propriétaires ───────────────────────────────────────────
            Route::get('commissions/proprietaires', [CommissionProprietaireController::class, 'index'])
                ->name('commissions.proprietaires.index');
            Route::get('commissions/proprietaires/export/excel', [CommissionProprietaireController::class, 'exportExcel'])
                ->name('commissions.proprietaires.excel');
            Route::get('commissions/proprietaires/export/pdf', [CommissionProprietaireController::class, 'exportPdf'])
                ->name('commissions.proprietaires.pdf');
            Route::get('commissions/proprietaires/{proprietaireId}', [CommissionProprietaireController::class, 'show'])
                ->name('commissions.proprietaires.show');

            // ── Commission consultants ──────────────────────────────────────────────
            Route::get('commissions/consultants', [CommissionConsultantController::class, 'index'])
                ->name('commissions.consultants.index');
            Route::get('commissions/consultants/{consultantId}', [CommissionConsultantController::class, 'show'])
                ->name('commissions.consultants.show');
            Route::get('commissions/consultants/export/excel', [CommissionConsultantController::class, 'exportExcel'])
                ->name('commissions.consultants.excel');
            Route::get('commissions/consultants/export/pdf', [CommissionConsultantController::class, 'exportPdf'])
                ->name('commissions.consultants.pdf');

            // ── Périodes de paiement (générées automatiquement, jamais créées à la main) ──
            Route::get('periodes', [PaiementPeriodeController::class, 'index'])->name('periodes.index');
            Route::get('periodes/voir/{type}/{annee}/{mois}/{quinzaine}', [PaiementPeriodeController::class, 'voir'])->name('periodes.voir');
            Route::get('periodes/{periode}', [PaiementPeriodeController::class, 'show'])->name('periodes.show');
            Route::get('periodes/{periode}/pdf', [PaiementPeriodeController::class, 'exportPdf'])->name('periodes.pdf');
            Route::post('periodes/{periode}/calculer', [PaiementPeriodeController::class, 'calculer'])->name('periodes.calculer');
            Route::post('periodes/{periode}/valider', [PaiementPeriodeController::class, 'valider'])->name('periodes.valider');
            Route::post('periodes/{periode}/cloturer', [PaiementPeriodeController::class, 'cloturer'])->name('periodes.cloturer');
            Route::delete('periodes/{periode}', [PaiementPeriodeController::class, 'destroy'])->name('periodes.destroy');

            // ── Ajustement des commissions avant paiement ──────────────────────────
            Route::get('periodes/{periode}/ajustements/vehicules/{vehicule}', [CommissionAjustementController::class, 'vehicule'])->name('periodes.ajustements.vehicule');
            Route::post('periodes/{periode}/ajustements/vehicules/{vehicule}/valider', [CommissionAjustementController::class, 'validerVehicule'])->name('periodes.ajustements.vehicule.valider');
            Route::post('periodes/{periode}/ajustements/remplacant', [CommissionAjustementController::class, 'remplacant'])->name('periodes.ajustements.remplacant');
            Route::post('periodes/{periode}/ajustements/valider-vehicules', [CommissionAjustementController::class, 'validerVehicules'])->name('periodes.ajustements.valider-vehicules');
            Route::post('periodes/{periode}/ajustements/valider-lot', [CommissionAjustementController::class, 'validerLot'])->name('periodes.ajustements.valider-lot');
            Route::post('periodes/{periode}/ajustements/ajuster-groupe', [CommissionAjustementController::class, 'ajusterGroupe'])->name('periodes.ajustements.ajuster-groupe');
            Route::post('periodes/{periode}/ajustements/ajuster-multiple', [CommissionAjustementController::class, 'ajusterMultiple'])->name('periodes.ajustements.ajuster-multiple');
            Route::post('periodes/{periode}/ajustements/absence-groupe', [CommissionAjustementController::class, 'absenceGroupe'])->name('periodes.ajustements.absence-groupe');
            Route::patch('ajustements/{type}/{partId}', [CommissionAjustementController::class, 'ajuster'])->name('ajustements.ajuster');
            Route::post('ajustements/{type}/{partId}/absence', [CommissionAjustementController::class, 'absence'])->name('ajustements.absence');
            Route::post('ajustements/{type}/{partId}/valider', [CommissionAjustementController::class, 'valider'])->name('ajustements.valider');

            // ── Paiement salaires ─────────────────────────────────────────────────
            Route::get('salaires', [SalaireController::class, 'index'])
                ->name('salaires.index');
            Route::post('salaires/{ligne}/payer', [SalaireController::class, 'payerLigne'])
                ->name('salaires.payer');
            Route::post('salaires/periodes/{paiePeriode}/valider', ValiderPeriodePaieController::class)
                ->name('salaires.periodes.valider');
            Route::post('salaires/periodes/{paiePeriode}/reprendre', ReprendreTransmissionPaieController::class)
                ->name('salaires.periodes.reprendre');
            Route::get('salaires/export/excel', [SalaireController::class, 'exportExcel'])
                ->name('salaires.excel');
            Route::get('salaires/export/pdf', [SalaireController::class, 'exportPdf'])
                ->name('salaires.pdf');
            Route::get('salaires/employes/{employeId}', [SalaireController::class, 'showEmploye'])
                ->name('salaires.employe');
            Route::post('salaires/employes/{employeId}/paiements', [SalaireController::class, 'payerEmploye'])
                ->name('salaires.employe.paiements');

            // ── Historique des actions ────────────────────────────────────────────
            Route::get('historique', [HistoriqueActionsController::class, 'index'])
                ->name('historique.index');
            Route::get('historique/entite', [HistoriqueActionsController::class, 'entite'])
                ->name('historique.entite');

        });

        // ── Module : Logistique inter-sites ───────────────────────────────────────
        Route::middleware('module:'.ModuleFeature::LOGISTIQUE)->group(function () {
            // Redirection rétro-compatibilité : /logistique → /logistique/transferts
            Route::get('logistique', function () {
                return redirect()->route('logistique.transferts.index', [], 302);
            })->name('logistique.index');

            // Vues index séparées (statiques, AVANT le wildcard {transfert_logistique})
            Route::get('logistique/transferts', [TransfertLogistiqueController::class, 'indexTransferts'])->name('logistique.transferts.index');
            Route::get('logistique/receptions', [TransfertLogistiqueController::class, 'indexReceptions'])->name('logistique.receptions.index');

            // Écran de paiement direct « /logistique/commissions » retiré le 04/09/2026 (moteur
            // legacy CommissionLogistique/CommissionLogistiquePart gelé depuis le 03/09/2026,
            // cf. docs/commissions.md COMM-007 et section Historique/héritage) : les commissions
            // de transfert logistique apparaissent désormais dans les écrans Commission
            // vente/sites/propriétaires/consultants (filtre Processus = Transfert logistique,
            // cible Livreur) et se paient via Comptabilité > Fiches — jamais plus par ici.

            Route::get('logistique/creer', [TransfertLogistiqueController::class, 'create'])->name('logistique.create');
            Route::post('logistique', [TransfertLogistiqueController::class, 'store'])->name('logistique.store');
            Route::get('logistique/{transfert_logistique}', [TransfertLogistiqueController::class, 'show'])->name('logistique.show');
            Route::get('logistique/{transfert_logistique}/editer', [TransfertLogistiqueController::class, 'edit'])->name('logistique.edit');
            Route::put('logistique/{transfert_logistique}', [TransfertLogistiqueController::class, 'update'])->name('logistique.update');
            Route::delete('logistique/{transfert_logistique}', [TransfertLogistiqueController::class, 'destroy'])->name('logistique.destroy');

            // Transitions de statut
            Route::post('logistique/{transfert_logistique}/statut/avancer', [TransfertStatutController::class, 'avancer'])->name('logistique.statut.avancer');
            Route::post('logistique/{transfert_logistique}/statut/annuler', [TransfertStatutController::class, 'annuler'])->name('logistique.statut.annuler');

            // Retour au site source de tout ou partie de la marchandise (ADR 0029)
            Route::post('logistique/{transfert_logistique}/retour', EnregistrerRetourTransfertController::class)->name('logistique.retour.store');

            // Régularisation des écarts de réception et compensation (ADR 0081, REGUL-003, REGUL-005)
            Route::post('logistique/{transfert_logistique}/ecarts/{part}/regularisations', DeciderRegularisationEcartController::class)->name('logistique.ecarts.regularisations.store');
            Route::post('logistique/{transfert_logistique}/regularisations/{regularisation}/compensation', CompenserRegularisationEcartController::class)->name('logistique.regularisations.compensation.store');
            Route::post('logistique/{transfert_logistique}/regularisations/{regularisation}/arrivee', ConfirmerArriveeSurplusController::class)->name('logistique.regularisations.arrivee.store');

            // Changement de destination d'un transfert parti (ADR 0077)
            // Transport du transfert, jusqu'à l'expédition (ADR 0084, TRL-007)
            Route::put('logistique/{transfert_logistique}/transport', ModifierTransportTransfertController::class)->name('logistique.transport.update');
            Route::post('logistique/{transfert_logistique}/destination', ChangerDestinationTransfertController::class)->name('logistique.destination.update');

            // Validation admin de la réception (génère la commission automatiquement)
            Route::post('logistique/{transfert_logistique}/validation-reception', [ReceptionValidationAdminController::class, 'store'])->name('logistique.validation-reception.store');

            // Signalement d'écart de réception ouvert depuis la cloche (ADR 0032)
            Route::post('logistique/ecarts-reception/{notification}/ouvrir', OuvrirEcartReceptionController::class)->name('logistique.ecarts-reception.ouvrir');

            // Changement de destination ouvert depuis la cloche (ADR 0077)
            Route::post('logistique/transferts-rediriges/{notification}/ouvrir', OuvrirTransfertRedirigeController::class)->name('logistique.transferts-rediriges.ouvrir');

            // Versements de parts de commission
            Route::post('commissions-logistique/parts/{part}/versements', [VersementCommissionLogistiqueController::class, 'store'])
                ->name('logistique.commission.versements.store');
        });

        // ── Recherche globale (dashboard — session auth) ──────────────────────
        Route::get('search/global', GlobalSearchController::class)
            ->defaults('regrouper_contacts', true)
            ->name('search.global');
    });
});

// ── Espace client ─────────────────────────────────────────────────────────────
Route::middleware(['auth', 'role:client|proprietaire|livreur', 'active.livreur'])->prefix('client')->name('client.')->group(function () {
    Route::get('/pending', fn () => Inertia::render('client/Pending'))->name('pending');
    Route::get('/dashboard', IndexClientDashboardController::class)->name('dashboard');
    Route::get('/vehicules', VehiclesClientDashboardController::class)->name('vehicles');
    Route::get('/gains', EarningsClientDashboardController::class)->name('earnings');
    Route::get('/vehicules/{vehiculeId}/solde', VehicleBalanceClientDashboardController::class)->name('vehicules.solde');
    Route::get('/qr-code', QrCodeClientDashboardController::class)->name('qr-code');
    Route::get('/proposer-vehicule', ProposalsClientDashboardController::class)->name('propositions.index');
    Route::get('/profile', ProfileClientDashboardController::class)->name('profile');
    Route::post('/propositions-vehicules', StoreVehicleProposalClientDashboardController::class)->name('propositions.store');
});

// ── Mot de passe provisoire (cf. app:install / must_change_password) ──────────
// Volontairement hors du groupe backoffice ('role:...', 'org.site.required', 'require.site') :
// un compte tout juste créé doit pouvoir définir son mot de passe avant même d'avoir un site rattaché.
Route::middleware(['auth', 'account.active'])->group(function () {
    Route::get('password/force-change', ShowForcePasswordChangeController::class)->name('password.force-change');
    Route::post('password/force-change', UpdateForcePasswordChangeController::class)->name('password.force-change.update');
});

// ── Scan QR — accessible par staff et livreur (self-view) ─────────────────────
Route::middleware(['auth'])->group(function () {
    Route::get('livreurs/{livreur}', [LivreurController::class, 'show'])->name('livreurs.show');
    // Résolution ULID → URL fiche (pour le scanner USB qui lit le QR mobile)
    Route::get('scan/user/{userId}', ScanUserController::class)->name('scan.user');
    // Résolution référence livraison → URL page backoffice (scanner QR de la livraison)
    Route::get('scan/livraison/{reference}', ScanLivraisonController::class)->name('scan.livraison');
    // Résolution code-barres/SKU produit → URL fiche (scanner caméra du dashboard mobile) —
    // gardée par produits.read en interne (ProduitPolicy), contrairement aux deux routes
    // ci-dessus qui ne gardent rien ici (la protection vient de la page de destination).
    Route::get('scan/produit/{code}', ScanProduitController::class)->name('scan.produit');
});

// Support de test E2E uniquement — la route n'existe même pas hors APP_ENV=e2e
// (cf. app/Http/Controllers/Testing/CommissionE2eDiagnosticController.php).
if (app()->environment('e2e')) {
    Route::middleware(['auth'])->group(function () {
        Route::get('e2e/diagnostics/commandes-vente/{commandeId}/commissions', [CommissionE2eDiagnosticController::class, 'commande'])
            ->name('e2e.diagnostics.commande-vente-commissions');
        Route::match(['post', 'delete'], 'e2e/fixtures/permission-annulation-exceptionnelle', [CommissionE2eFixturesController::class, 'permissionAnnulationExceptionnelle'])
            ->name('e2e.fixtures.permission-annulation-exceptionnelle');
        Route::post('e2e/fixtures/parrain-commission/{vehicule}/{type}', [CommissionE2eFixturesController::class, 'parrainOperation'])
            ->whereIn('type', ['vente', 'transfert'])
            ->name('e2e.fixtures.parrain-operation');
        Route::get('e2e/fixtures/parrain-commission/{vehicule}/etat', [CommissionE2eFixturesController::class, 'parrainEtat'])
            ->name('e2e.fixtures.parrain-etat');
    });
    // Créent leur propre organisation et y connectent la session : aucun utilisateur préalable requis.
    Route::post('e2e/fixtures/partages-livreur', [CommissionE2eFixturesController::class, 'partagesLivreur'])
        ->name('e2e.fixtures.partages-livreur');
    Route::post('e2e/fixtures/parrain-commission', [CommissionE2eFixturesController::class, 'parrainCommission'])
        ->name('e2e.fixtures.parrain-commission');
}

require __DIR__.'/settings.php';
