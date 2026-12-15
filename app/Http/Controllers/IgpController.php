<?php

namespace App\Http\Controllers;

use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Http\Controllers\Concerns\ManagesAccountSettings;
use App\Models\FacilityRequest;
use App\Models\Venue;
use App\Notifications\NewFacilityRequestNotification;
use App\Notifications\RequestStatusChanged;
use Illuminate\Support\Facades\Notification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class IgpController extends Controller
{
    use ManagesAccountSettings;

    /**
     * B.2: IGP dashboard. IGP reviews outsider inquiries, forwards them to the venue
     * custodian and coordinates requirements after Supply Office approval. IGP cannot
     * approve, reject, endorse or give Final Approval to a reservation.
     */
    public function index(Request $request)
    {
        // Part 4: four Reservation Management sections (see App\Support\IgpInquiries).
        $requests = \App\Support\IgpInquiries::all();
        // Additional Enhancements, search: the same rule, limited to outsider requests IGP handles.
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $requests = $requests
                ->filter(fn (FacilityRequest $item): bool => \App\Support\RequestSearch::matches($item, $search))
                ->values();
        }
        $groups = \App\Support\IgpInquiries::grouped($requests);
        $counts = \App\Support\IgpInquiries::counts($search === '' ? $groups : null);
        $section = (string) $request->query('section', '');
        if (! array_key_exists($section, \App\Support\IgpInquiries::SECTIONS)) {
            $section = '';
        }

        return view('igp.index', compact('groups', 'counts', 'section', 'search'));
    }

    /** B.2: forward a reviewed inquiry to the designated venue custodian. */
    public function forward(Request $request, FacilityRequest $facilityRequest)
    {
        $validated = $request->validate([
            'igp_review_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $igp = $request->user();

        $facilityRequest = DB::transaction(function () use ($facilityRequest, $validated, $igp): FacilityRequest {
            $locked = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            abort_unless(
                in_array($locked->outsider_stage, ['submitted', 'igp_review'], true) && $locked->status === 'pending',
                409,
                'This inquiry is no longer waiting for IGP review.'
            );
            $notes = trim((string) ($validated['igp_review_notes'] ?? ''));
            $locked->forceFill([
                'outsider_stage' => 'custodian_review',
                'igp_review_notes' => $notes !== '' ? $notes : null,
                'igp_forwarded_by_id' => $igp->getKey(),
                'igp_forwarded_at' => now(),
            ])->save();
            $locked->addHistory(
                'igp_forwarded_to_custodian',
                'IGP (' . $igp->name . ') reviewed the inquiry and forwarded it to the facility custodian.' . ($notes !== '' ? ' Notes: ' . $notes : ''),
                $igp->getKey()
            );

            return $locked;
        });

        $custodianIds = Venue::query()->whereIn('name', $facilityRequest->getVenueNames())->pluck('custodian_id')->filter()->unique();
        foreach (User::query()->whereIn('id', $custodianIds)->get() as $custodian) {
            $custodian->notify(new NewFacilityRequestNotification($facilityRequest, $igp->name . ' - IGP'));
        }
        $facilityRequest->requester?->notify(new RequestStatusChanged($facilityRequest, 'outsider_inquiry_forwarded', '', $igp->name . ' - IGP'));

        return back()->with('success', 'Inquiry forwarded to the facility custodian.');
    }

    /** B.5: after Supply Office approval, IGP tells the client the requirements. */
    /** DEC15-001 §3: optional requirements deadline; until then internal requests cannot book the slot. */
    private function holdRules(FacilityRequest $facilityRequest): array
    {
        $rules = ['nullable', 'date', 'after_or_equal:today'];
        if ($facilityRequest->start_date) {
            $rules[] = 'before_or_equal:' . $facilityRequest->start_date->toDateString();
        }

        return $rules;
    }

    private const HOLD_MESSAGES = [
        'outsider_hold_until.date' => 'Enter a valid date for the requirements deadline.',
        'outsider_hold_until.after_or_equal' => 'The requirements deadline cannot be in the past.',
        'outsider_hold_until.before_or_equal' => 'The requirements deadline must be on or before the reservation date.',
    ];

    /**
     * DEC15-001 §3: after the PIT Supply Office Admin's Final Approval (subject to requirements),
     * IGP sends the Request Letter submission instructions and may hold the schedule.
     */
    public function startCoordination(Request $request, FacilityRequest $facilityRequest)
    {
        $validated = $request->validate([
            'igp_coordination_notes' => ['required', 'string', 'max:3000'],
            'outsider_hold_until' => $this->holdRules($facilityRequest),
        ], [
            'igp_coordination_notes.required' => 'Write the Request Letter submission instructions and any other requirements for the client.',
        ] + self::HOLD_MESSAGES);
        $igp = $request->user();

        $facilityRequest = DB::transaction(function () use ($facilityRequest, $validated, $igp): FacilityRequest {
            $locked = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            abort_unless($locked->outsider_stage === 'approved' && $locked->status === 'pending', 409, 'This inquiry is not waiting for IGP coordination.');
            $hold = ! empty($validated['outsider_hold_until']) ? \Carbon\Carbon::parse($validated['outsider_hold_until'])->endOfDay() : null;
            $locked->forceFill([
                'outsider_stage' => 'igp_coordination',
                'igp_coordination_notes' => trim($validated['igp_coordination_notes']),
                'igp_coordination_started_at' => now(),
                'outsider_hold_until' => $hold,
            ])->save();
            $locked->addHistory(
                'igp_coordination_started',
                'IGP (' . $igp->name . ') sent the Request Letter requirements to the client: ' . trim($validated['igp_coordination_notes'])
                    . ($hold ? ' Schedule held until ' . $hold->format('M j, Y') . '.' : ' No schedule hold.'),
                $igp->getKey()
            );

            return $locked;
        });

        $facilityRequest->requester?->notify(new RequestStatusChanged($facilityRequest, 'outsider_requirements_sent', $facilityRequest->igp_coordination_notes, $igp->name . ' - IGP'));

        return back()->with('success', 'Request Letter requirements sent to the client.'
            . ($facilityRequest->outsider_hold_until ? ' The schedule is held until ' . $facilityRequest->outsider_hold_until->format('M j, Y') . '.' : ''));
    }

    /** DEC15-001 §3: IGP sets, changes or removes the schedule hold during coordination. */
    public function updateHold(Request $request, FacilityRequest $facilityRequest)
    {
        $validated = $request->validate(['outsider_hold_until' => $this->holdRules($facilityRequest)], self::HOLD_MESSAGES);
        $igp = $request->user();

        $facilityRequest = DB::transaction(function () use ($facilityRequest, $validated, $igp): FacilityRequest {
            $locked = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            abort_unless($locked->outsider_stage === 'igp_coordination' && $locked->status === 'pending', 409, 'The schedule hold can only be changed during IGP coordination.');
            $hold = ! empty($validated['outsider_hold_until']) ? \Carbon\Carbon::parse($validated['outsider_hold_until'])->endOfDay() : null;
            $locked->forceFill(['outsider_hold_until' => $hold])->save();
            $locked->addHistory(
                'outsider_hold_updated',
                'IGP (' . $igp->name . ') ' . ($hold ? 'set the schedule hold until ' . $hold->format('M j, Y') . '.' : 'removed the schedule hold.'),
                $igp->getKey()
            );

            return $locked;
        });

        return back()->with('success', $facilityRequest->outsider_hold_until
            ? 'The schedule is held until ' . $facilityRequest->outsider_hold_until->format('M j, Y') . '.'
            : 'The schedule hold was removed.');
    }

    /**
     * DEC15-001 §3 / §5: IGP records the Request Letter and other requirements as completed
     * and verified; a reservation the Admin already approved becomes Confirmed. (Inquiries
     * approved under the earlier order still go to the Supply Office for confirmation.)
     */
    public function reportRequirements(Request $request, FacilityRequest $facilityRequest)
    {
        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ], [
            'notes.required' => 'Describe the Request Letter and any other requirements you received and verified.',
        ]);
        $igp = $request->user();

        if ($facilityRequest->outsiderFinalApprovalGranted()) {
            app(\App\Services\OutsiderReservations::class)->confirmAfterRequirements($facilityRequest, $igp, trim($validated['notes']));

            return back()->with('success', 'Requirements verified. The reservation is now Confirmed and the client has been notified.');
        }

        DB::transaction(function () use ($facilityRequest, $validated, $igp): void {
            $locked = FacilityRequest::query()->lockForUpdate()->findOrFail($facilityRequest->id);
            abort_unless($locked->outsider_stage === 'igp_coordination' && $locked->status === 'pending', 409, 'This inquiry is not in IGP coordination.');
            $locked->forceFill(['igp_requirements_reported_at' => now()])->save();
            $locked->addHistory(
                'igp_requirements_reported',
                'IGP (' . $igp->name . ') reported the client\'s requirements as completed: ' . trim($validated['notes']) . ' The Supply Office confirms the reservation.',
                $igp->getKey()
            );
        });

        Notification::send(
            User::query()->withAnyRole(['admin', 'supply_office'])->get(),
            new RequestStatusChanged($facilityRequest->fresh(), 'outsider_requirements_reported', trim($validated['notes']), $igp->name . ' - IGP')
        );

        return back()->with('success', 'The Supply Office has been told the requirements are complete.');
    }

    public function settings()
    {
        return view('igp.settings', [
            'user' => Auth::user(),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $validated = $request->validate([
            'surname' => ['nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'contact_number' => ['nullable', 'string', 'max:255'],
        ]);

        $user->fill($validated);
        $user->name = User::formatFullName(
            $validated['surname'] ?? $user->surname,
            $validated['first_name'] ?? $user->first_name,
            $validated['middle_name'] ?? $user->middle_name,
            $validated['suffix'] ?? $user->suffix,
        );
        $user->save();

        return redirect()->route('igp.settings')->with('success', 'Profile updated successfully.');
    }

    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ]);
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();
        $user->tokens()->delete();
        $this->notifyPasswordChanged($user);

        return redirect()->route('igp.settings')->with('success', 'Password updated successfully.');
    }

    public function updateNotificationPreferences(Request $request)
    {
        return $this->saveNotificationPreferences($request, 'igp.settings');
    }

    public function updateSignature(Request $request)
    {
        return $this->saveSignature($request, 'igp.settings');
    }
}
