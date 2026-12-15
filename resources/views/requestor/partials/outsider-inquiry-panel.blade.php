{{-- B: outsider reservation inquiry status, details and the actions each role may take. --}}
@php
    $viewer = auth()->user();
    $stage = $request->outsider_stage;
    // DEC15-001 §5: Submitted (incl. IGP intake) → Facility Verification → Supply Office
    // Availability Verification → Final Approval → IGP Coordination → Confirmed.
    // Index of the current step (all earlier steps are done; 6 = everything done).
    $stageIndex = match ($stage) {
        'submitted', 'igp_review' => 0,
        'custodian_review' => 1,
        'endorsed', 'not_endorsed' => 2,
        'availability_verified' => 3,
        // Older inquiries in coordination without a Final Approval still end with it.
        'approved', 'igp_coordination' => $request->outsiderFinalApprovalGranted() ? 4 : 3,
        'confirmed' => 6,
        default => false,
    };
    $steps = [
        ['Submitted', 0],
        ['Facility Verification', 1],
        ['Supply Office Availability Verification', 2],
        ['Final Approval', 3],
        ['IGP Coordination', 4],
        ['Confirmed', 5],
    ];
    $holdMax = $request->start_date?->format('Y-m-d');
    $holdMin = now()->format('Y-m-d');
    $isClosed = in_array($stage, ['rejected', 'cancelled'], true);
    $isViewerIgp = $viewer?->isIgp();
    $isViewerSupplyOffice = $viewer?->isAdmin();
@endphp
<section aria-labelledby="outsider-inquiry-heading" class="mb-6 rounded-[28px] border border-sky-200 bg-white p-6 shadow-sm">
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 pb-4">
        <div>
            <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-sky-700">Outsider reservation inquiry</p>
            <h2 id="outsider-inquiry-heading" class="mt-1 text-lg font-semibold text-slate-900">{{ $request->outsiderStageLabel() }}</h2>
            @if($request->status === 'needs_reschedule')
                <p class="mt-1 text-sm text-amber-800">The Supply Office asked for an alternative facility or schedule.</p>
            @endif
        </div>
        <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $isClosed ? 'bg-red-100 text-red-800' : ($stage === 'confirmed' ? 'bg-emerald-100 text-emerald-800' : 'bg-sky-100 text-sky-800') }}">
            {{ $request->outsiderStageLabel() }}
        </span>
    </div>

    @unless($isClosed)
        <ol class="mt-4 grid gap-2 text-xs sm:grid-cols-6" aria-label="Inquiry progress">
            @foreach($steps as [$label, $index])
                @php $state = $stageIndex === false ? 'todo' : ($index < $stageIndex ? 'done' : ($index === $stageIndex ? 'current' : 'todo')); @endphp
                <li class="rounded-xl border px-2 py-2 text-center font-medium {{ $state === 'done' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : ($state === 'current' ? 'border-sky-300 bg-sky-50 text-sky-900' : 'border-slate-200 bg-slate-50 text-slate-500') }}" @if($state === 'current') aria-current="step" @endif>
                    {{ $label }}
                </li>
            @endforeach
        </ol>
    @endunless

    <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            <dt class="text-xs font-medium text-slate-500">Organization / Client</dt>
            <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->organization_name ?: ($request->requester?->office_or_organization ?: 'Individual') }}</dd>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            <dt class="text-xs font-medium text-slate-500">Contact person</dt>
            <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->contact_person ?: ($request->requester?->name ?? '—') }}</dd>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            <dt class="text-xs font-medium text-slate-500">Contact number</dt>
            <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->contact_number ?: ($request->requester?->contact_number ?: '—') }}</dd>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3">
            <dt class="text-xs font-medium text-slate-500">Email address</dt>
            <dd class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $request->contact_email ?: ($request->requester?->username ?? '—') }}</dd>
        </div>
    </dl>

    @if($request->additional_remarks)
        <p class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700"><span class="font-semibold text-slate-900">Client's remarks:</span> {{ $request->additional_remarks }}</p>
    @endif
    @if($request->igp_review_notes)
        <p class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700"><span class="font-semibold text-slate-900">IGP review notes:</span> {{ $request->igp_review_notes }}</p>
    @endif
    @if($request->igp_coordination_notes)
        <div class="mt-4 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950">
            <p class="font-semibold">Request Letter Submission Instructions</p>
            <p class="mt-1 whitespace-pre-line">{{ $request->igp_coordination_notes }}</p>
            <p class="mt-2 text-xs text-sky-800">The reservation is confirmed once IGP verifies that the requirements are complete.</p>
        </div>
    @endif
    @if($request->outsider_hold_until && in_array($stage, \App\Models\FacilityRequest::OUTSIDER_HOLD_STAGES, true))
        <p class="mt-4 rounded-xl border px-3 py-2 text-sm {{ $request->hasActiveOutsiderHold() ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-red-200 bg-red-50 text-red-800' }}">
            @if($request->hasActiveOutsiderHold())
                Schedule held until {{ $request->outsider_hold_until->format('F j, Y') }} while the requirements are completed.
            @else
                The requirements deadline ({{ $request->outsider_hold_until->format('F j, Y') }}) has passed; the schedule is no longer held.
            @endif
        </p>
    @endif
    @if($request->igp_requirements_reported_at)
        <p class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900">IGP recorded the requirements as completed on {{ $request->igp_requirements_reported_at->format('F j, Y g:i A') }}.</p>
    @endif

    {{-- IGP actions: review and coordination only; IGP cannot approve, reject or endorse. --}}
    @if($isViewerIgp && $request->status === 'pending')
        @if(in_array($stage, ['submitted', 'igp_review'], true))
            <form method="POST" action="{{ route('igp.forward', $request) }}" class="mt-5 space-y-3 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-swal-confirm data-swal-title="Forward to the facility custodian?" data-swal-text="The facility custodian will check availability and endorse or not endorse the inquiry." data-swal-icon="question" data-swal-confirm-text="Forward">
                @csrf
                <label for="igp_review_notes" class="block text-sm font-semibold text-slate-800">Review notes for the facility custodian <span class="font-normal text-slate-500">(optional)</span></label>
                <textarea id="igp_review_notes" name="igp_review_notes" rows="3" maxlength="2000" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">{{ old('igp_review_notes') }}</textarea>
                <button type="submit" class="rounded-xl bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800">Forward to facility custodian</button>
            </form>
        @elseif($stage === 'approved')
            <form method="POST" action="{{ route('igp.coordinate', $request) }}" class="mt-5 space-y-3 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-swal-confirm data-swal-title="Send the Request Letter instructions to the client?" data-swal-icon="question" data-swal-confirm-text="Send instructions">
                @csrf
                <p class="text-sm text-slate-700">Final Approval was granted by the PIT Supply Office Admin, subject to requirements.</p>
                <label for="igp_coordination_notes" class="block text-sm font-semibold text-slate-800">Request Letter Submission Instructions</label>
                <p class="text-xs text-slate-500">Explain how and where to submit the Request Letter, the deadline, and any other documents. The client is notified.</p>
                <textarea id="igp_coordination_notes" name="igp_coordination_notes" rows="4" maxlength="3000" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">{{ old('igp_coordination_notes') }}</textarea>
                @error('igp_coordination_notes')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
                <label for="outsider_hold_until" class="block text-sm font-semibold text-slate-800">Hold the schedule until (optional requirements deadline)</label>
                <input type="date" id="outsider_hold_until" name="outsider_hold_until" value="{{ old('outsider_hold_until') }}" min="{{ $holdMin }}" @if($holdMax) max="{{ $holdMax }}" @endif class="rounded-xl border border-slate-300 px-3 py-2 text-sm">
                <p class="text-xs text-slate-500">While held, internal requests cannot book this facility and time. Leave blank for no hold.</p>
                @error('outsider_hold_until')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
                <button type="submit" class="rounded-xl bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800">Send Request Letter instructions</button>
            </form>
        @elseif($stage === 'igp_coordination')
            <form method="POST" action="{{ route('igp.hold', $request) }}" class="mt-5 space-y-3 rounded-2xl border border-slate-200 bg-slate-50 p-4">
                @csrf
                <label for="outsider_hold_update" class="block text-sm font-semibold text-slate-800">Hold the schedule until (optional requirements deadline)</label>
                <input type="date" id="outsider_hold_update" name="outsider_hold_until" value="{{ old('outsider_hold_until', $request->outsider_hold_until?->format('Y-m-d')) }}" min="{{ $holdMin }}" @if($holdMax) max="{{ $holdMax }}" @endif class="rounded-xl border border-slate-300 px-3 py-2 text-sm">
                <p class="text-xs text-slate-500">While held, internal requests cannot book this facility and time. Leave blank for no hold.</p>
                @error('outsider_hold_until')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
                <button type="submit" class="rounded-xl border border-sky-300 bg-white px-4 py-2 text-sm font-semibold text-sky-800 hover:bg-sky-50">Update schedule hold</button>
            </form>
            @if($request->outsiderFinalApprovalGranted())
                <form method="POST" action="{{ route('igp.requirements', $request) }}" class="mt-4 space-y-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-4" data-swal-confirm data-swal-title="Confirm the reservation?" data-swal-text="The requirements are recorded as completed and verified, and the reservation becomes Confirmed." data-swal-icon="question" data-swal-confirm-text="Confirm reservation">
                    @csrf
                    <label for="requirements_notes" class="block text-sm font-semibold text-slate-800">Requirements Completion</label>
                    <p class="text-xs text-slate-500">Describe the Request Letter and other requirements you received and verified.</p>
                    <textarea id="requirements_notes" name="notes" rows="3" maxlength="2000" required class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">{{ old('notes') }}</textarea>
                    @error('notes')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
                    <button type="submit" class="rounded-xl bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Requirements completed and verified — Confirm</button>
                </form>
            @elseif(! $request->igp_requirements_reported_at)
                <form method="POST" action="{{ route('igp.requirements', $request) }}" class="mt-4 space-y-3 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-swal-confirm data-swal-title="Tell the Supply Office the requirements are complete?" data-swal-icon="question" data-swal-confirm-text="Notify Supply Office">
                    @csrf
                    <label for="requirements_notes" class="block text-sm font-semibold text-slate-800">Requirements Completion</label>
                    <p class="text-xs text-slate-500">Describe the Request Letter and other requirements received. The Supply Office gives the Final Approval for this inquiry.</p>
                    <textarea id="requirements_notes" name="notes" rows="3" maxlength="2000" required class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm">{{ old('notes') }}</textarea>
                    @error('notes')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
                    <button type="submit" class="rounded-xl bg-sky-700 px-4 py-2 text-sm font-semibold text-white hover:bg-sky-800">Report requirements complete</button>
                </form>
            @endif
        @endif
    @endif

    {{-- Supply Office: cancel a Final Approval whose requirements were not met, releasing the schedule. --}}
    @if($isViewerSupplyOffice && $request->status === 'pending' && in_array($stage, \App\Models\FacilityRequest::OUTSIDER_HOLD_STAGES, true))
        <form method="POST" action="{{ route('supply-office.outsider.cancel-approval', $request) }}" class="mt-5 space-y-3 rounded-2xl border border-red-200 bg-red-50 p-4" data-swal-confirm data-swal-title="Cancel this approval?" data-swal-text="The schedule is released and the client and IGP are notified." data-swal-confirm-text="Cancel approval" data-swal-confirm-color="#b91c1c">
            @csrf
            <label for="cancel_approval_reason" class="block text-sm font-semibold text-red-900">Cancel approval and release the schedule</label>
            <textarea id="cancel_approval_reason" name="reason" rows="2" maxlength="1000" required placeholder="For example: requirements were not completed by the deadline." class="w-full rounded-xl border border-red-300 bg-white px-3 py-2 text-sm"></textarea>
            @error('reason')<p class="text-xs font-medium text-red-700">{{ $message }}</p>@enderror
            <button type="submit" class="rounded-xl bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800">Cancel approval</button>
        </form>
    @endif
</section>
