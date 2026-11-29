<?php

namespace App\Http\Controllers\Comptabilite;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Models\Absence;
use App\Models\AuditLog;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit\JournalActions;
use App\Support\Periodes\Periode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoriqueActionsController extends Controller
{
    /**
     * Entités dont le journal est exclu de l'historique comptable, quel que soit le module
     * renseigné dans les métadonnées. Une incidence future d'une absence sur la paie sera
     * journalisée par la paie, sur ses propres entités, sans motif ni commentaire.
     *
     * @return list<string>
     */
    private static function typesExclus(): array
    {
        return [(new Absence)->getMorphClass()];
    }

    public function index(Request $request): Response
    {
        abort_unless(auth()->user()->can('comptabilite.read'), 403);

        $orgId = auth()->user()->organization_id;

        $periode = Periode::depuisRequeteValidee($request);
        $module = $request->input('module', '');
        $eventCode = $request->input('event_code', '');
        $actorId = $request->input('actor_id', '');
        $siteId = $request->input('site_id', '');
        $search = trim((string) $request->input('search', ''));

        $query = AuditLog::where('organization_id', $orgId)
            ->whereNotIn('auditable_type', self::typesExclus())
            ->orderByDesc('created_at');

        $periode->appliquer($query, 'created_at');
        if ($eventCode !== '') {
            $query->where('event_code', $eventCode);
        }
        if ($actorId !== '') {
            $query->where('actor_id', $actorId);
        }
        if ($module !== '') {
            $query->whereJsonContains('meta->module', $module);
        }
        if ($siteId !== '') {
            $query->whereJsonContains('meta->site_id', $siteId);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('actor_name_snapshot', 'LIKE', "%{$search}%")
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(`meta`, '$.description')) LIKE ?", ["%{$search}%"])
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(`meta`, '$.module')) LIKE ?", ["%{$search}%"]);
            });
        }

        $logs = $query->paginate(30)->withQueryString();

        // `name` est un accesseur (prenom+nom via Personne), pas une colonne physique de
        // `users` — tri en collection après eager-load, pas de ->orderBy('name') en SQL.
        $acteurs = User::with('personne')
            ->where('organization_id', $orgId)
            ->get(['id', 'personne_id'])
            ->sortBy('name')
            ->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])
            ->values();

        $eventCodes = collect(AuditEvent::cases())
            ->map(fn ($e) => ['value' => $e->value, 'label' => $e->label()])
            ->values();

        $modules = collect(JournalActions::MODULES)
            ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
            ->values();

        $sites = Site::where('organization_id', $orgId)
            ->orderBy('nom')
            ->get(['id', 'nom'])
            ->map(fn ($s) => ['value' => $s->id, 'label' => $s->nom])
            ->values();

        return Inertia::render('Comptabilite/Historique', [
            'logs' => $logs->through(fn (AuditLog $log) => self::transformLog($log)),
            'filters' => [...$periode->valeursFiltre(), ...compact('module', 'eventCode', 'actorId', 'siteId', 'search')],
            'acteurs' => $acteurs,
            'event_codes' => $eventCodes,
            'modules' => $modules,
            'sites' => $sites,
        ]);
    }

    public function entite(Request $request): JsonResponse
    {
        $user = auth()->user();
        $module = $request->input('module', '');

        $allowed = match ($module) {
            'depenses' => $user->can('depenses.read') || $user->can('comptabilite.read'),
            default => $user->can('comptabilite.read'),
        };
        abort_unless($allowed, 403);

        $orgId = $user->organization_id;
        $auditableType = $request->input('auditable_type', '');
        $auditableId = $request->input('auditable_id', '');
        $periode = Periode::depuisRequeteValidee($request);
        $siteIds = array_values(array_filter((array) $request->input('site_ids', [])));

        abort_if($auditableType === '' || $auditableId === '', 400);
        // Historique d'une absence : seulement depuis le module RH (absences.historique).
        abort_if(in_array($auditableType, self::typesExclus(), true), 403);

        $query = AuditLog::where('organization_id', $orgId)
            ->where('auditable_type', $auditableType)
            ->where('auditable_id', $auditableId)
            ->orderByDesc('created_at');

        if ($module !== '') {
            $query->whereJsonContains('meta->module', $module);
        }

        $periode->appliquer($query, 'created_at');

        if (! empty($siteIds)) {
            $query->where(function ($q) use ($siteIds) {
                foreach ($siteIds as $siteId) {
                    $q->orWhereJsonContains('meta->site_id', $siteId);
                }
            });
        }

        $logs = $query->limit(50)->get()->map(fn (AuditLog $log) => self::transformLog($log));

        return response()->json($logs);
    }

    /** Mise en forme d'une ligne de journal : App\Support\Audit\JournalActions (partagée avec les historiques RH). */
    public static function transformLog(AuditLog $log): array
    {
        return JournalActions::transformLog($log);
    }
}
