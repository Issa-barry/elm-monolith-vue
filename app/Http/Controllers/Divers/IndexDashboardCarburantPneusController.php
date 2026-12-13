<?php

namespace App\Http\Controllers\Divers;

use App\Http\Controllers\Controller;
use App\Models\Depense;
use App\Services\Depenses\AnomaliesRavitaillementService;
use App\Services\Depenses\FrequenceRavitaillementService;
use App\Services\Depenses\TableauDeBordCarburantPneusService;
use App\Support\Depenses\SuiviCarburantPneus;
use App\Support\Periodes\Periode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tableau de bord Stat-Carburant & Pneus (docs/tableau-de-bord-carburant-pneus.md) : même droit de
 * lecture (`depenses.read`) et même périmètre (DepensePerimetre) que la liste des dépenses. Trois
 * filtres : la période, l'agence et le véhicule (sections par véhicule seulement).
 *
 * Chaque section et chaque historique est une propriété calculée à la demande : la pagination d'un
 * historique (`page_<section>`) ne recharge que lui.
 */
class IndexDashboardCarburantPneusController extends Controller
{
    public function __invoke(
        Request $request,
        TableauDeBordCarburantPneusService $tableauDeBord,
        FrequenceRavitaillementService $frequence,
        AnomaliesRavitaillementService $anomalies,
    ): Response {
        $this->authorize('viewAny', Depense::class);
        $user = $request->user();

        $periode = Periode::depuisRequeteValidee($request, 'ce_mois', TableauDeBordCarburantPneusService::PERIODES);

        // Agence et véhicule ne sont jamais crus sur parole : ils doivent faire partie des choix
        // proposés à l'utilisateur, sinon la requête est refusée avec un message.
        $agences = $tableauDeBord->agencesProposees($user);
        $vehicules = $tableauDeBord->vehiculesProposes($user);
        $pages = [...array_map(fn (string $s) => "page_{$s}", SuiviCarburantPneus::sections()), 'page_intervalles', 'page_anomalies'];
        $filtres = $request->validate([
            'site_id' => ['nullable', 'string', Rule::in(array_column($agences, 'value'))],
            'vehicule_id' => ['nullable', 'string', Rule::in(array_column($vehicules, 'value'))],
            ...array_fill_keys($pages, ['nullable', 'integer', 'min:1']),
        ], [
            'site_id.in' => 'Agence inconnue ou hors de votre périmètre.',
            'vehicule_id.in' => 'Véhicule inconnu.',
        ]);
        $agence = $filtres['site_id'] ?? null;
        $vehicule = $filtres['vehicule_id'] ?? null;

        $types = $tableauDeBord->typesSuivis((string) $user->organization_id);
        $maintenant = CarbonImmutable::now();

        $props = [
            'periode' => [...$periode->pourFront(TableauDeBordCarburantPneusService::PERIODES), 'libelle' => $periode->libelle()],
            'agences' => $agences,
            'agence' => $agence,
            'vehicules' => $vehicules,
            'vehicule' => $vehicule,
            'perimetre_limite' => ! $tableauDeBord->voitToutesLesAgences($user),
        ];

        foreach (SuiviCarburantPneus::sections() as $section) {
            $props[$section] = fn () => $tableauDeBord->section($user, $section, $types[$section], $periode, $agence, $vehicule, $maintenant);
            $props["historique_{$section}"] = fn () => $tableauDeBord->historique(
                $user, $section, $types[$section], $periode, $agence, $vehicule, (int) ($filtres["page_{$section}"] ?? 1),
            );
        }

        // Fréquence de ravitaillement du véhicule choisi (FREQ-001 à FREQ-008) : sans filtre agence,
        // calculée une fois par requête ; la pagination de l'historique des intervalles ne renvoie
        // qu'elle. Hors droits ou hors périmètre, l'état seul, sans aucun chiffre.
        $typesCarburant = array_merge(...array_column($types[SuiviCarburantPneus::CARBURANT], 'ids'));
        $props['frequence'] = fn () => $vehicule === null
            ? null
            : $frequence->statistiques($user, $vehicule, $typesCarburant, $periode, $maintenant);
        $props['frequence_intervalles'] = fn () => $vehicule === null
            ? null
            : $frequence->intervalles($user, $vehicule, $typesCarburant, $periode, (int) ($filtres['page_intervalles'] ?? 1), $maintenant);

        // Anomalies de ravitaillement (docs/anomalies-ravitaillement.md) : compteur partagé de la
        // règle DEPCARB-009, une seule évaluation par requête ; la pagination du détail ne renvoie
        // que lui. Sans les droits D3, l'état seul.
        $props['anomalies'] = fn () => $anomalies->statistiques($user, $periode, $agence, $vehicule);
        $props['anomalies_detail'] = fn () => $anomalies->detail($user, $periode, $agence, $vehicule, (int) ($filtres['page_anomalies'] ?? 1));

        return Inertia::render('DashboardCarburantPneus', $props);
    }
}
