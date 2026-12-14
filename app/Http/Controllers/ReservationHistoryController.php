<?php

namespace App\Http\Controllers;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Support\RequestStatusSummary;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Reservation History, shared by every role (one controller, one view). FIX-03-DEC:
 * the records each role may see are unchanged (requestor: own; venue/equipment
 * custodian: assigned venues/equipment; Supply Office and administrators: all; IGP:
 * outsider reservations); the page adds a role context (description, summary cards,
 * relevant columns and filters), separate empty states, and loading/error states.
 */
class ReservationHistoryController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request)
    {
        $user = $request->user();
        $context = $this->context($user);
        $filtersActive = $request->filled('search') || $request->filled('year') || $request->filled('venue')
            || $request->filled('category') || $request->filled('equipment_status');

        try {
            $query = $this->scopedQuery($user, $context);

            // Every completed reservation this role may see (before search and filters).
            $all = (clone $query)->get()
                ->filter(fn (FacilityRequest $reservation): bool => $reservation->isReservationComplete())
                ->values();

            // Search (reference number, activity, venue...): the shared rule, within the role scope.
            $results = $all;
            $search = trim((string) $request->input('search', ''));
            if ($search !== '') {
                $searchQuery = clone $query;
                \App\Support\RequestSearch::apply($searchQuery, $search);
                $matchingIds = $searchQuery->pluck('facility_requests.id')->map(fn ($id) => (int) $id)->all();
                $results = $results->filter(fn (FacilityRequest $r): bool => in_array((int) $r->id, $matchingIds, true))->values();
            }
            $results = $this->applyFilters($results, $request);

            $page = LengthAwarePaginator::resolveCurrentPage();
            $reservations = new LengthAwarePaginator(
                $results->forPage($page, self::PER_PAGE)->values(),
                $results->count(),
                self::PER_PAGE,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            );

            return view('history.index', [
                'context' => $context,
                'reservations' => $reservations,
                'summary' => $this->summary($all, $context),
                'hasAnyHistory' => $all->isNotEmpty(),
                'filtersActive' => $filtersActive,
                'years' => $this->years($all),
                'venues' => $all->flatMap(fn (FacilityRequest $r): array => $r->getVenueNames())
                    ->unique(fn (string $v): string => mb_strtolower($v))->sort()->values(),
                'loadError' => false,
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->view('history.index', [
                'context' => $context,
                'reservations' => new LengthAwarePaginator([], 0, self::PER_PAGE),
                'summary' => [],
                'hasAnyHistory' => false,
                'filtersActive' => $filtersActive,
                'years' => collect(),
                'venues' => collect(),
                'loadError' => true,
            ], 500);
        }
    }

    /** What this role sees and how the page describes it. */
    private function context(User $user): array
    {
        if ($user->isAdmin()) {
            return [
                'role' => 'supply',
                'description' => $user->isSystemAdmin()
                    ? 'All completed reservations in PITFR-RMS, for administrative review and reporting.'
                    : 'All completed reservations handled by the PIT Supply Office, internal and outsider.',
                'columns' => ['requester', 'category', 'equipment'],
                'empty' => 'No reservation has been completed yet. Reservations appear here after the event ends and borrowed equipment is returned.',
                'venueNames' => collect(), 'equipmentNames' => collect(),
            ];
        }
        if ($user->isIgp()) {
            return [
                'role' => 'igp',
                'description' => 'Completed outsider (IGP) reservations.',
                'columns' => ['requester'],
                'empty' => 'No outsider reservation has been completed yet.',
                'venueNames' => collect(), 'equipmentNames' => collect(),
            ];
        }
        if ($user->isCustodian()) {
            $venueNames = Venue::query()->where('custodian_id', $user->id)->pluck('name');
            $equipmentNames = Equipment::query()
                ->where('custodian_id', $user->id)
                ->orWhereJsonContains('authorized_custodian_ids', (string) $user->id)
                ->orWhereJsonContains('authorized_custodian_ids', (int) $user->id)
                ->pluck('name');
            $assigned = collect([
                $venueNames->isNotEmpty() ? 'facilities: ' . $venueNames->implode(', ') : null,
                $equipmentNames->isNotEmpty() ? 'equipment: ' . $equipmentNames->implode(', ') : null,
            ])->filter()->implode('; ');

            return [
                'role' => 'custodian',
                'description' => 'Completed reservations that used your assigned ' . ($assigned !== '' ? $assigned : 'facilities or equipment') . '.',
                'columns' => ['requester', 'assignment', 'equipment'],
                'empty' => $venueNames->isEmpty() && $equipmentNames->isEmpty()
                    ? 'No facility or equipment is assigned to you, so there is no reservation history to show.'
                    : 'No completed reservation has used your assigned facilities or equipment yet.',
                'venueNames' => $venueNames, 'equipmentNames' => $equipmentNames,
            ];
        }

        return [
            'role' => 'requestor',
            'description' => 'Your completed reservations. A reservation appears here after the event ends and any borrowed equipment is returned.',
            'columns' => ['equipment'],
            'empty' => 'You have no completed reservations yet. They appear here after the event ends and any borrowed equipment is returned.',
            'venueNames' => collect(), 'equipmentNames' => collect(),
        ];
    }

    /** Role-based visibility (unchanged rules). */
    private function scopedQuery(User $user, array $context)
    {
        $query = FacilityRequest::query()
            ->with(['requestVenues', 'requester:id,name,requestor_type,department,office_or_organization'])
            ->where(function ($dateRange): void {
                $today = now()->toDateString();
                $dateRange->whereDate('end_date', '<=', $today)
                    ->orWhere(function ($legacyRange) use ($today): void {
                        $legacyRange->whereNull('end_date')
                            ->whereDate('start_date', '<=', $today);
                    })
                    ->orWhereHas('requestVenues', function ($venueRange) use ($today): void {
                        $venueRange->where(function ($scheduleRange) use ($today): void {
                            $scheduleRange->whereDate('end_date', '<=', $today)
                                ->orWhere(function ($legacyVenueRange) use ($today): void {
                                    $legacyVenueRange->whereNull('end_date')
                                        ->whereDate('start_date', '<=', $today);
                                });
                        });
                    });
            })
            ->whereIn('status', ['approved', 'completed'])
            ->orderByDesc('start_date')
            ->orderByDesc('start_time');

        match ($context['role']) {
            'supply' => null,
            'igp' => $query->whereHas('requester', fn ($requester) => $requester->where('requestor_type', 'outsider')),
            'custodian' => $query->where(function ($assignedRequests) use ($context): void {
                foreach ($context['venueNames'] as $name) {
                    $assignedRequests->orWhere(fn ($match) => $match->matchesVenue($name));
                }
                foreach ($context['equipmentNames'] as $name) {
                    $assignedRequests->orWhere(fn ($match) => $match->matchesEquipment($name));
                }
                if ($context['venueNames']->isEmpty() && $context['equipmentNames']->isEmpty()) {
                    $assignedRequests->whereRaw('1 = 0');
                }
            }),
            default => $query->where('requested_by_id', $user->id),
        };

        return $query;
    }

    private function applyFilters(Collection $results, Request $request): Collection
    {
        if ($request->filled('year')) {
            $year = (int) $request->input('year');
            $results = $results->filter(fn (FacilityRequest $r): bool => in_array($year, $this->reservationYears($r), true));
        }
        if ($request->filled('venue')) {
            $venue = mb_strtolower(trim((string) $request->input('venue')));
            $results = $results->filter(fn (FacilityRequest $r): bool => collect($r->getVenueNames())
                ->contains(fn (string $name): bool => mb_strtolower($name) === $venue));
        }
        if (in_array($request->input('category'), ['internal', 'outsider'], true)) {
            $outsider = $request->input('category') === 'outsider';
            $results = $results->filter(fn (FacilityRequest $r): bool => (($r->requester?->requestor_type) === 'outsider') === $outsider);
        }
        if (in_array($request->input('equipment_status'), ['with_equipment', 'issues'], true)) {
            $issuesOnly = $request->input('equipment_status') === 'issues';
            $results = $results->filter(function (FacilityRequest $r) use ($issuesOnly): bool {
                $equipment = RequestStatusSummary::equipment($r);

                return $issuesOnly ? in_array($equipment['label'], ['Missing', 'Damaged'], true) : $equipment['applicable'];
            });
        }
        if ($request->input('sort') === 'oldest') {
            $results = $results->sortBy(fn (FacilityRequest $r): string => $r->getRequestedStartDateTime()->toDateTimeString());
        }

        return $results->values();
    }

    /** @return list<int> */
    private function reservationYears(FacilityRequest $reservation): array
    {
        return collect($reservation->getVenueNames())
            ->map(fn (string $venueName): ?int => ($start = $reservation->getVenueSchedule($venueName)['start_date']) ? (int) substr($start, 0, 4) : null)
            ->filter()->unique()->values()->all();
    }

    private function years(Collection $all): Collection
    {
        return $all->flatMap(fn (FacilityRequest $r): array => $this->reservationYears($r))->unique()->sortDesc()->values();
    }

    /** Role-relevant summary cards (counts over every record the role may see). */
    private function summary(Collection $all, array $context): array
    {
        $year = now()->year;
        $thisYear = $all->filter(fn (FacilityRequest $r): bool => in_array($year, $this->reservationYears($r), true))->count();
        $withEquipment = $all->filter(fn (FacilityRequest $r): bool => $r->getAdditionalEquipmentQuantities() !== [])->count();
        $issues = $all->filter(fn (FacilityRequest $r): bool => in_array(RequestStatusSummary::equipment($r)['label'], ['Missing', 'Damaged'], true))->count();

        return match ($context['role']) {
            'supply' => [
                ['label' => 'Completed reservations', 'value' => $all->count()],
                ['label' => 'Completed in ' . $year, 'value' => $thisYear],
                ['label' => 'Outsider (IGP) reservations', 'value' => $all->filter(fn (FacilityRequest $r): bool => $r->requester?->requestor_type === 'outsider')->count()],
                ['label' => 'Equipment issues recorded', 'value' => $issues],
            ],
            'igp' => [
                ['label' => 'Completed outsider reservations', 'value' => $all->count()],
                ['label' => 'Completed in ' . $year, 'value' => $thisYear],
                ['label' => 'Clients served', 'value' => $all->map(fn (FacilityRequest $r) => mb_strtolower(trim((string) ($r->organization_name ?: $r->requester?->office_or_organization ?: $r->requested_by_id))))->unique()->count()],
            ],
            'custodian' => [
                ['label' => 'Completed reservations', 'value' => $all->count()],
                ['label' => 'Completed in ' . $year, 'value' => $thisYear],
                ['label' => 'With borrowed equipment', 'value' => $withEquipment],
                ['label' => 'Equipment issues recorded', 'value' => $issues],
            ],
            default => [
                ['label' => 'Completed reservations', 'value' => $all->count()],
                ['label' => 'Completed in ' . $year, 'value' => $thisYear],
                ['label' => 'With borrowed equipment', 'value' => $withEquipment],
            ],
        };
    }
}
