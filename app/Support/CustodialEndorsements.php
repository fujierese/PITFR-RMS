<?php

namespace App\Support;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;

/**
 * FIX-004-DEC11: the Custodial Endorsement Summary of one reservation, grouped by custodian user ID.
 *
 * Each custodian appears once, with every responsibility they hold on THIS reservation (venue and/or
 * equipment) and the individual status of each venue / equipment item. Equipment rows come from
 * FacilityRequest::getRequiredEquipmentEndorsements(), the same records that decide the Equipment
 * Review stage, so the summary and the workflow progress cannot disagree. Nothing is merged or
 * rewritten: the underlying endorsement records are only read.
 */
final class CustodialEndorsements
{
    public const VENUE = 'Facility Custodian';
    public const EQUIPMENT = 'Equipment Custodian';

    /**
     * @return list<array{user_id: int|null, name: string, roles: array<string, list<array{label: string, status: string, note: ?string}>>, role_status: array<string, string>, status: string}>
     */
    public static function groups(FacilityRequest $request): array
    {
        $groups = [];
        $add = function (?User $user, string $role, string $label, string $status, ?string $note = null) use (&$groups): void {
            $key = $user ? 'u' . $user->id : 'unassigned';
            $groups[$key] ??= [
                'user_id' => $user?->id,
                'name' => $user?->name ?? 'No custodian assigned',
                'roles' => [],
            ];
            $groups[$key]['roles'][$role][] = ['label' => $label, 'status' => $status, 'note' => $note];
        };

        // Venue endorsements: one per reserved venue, by that venue's custodian.
        $venueNames = $request->getVenueNames();
        if ($venueNames !== []) {
            $venues = Venue::query()->with('custodian')->get()
                ->keyBy(fn (Venue $venue) => mb_strtolower(trim((string) $venue->name)));
            foreach ($venueNames as $venueName) {
                $venue = $venues->get(mb_strtolower(trim((string) $venueName)));
                if (! $venue || ! $venue->custodian) {
                    continue;
                }
                $add($venue->custodian, self::VENUE, (string) $venueName, self::venueStatus($request, (string) $venueName));
            }
        }

        // Equipment endorsements: only items in this reservation that require one.
        $rows = $request->getRequiredEquipmentEndorsements();
        $ids = array_values(array_unique(array_merge(...array_map(fn ($row) => $row['custodian_ids'], $rows ?: [['custodian_ids' => []]]))));
        $users = $ids !== [] ? User::query()->whereIn('id', $ids)->get()->keyBy('id') : collect();
        foreach ($rows as $row) {
            $label = $row['item'] . ($row['source'] === 'venue' ? ' (provided with facility)' : '');
            if ($row['custodian_ids'] === []) {
                $add(null, self::EQUIPMENT, $label, 'unassigned', 'The Supply Office must assign an Equipment Custodian.');
                continue;
            }
            foreach ($row['custodian_ids'] as $custodianId) {
                $user = $users->get($custodianId);
                if (! $user) {
                    continue;
                }
                $own = $row['statuses'][$custodianId] ?? 'pending';
                $note = null;
                if ($own !== 'approved' && $row['status'] === 'approved' && $row['approved_by'] !== null) {
                    // Alternates share an item; another authorized custodian already endorsed it.
                    $own = 'approved';
                    $note = 'Endorsed by ' . ($users->get($row['approved_by'])?->name ?? 'another authorized custodian');
                }
                $add($user, self::EQUIPMENT, $label, $own, $note);
            }
        }

        foreach ($groups as &$group) {
            $group['role_status'] = [];
            foreach ($group['roles'] as $role => $items) {
                $group['role_status'][$role] = self::overall(array_column($items, 'status'));
            }
            $group['status'] = self::overall(array_values($group['role_status']));
        }
        unset($group);

        // Venue custodians first, then equipment custodians, unassigned last; stable by name.
        $groups = array_values($groups);
        usort($groups, function (array $a, array $b): int {
            $rank = fn (array $g) => $g['user_id'] === null ? 2 : (isset($g['roles'][self::VENUE]) ? 0 : 1);

            return [$rank($a), $a['name']] <=> [$rank($b), $b['name']];
        });

        return $groups;
    }

    /**
     * One row per custodian and responsibility, for code that only needs a name and a status.
     *
     * @return \Illuminate\Support\Collection<int, array{user_id: int|null, name: string, resource_type: string, status: string}>
     */
    public static function flat(array $groups): \Illuminate\Support\Collection
    {
        $rows = [];
        foreach ($groups as $group) {
            foreach ($group['role_status'] as $role => $status) {
                $rows[] = [
                    'user_id' => $group['user_id'],
                    'name' => $group['name'],
                    'resource_type' => $role === self::VENUE ? 'Facility custodian' : 'Equipment custodian',
                    'status' => $status,
                ];
            }
        }

        return collect($rows);
    }

    /** Pending while anything is pending; approved only when everything is approved. */
    public static function overall(array $statuses): string
    {
        return match (true) {
            $statuses === [] => 'pending',
            in_array('rejected', $statuses, true) => 'rejected',
            in_array('revision_requested', $statuses, true) => 'revision_requested',
            in_array('needs_reschedule', $statuses, true) => 'needs_reschedule',
            array_diff($statuses, ['approved']) !== [] => 'pending',
            default => 'approved',
        };
    }

    private static function venueStatus(FacilityRequest $request, string $venueName): string
    {
        if ($request->venue_status === 'approved') {
            return 'approved';
        }
        if (FacilityRequest::venueVerificationEnabled() && $request->venueConfirmation($venueName) !== null) {
            return 'approved';
        }

        return in_array($request->venue_status, ['rejected', 'needs_reschedule'], true) ? $request->venue_status : 'pending';
    }
}
