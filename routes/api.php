<?php

use App\Http\Controllers\Api\Auth\BackofficeLoginController;
use App\Http\Controllers\Api\Auth\CheckPhoneController;
use App\Http\Controllers\Api\Auth\ConfirmEmailProfilController;
use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutAllController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\MeController;
use App\Http\Controllers\Api\Auth\OtpLogin\RequestController as OtpLoginRequestController;
use App\Http\Controllers\Api\Auth\OtpLogin\VerifyController as OtpLoginVerifyController;
use App\Http\Controllers\Api\Auth\PasswordReset\LookupController as PasswordLookupController;
use App\Http\Controllers\Api\Auth\PasswordReset\ResetController;
use App\Http\Controllers\Api\Auth\PasswordReset\VerifyController as PasswordVerifyController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\RegisterLookupController;
use App\Http\Controllers\Api\Auth\RegisterOtpController;
use App\Http\Controllers\Api\Backoffice\Logistique\CommissionsController;
use App\Http\Controllers\Api\Backoffice\Logistique\RessourcesController;
use App\Http\Controllers\Api\Backoffice\Logistique\SaisirReceptionController;
use App\Http\Controllers\Api\Backoffice\Logistique\TransfertsController;
use App\Http\Controllers\Api\Backoffice\Logistique\ValidationAdminController;
use App\Http\Controllers\Api\Backoffice\Logistique\ValiderReceptionController;
use App\Http\Controllers\Api\Backoffice\StatsController;
use App\Http\Controllers\Api\Client\ActiviteController;
use App\Http\Controllers\Api\Client\Commandes\IndexCommandeController;
use App\Http\Controllers\Api\Client\Commandes\ShowCommandeController;
use App\Http\Controllers\Api\Client\CommissionsCompteController;
use App\Http\Controllers\Api\Client\DashboardController;
use App\Http\Controllers\Api\Client\DepensesController;
use App\Http\Controllers\Api\Client\GainsController;
use App\Http\Controllers\Api\Client\LivraisonsEnCoursController;
use App\Http\Controllers\Api\Client\ProfileController;
use App\Http\Controllers\Api\Client\PropositionsVehicule\IndexPropositionVehiculeController;
use App\Http\Controllers\Api\Client\PropositionsVehicule\StorePropositionVehiculeController;
use App\Http\Controllers\Api\Client\ShowOperationController;
use App\Http\Controllers\Api\Client\SortiesStockController;
use App\Http\Controllers\Api\Client\UpdateNotificationPreferencesController;
use App\Http\Controllers\Api\Client\UpdateProfileController;
use App\Http\Controllers\Api\Client\VehiculeCommissionsController;
use App\Http\Controllers\Api\Client\VehiculeFraisController;
use App\Http\Controllers\Api\Client\VehiculesController;
use App\Http\Controllers\Api\Client\VehiculesRattachesController;
use App\Http\Controllers\Api\Mobile\ChangePasswordController;
use App\Http\Controllers\Api\Mobile\ContactController;
use App\Http\Controllers\Api\Mobile\Logistique\ConfirmerDepartController;
use App\Http\Controllers\Api\Mobile\Logistique\DemarrerChargementController;
use App\Http\Controllers\Api\Mobile\Logistique\LivraisonDetailController;
use App\Http\Controllers\Api\Mobile\Logistique\MesLivraisonsController;
use App\Http\Controllers\Api\Mobile\Logistique\SaisirQuantitesChargeesController;
use App\Http\Controllers\Api\Mobile\Notifications\MarkAllNotificationsReadController;
use App\Http\Controllers\Api\Mobile\Notifications\MarkNotificationReadController;
use App\Http\Controllers\Api\Mobile\Notifications\NotificationsIndexController;
use App\Http\Controllers\Api\Mobile\PushTokenController;
use App\Http\Controllers\Api\Mobile\ScanCommandeController;
use App\Http\Controllers\Api\Mobile\WebPush\DestroyWebPushSubscriptionController;
use App\Http\Controllers\Api\Mobile\WebPush\StoreWebPushSubscriptionController;
use App\Http\Controllers\Api\Mobile\WebPush\VapidPublicKeyController;
use App\Http\Controllers\Api\Parrain\CommissionsParrainController;
use App\Http\Controllers\Api\Parrain\PaiementsParrainController;
use App\Http\Controllers\Api\Parrain\SyntheseParrainController;
use App\Http\Controllers\Api\Parrain\VehiculesParrainController;
use App\Http\Controllers\Api\Produits\ProduitController;
use App\Http\Controllers\Api\Produits\ProduitHistoriqueController;
use App\Http\Controllers\Api\Public\ContactController as PublicContactController;
use App\Http\Controllers\Api\Public\LivreurRegistrationController as PublicLivreurRegistrationController;
use App\Http\Controllers\Api\Public\ModuleFlagsController;
use App\Http\Controllers\Api\Public\RegisterLookupController as PublicRegisterLookupController;
use App\Http\Controllers\Api\Public\RegisterOtpController as PublicRegisterOtpController;
use App\Http\Controllers\Api\Search\GlobalSearchController;
use App\Models\Vehicule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// ── Authentification ──────────────────────────────────────────────────────────
Route::prefix('auth')->name('api.auth.')->group(function () {

    // Connexion
    Route::post('login', LoginController::class)->name('login')
        ->middleware('throttle:10,1');

    // Connexion sans mot de passe par OTP (cf. rapport du 27/08/2026) — canal
    // transporteur résolu dynamiquement (config('otp.channels')), email
    // aujourd'hui en l'absence de fournisseur SMS/WhatsApp. Une connexion
    // réussie ici ne vérifie jamais le téléphone (cf. OtpLogin\VerifyController).
    Route::prefix('otp-login')->name('otp-login.')->group(function () {
        Route::post('request', OtpLoginRequestController::class)->name('request')
            ->middleware('throttle:otp-send');
        Route::post('verify', OtpLoginVerifyController::class)->name('verify')
            ->middleware('throttle:otp-verify');
    });

    // Vérification email (accessible sans authentification)
    Route::get('verify-email/{token}', EmailVerificationController::class)
        ->name('verify-email');

    // Confirmation d'un changement d'e-mail demandé depuis le profil (lien signé, ADR 0051)
    Route::get('confirm-email/{userId}', ConfirmEmailProfilController::class)
        ->name('confirm-email')
        ->middleware('throttle:20,1');

    // Inscription multi-étapes
    Route::prefix('register')->name('register.')->middleware('throttle:20,1')->group(function () {
        // Nouveau flow (vérification email)
        Route::post('check-phone', CheckPhoneController::class)->name('check-phone');
        Route::post('/', RegisterController::class)->name('store');

        // Ancien flow OTP (rétro-compatibilité)
        Route::post('lookup', RegisterLookupController::class)->name('lookup');
        Route::post('otp', RegisterOtpController::class)->name('otp');
    });

    // Réinitialisation de mot de passe par OTP
    Route::prefix('password')->name('password.')->middleware('throttle:10,1')->group(function () {
        Route::post('lookup', PasswordLookupController::class)->name('lookup');
        Route::post('verify', PasswordVerifyController::class)->name('verify');
        Route::post('reset', ResetController::class)->name('reset');
    });

    // Routes protégées (token requis)
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', LogoutController::class)->name('logout');
        // Révoque tous les tokens de l'utilisateur (tous appareils/clients), à la
        // différence de `logout` qui ne révoque que le token courant — cf. section
        // "Politique de tokens" de docs/api-auth-contract.md.
        Route::post('logout-all', LogoutAllController::class)->name('logout-all');
        Route::get('me', MeController::class)->name('me');
    });
});

// ── Photo véhicule (publique — contourne le symlink storage Windows) ─────────
Route::get('vehicules/{vehiculeId}/photo', function (string $vehiculeId) {
    $vehicule = Vehicule::find($vehiculeId);

    if (! $vehicule || ! $vehicule->photo_path) {
        abort(404);
    }

    $disk = Storage::disk('public');

    if (! $disk->exists($vehicule->photo_path)) {
        abort(404);
    }

    return $disk->response($vehicule->photo_path);
})->name('vehicule.photo');

// ── Vitrine publique (server-to-server uniquement, voir VerifyVitrineServiceToken) ──
Route::prefix('public')->name('api.public.')->middleware('vitrine.token')->group(function () {
    Route::post('contact', PublicContactController::class)
        ->middleware('throttle:public-write')
        ->name('contact');

    Route::post('register/lookup', PublicRegisterLookupController::class)
        ->middleware('throttle:otp-send')
        ->name('register.lookup');

    Route::post('register/otp/verify', PublicRegisterOtpController::class)
        ->middleware('throttle:otp-verify')
        ->name('register.otp.verify');

    Route::post('register/livreur', PublicLivreurRegistrationController::class)
        ->middleware('throttle:public-write')
        ->name('register.livreur');

    Route::get('modules', ModuleFlagsController::class)
        ->name('modules');
});

// ── Auth backoffice mobile (publique — avant le middleware Sanctum) ────────────
Route::post('v1/backoffice/auth/login', BackofficeLoginController::class)
    ->middleware('throttle:10,1')
    ->name('api.backoffice.auth.login');

// ── Routes back-office mobile ─────────────────────────────────────────────────
Route::middleware('auth:sanctum')->prefix('v1/backoffice')->name('api.backoffice.')->group(function () {
    Route::get('me', App\Http\Controllers\Api\Backoffice\MeController::class)->name('me');
    Route::get('stats', StatsController::class)->middleware('backoffice.autoriser:factures.read')->name('stats');

    Route::apiResource('produits', ProduitController::class);
    Route::post('produits/{produit}/ajuster-stock', [ProduitController::class, 'ajusterStock'])
        ->name('produits.ajuster-stock');
    Route::get('produits/{produit}/historique', ProduitHistoriqueController::class)
        ->name('produits.historique');
    Route::patch('produits/{produit}/archiver', [ProduitController::class, 'archiver'])
        ->name('api.produits.archiver');
});

// ── Logistique backoffice ─────────────────────────────────────────────────────
Route::middleware('auth:sanctum')->prefix('v1/backoffice')->name('api.backoffice.')->group(function () {
    Route::prefix('logistique')->name('logistique.')->group(function () {
        Route::get('ressources', RessourcesController::class)
            ->middleware('backoffice.autoriser:logistique.create')
            ->name('ressources');
        Route::get('transferts', [TransfertsController::class, 'index'])
            ->middleware('backoffice.autoriser:logistique.read')
            ->name('transferts.index');
        Route::post('transferts', [TransfertsController::class, 'store'])
            ->middleware('backoffice.autoriser:logistique.create')
            ->name('transferts.store');
        Route::get('transferts/{transfert}', [TransfertsController::class, 'show'])
            ->middleware('backoffice.autoriser:view')
            ->name('transferts.show');
        Route::put('transferts/{transfert}/reception', SaisirReceptionController::class)
            ->middleware('backoffice.autoriser:validerReception')
            ->name('transferts.reception');
        Route::post('transferts/{transfert}/valider-reception', ValiderReceptionController::class)
            ->middleware('backoffice.autoriser:validerReception')
            ->name('transferts.valider-reception');
        Route::post('transferts/{transfert}/validation-admin', ValidationAdminController::class)
            ->middleware('backoffice.autoriser:deciderReceptionAdmin')
            ->name('transferts.validation-admin');
        Route::get('commissions', [CommissionsController::class, 'index'])
            ->middleware('backoffice.autoriser:logistique.read')
            ->name('commissions.index');
        Route::get('commissions/{commission}', [CommissionsController::class, 'show'])
            ->middleware('backoffice.autoriser:logistique.read')
            ->name('commissions.show');
    });
});

// ── Routes mobile ─────────────────────────────────────────────────────────────
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('v1/mobile')->group(function () {
        // Espace client ouvert à tout compte actif (ADR 0055) : aucune garde globale par rôle ou
        // par activité. Chaque contrôleur lit ses données depuis les activités du compte
        // (ClientIdentityResolver, ActivitesCompteResolver) : sans activité, réponse vide ou 404.
        // Nom volontairement distinct de 'client.dashboard' (page Inertia,
        // routes/web.php) : même nom sur deux routes différentes rend
        // route('client.dashboard') ambigu pour l'helper de nommage Laravel.
        Route::get('dashboard', DashboardController::class)
            ->name('client.dashboard.mine');
        Route::get('commissions', CommissionsCompteController::class)
            ->name('client.commissions.mine');
        Route::get('depenses/mine', DepensesController::class)
            ->name('client.depenses.mine');
        // Pièces remises vers les véhicules du propriétaire figé (ADR 0079, STK-067).
        Route::get('sorties-stock/mine', SortiesStockController::class)
            ->name('client.sorties-stock.mine');
        Route::get('activite', ActiviteController::class)
            ->name('client.activite.mine');
        Route::get('activite/{type}/{id}', ShowOperationController::class)
            ->whereIn('type', ['vente', 'logistique'])
            ->name('client.activite.show');
        Route::get('commandes/mine', IndexCommandeController::class)
            ->name('client.commandes.mine');
        Route::get('commandes/{commandeId}', ShowCommandeController::class)
            ->name('client.commandes.show');
        // Noms 'propositions-vehicules.*' (pas 'propositions.*') : routes/web.php a déjà
        // 'client.propositions.index'/'client.propositions.store' pour les pages Inertia —
        // même piège de collision que 'client.dashboard'/'client.profile' plus haut.
        Route::get('propositions-vehicules', IndexPropositionVehiculeController::class)
            ->name('client.propositions-vehicules.index');
        Route::post('propositions-vehicules', StorePropositionVehiculeController::class)
            ->name('client.propositions-vehicules.store');
        Route::get('vehicules/mine', VehiculesController::class)
            ->name('client.vehicules.mine');
        Route::get('vehicules/rattaches', VehiculesRattachesController::class)
            ->name('client.vehicules.rattaches');
        Route::get('vehicules/{vehiculeId}/commissions', VehiculeCommissionsController::class)
            ->name('client.vehicules.commissions');
        Route::get('vehicules/{vehiculeId}/frais', VehiculeFraisController::class)
            ->name('client.vehicules.frais');
        // Nom volontairement distinct de 'client.profile' (page Inertia,
        // routes/web.php) : même collision que 'client.dashboard' plus haut —
        // route('client.profile') résolvait vers cette route API (dernière
        // enregistrée), jamais vers la page Inertia, un piège pour tout futur
        // lien Ziggy côté frontend.
        Route::get('profile', ProfileController::class)
            ->name('client.profile.mine');
        Route::patch('profile', UpdateProfileController::class)
            ->name('client.profile.update');
        Route::patch('profile/notification-preferences', UpdateNotificationPreferencesController::class)
            ->name('client.profile.notification-preferences');
        // Espace parrain (ADR 0050) : le rattachement décide de l'accès à chaque requête (404 sans
        // parrain relié au compte).
        Route::prefix('parrain')->name('client.parrain.')->group(function () {
            Route::get('synthese', SyntheseParrainController::class)->name('synthese');
            Route::get('vehicules', VehiculesParrainController::class)->name('vehicules');
            Route::get('commissions', CommissionsParrainController::class)->name('commissions');
            Route::get('paiements', PaiementsParrainController::class)->name('paiements');
        });
        Route::post('push-token', PushTokenController::class)
            ->name('client.push-token');
        Route::post('auth/change-password', ChangePasswordController::class)
            ->name('client.change-password');
        Route::get('livraisons/scan/{reference}', ScanCommandeController::class)
            ->name('client.livraisons.scan');
        Route::post('contact', ContactController::class)
            ->name('client.contact');

        // Logistique livreur
        Route::prefix('livraisons-transferts')->name('client.logistique.')->group(function () {
            Route::get('/', MesLivraisonsController::class)
                ->name('index');
            Route::get('{transfert}', LivraisonDetailController::class)
                ->name('show');
            Route::post('{transfert}/demarrer-chargement', DemarrerChargementController::class)
                ->name('demarrer-chargement');
            Route::put('{transfert}/quantites-chargees', SaisirQuantitesChargeesController::class)
                ->name('quantites-chargees');
            Route::post('{transfert}/confirmer-depart', ConfirmerDepartController::class)
                ->name('confirmer-depart');
        });
        Route::prefix('notifications')->name('client.notifications.')->group(function () {
            Route::get('/', NotificationsIndexController::class)->name('index');
            Route::post('mark-all-read', MarkAllNotificationsReadController::class)->name('mark-all-read');
            Route::post('{id}/read', MarkNotificationReadController::class)->name('mark-read');
        });
        Route::prefix('web-push')->name('client.web-push.')->group(function () {
            Route::get('vapid-public-key', VapidPublicKeyController::class)->name('vapid-public-key');
            Route::post('subscriptions', StoreWebPushSubscriptionController::class)->name('subscriptions.store');
            Route::delete('subscriptions', DestroyWebPushSubscriptionController::class)->name('subscriptions.destroy');
        });
    });
    Route::get('gains/mine', GainsController::class)
        ->name('client.gains.mine');
    Route::get('livraisons/en-cours', LivraisonsEnCoursController::class)
        ->name('client.livraisons.en-cours');
});

// ── Recherche globale (web + mobile, un seul endpoint pour tous les profils) ──
Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::get('v1/search/global', GlobalSearchController::class)
        ->name('api.search.global');
});
