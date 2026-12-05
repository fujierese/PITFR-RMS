{{-- Additional Part 2: Activity Proposal tracking (independent of the reservation status). --}}
@php
    $proposalService = app(\App\Services\ActivityProposals::class);
    $proposalSummary = $proposalService->summary($request);
    $proposalVersions = $proposalService->versions($request);
    $deadlineChanges = \App\Models\ActivityProposalDeadlineChange::query()->where('facility_request_id', $request->id)->with('changedBy')->latest()->get();
    $viewer = auth()->user();
    $isOwner = $viewer && (int) $viewer->id === (int) $request->requested_by_id;
    $isSupply = $viewer && $viewer->isSupplyOffice();
    $docStatus = $proposalSummary['document'];
    $canUpload = $isOwner && in_array($request->status, ['pending', 'approved', 'needs_reschedule'], true)
        && in_array($docStatus, ['not_submitted', 'draft_submitted', 'requires_correction'], true);
    $latest = $proposalSummary['latest'];
    $docTone = match ($docStatus) {
        'verified' => 'bg-emerald-100 text-emerald-800',
        'for_verification' => 'bg-sky-100 text-sky-800',
        'requires_correction' => 'bg-amber-100 text-amber-900',
        'draft_submitted' => 'bg-slate-100 text-slate-700',
        default => 'bg-rose-100 text-rose-800',
    };
    $complianceTone = match ($proposalSummary['compliance']) {
        'overdue' => 'bg-rose-100 text-rose-800',
        'within_deadline' => 'bg-emerald-100 text-emerald-800',
        default => 'bg-slate-100 text-slate-600',
    };
    $suggestedDeadline = $proposalService->suggestedDeadline($request);
    $field = 'mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm';
    $followUps = $request->histories()->whereIn('action', ['proposal_followup', 'proposal_overdue'])->latest('occurred_at')->get();
    // FIX-03: the deadline is the end of the assigned day (that is when it becomes overdue).
    $deadlineAt = $request->proposal_deadline ? \Carbon\Carbon::parse($request->proposal_deadline->toDateString(), config('app.timezone'))->endOfDay() : null;
    $previousVersions = $latest ? $proposalVersions->where('id', '!=', $latest->id)->values() : $proposalVersions;
    $latestUrl = $latest ? route('request.activity-proposal.file', ['id' => $request->id, 'version' => $latest->id]) : null;
    $latestIsPdf = $latest && strtolower(pathinfo((string) $latest->file_name, PATHINFO_EXTENSION)) === 'pdf';
    // FIX-01-DEC: a draft past the deadline is "Final Copy Overdue"; the draft is kept and
    // the reservation approval is not changed.
    $proposalOverall = \App\Support\RequestStatusSummary::proposal($request);
    $complianceLabel = $proposalSummary['compliance'] === 'overdue' ? $proposalOverall['label'] : $proposalSummary['compliance_label'];
@endphp
<section id="activity-proposal" style="margin-bottom: 24px !important;" class="scroll-mt-24 rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="activity-proposal-title">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="activity-proposal-title" class="text-sm font-semibold uppercase tracking-[0.24em] text-slate-500">Activity Proposal</h2>
            <p class="mt-1 text-xs text-slate-500">Separate from the reservation approval.</p>
        </div>
        <div class="flex flex-wrap gap-2 text-xs font-semibold">
            <span class="rounded-full px-3 py-1 {{ $docTone }}" data-proposal-status="{{ $docStatus }}">{{ $proposalSummary['document_label'] }}</span>
            <span class="rounded-full px-3 py-1 {{ $complianceTone }}" data-proposal-compliance="{{ $proposalSummary['compliance'] }}">{{ $complianceLabel }}</span>
        </div>
    </div>

    {{-- FIX-03: submission deadline (always visible here, not only in notifications). --}}
    <div class="mt-4 rounded-2xl border border-slate-200 bg-slate-50 p-4" data-proposal-deadline>
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Submission deadline</p>
        @if($deadlineAt)
            <p class="mt-1 text-base font-semibold text-slate-900">{{ $deadlineAt->format('l, M j, Y') }} · until {{ $deadlineAt->format('g:i A') }}</p>
            <p class="mt-1 text-sm {{ $proposalSummary['compliance'] === 'overdue' ? 'font-semibold text-rose-700' : 'text-slate-600' }}" data-proposal-deadline-status>Deadline status: {{ $complianceLabel }}</p>
            @if($proposalSummary['compliance'] === 'overdue')
                <p class="mt-1 text-sm text-rose-800" data-proposal-overdue-note>{{ $docStatus === 'draft_submitted' ? 'The Final Copy was not submitted by the deadline. The draft remains on record.' : 'The Activity Proposal was not submitted by the deadline.' }} The reservation approval is not affected.</p>
            @endif
            @if($isOwner && ! in_array($docStatus, ['for_verification', 'verified'], true))
                <p class="mt-1 text-sm text-slate-600">Please submit your Final Copy on or before the assigned deadline.</p>
            @endif
        @else
            <p class="mt-1 text-base font-semibold text-slate-900">Not set yet</p>
            <p class="mt-1 text-sm text-slate-600">No Deadline Assigned. The Supply Office has not assigned a submission deadline yet.</p>
        @endif
    </div>

    {{-- FIX-03: the latest submission, with Preview and Download (shown once on the page). --}}
    <div class="mt-4 rounded-2xl border border-slate-200 p-4" data-proposal-latest>
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Latest submission</p>
        @if($latest)
            <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                    <div><dt class="inline text-slate-500">Version:</dt> <dd class="inline font-semibold text-slate-900">{{ $latest->version_number }} · {{ $latest->typeLabel() }}</dd></div>
                    <div><dt class="inline text-slate-500">Submitted:</dt> <dd class="inline text-slate-900">{{ $latest->submitted_at?->format('M j, Y g:i A') ?? '—' }}</dd></div>
                    <div><dt class="inline text-slate-500">Uploaded by:</dt> <dd class="inline text-slate-900">{{ $latest->uploadedBy?->name ?? 'Requestor' }}</dd></div>
                    <div class="break-all"><dt class="inline text-slate-500">File:</dt> <dd class="inline text-slate-900">{{ $latest->original_name ?: $latest->file_name }}</dd></div>
                </dl>
                <div class="flex shrink-0 flex-wrap gap-2">
                    <button type="button" data-proposal-url="{{ $latestUrl }}" data-proposal-pdf="{{ $latestIsPdf ? 'true' : 'false' }}" onclick="openProposalPreview(this)" class="rounded-xl border border-blue-200 bg-blue-50 px-3 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-100">Preview</button>
                    <a href="{{ $latestUrl }}?download=1" class="rounded-xl bg-blue-600 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-700">Download</a>
                </div>
            </div>
            @if(! $latest->isFinal())
                <p class="mt-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600" data-proposal-draft-notice>The latest version is a draft. Only a Final Copy can be verified.</p>
            @endif
        @else
            <p class="mt-1 text-sm text-slate-600">No activity proposal has been submitted yet.</p>
        @endif
    </div>

    @if($latest && $latest->remarks && in_array($latest->review_status, ['requires_correction', 'verified'], true))
        <div class="mt-3 rounded-2xl border {{ $latest->review_status === 'requires_correction' ? 'border-amber-200 bg-amber-50 text-amber-950' : 'border-emerald-200 bg-emerald-50 text-emerald-950' }} p-3 text-sm">
            <p class="font-semibold">Supply Office remarks</p>
            <p class="mt-1 whitespace-pre-line">{{ $latest->remarks }}</p>
        </div>
    @endif

    @if($canUpload)
        <form method="POST" action="{{ route('request.activity-proposal.upload', $request->id) }}" enctype="multipart/form-data" class="mt-4 grid gap-3 rounded-2xl border border-emerald-200 bg-emerald-50/50 p-4 sm:grid-cols-2">
            @csrf
            <p class="sm:col-span-2 text-sm font-semibold text-emerald-950">
                {{ $docStatus === 'requires_correction' ? 'Upload the corrected Final Copy' : ($docStatus === 'draft_submitted' ? 'Upload the Final Copy' : 'Upload your activity proposal') }}
            </p>
            <label class="text-sm font-medium text-slate-700">File (PDF, JPG or PNG, up to 10 MB)
                <input type="file" name="proposal_file" accept=".pdf,.jpg,.jpeg,.png" required class="{{ $field }}">
                @error('proposal_file')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
            </label>
            <fieldset class="text-sm">
                <legend class="font-medium text-slate-700">Submission type</legend>
                <div class="mt-1 flex flex-wrap gap-3">
                    @if($docStatus !== 'requires_correction')
                        <label class="flex items-center gap-2"><input type="radio" name="submission_type" value="draft" required> Draft</label>
                    @endif
                    <label class="flex items-center gap-2"><input type="radio" name="submission_type" value="final" required @checked($docStatus === 'requires_correction')> Final Copy</label>
                </div>
                @error('submission_type')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
            </fieldset>
            <div class="sm:col-span-2 flex justify-end">
                <button type="submit" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Upload</button>
            </div>
        </form>
    @endif

    @if($isSupply)
        <div class="mt-4 grid gap-3 lg:grid-cols-2">
            @if($latest && $latest->isFinal() && $latest->review_status === 'pending')
                <form method="POST" action="{{ route('request.activity-proposal.review', $request->id) }}" class="space-y-3 rounded-2xl border border-sky-200 bg-sky-50/50 p-4">
                    @csrf
                    <p class="text-sm font-semibold text-sky-950">Verify Final Copy (version {{ $latest->version_number }})</p>
                    <label class="block text-sm font-medium text-slate-700">Remarks <span class="font-normal text-slate-500">(required for corrections)</span>
                        <textarea name="remarks" rows="2" maxlength="2000" class="{{ $field }}">{{ old('remarks') }}</textarea>
                        @error('remarks')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-sm font-medium text-slate-700">Correction deadline <span class="font-normal text-slate-500">(required for corrections)</span>
                        <input type="date" name="correction_deadline" min="{{ now()->toDateString() }}" value="{{ old('correction_deadline') }}" class="{{ $field }}">
                        @error('correction_deadline')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                    </label>
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" name="result" value="verified" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Mark Verified</button>
                        <button type="submit" name="result" value="requires_correction" class="rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-800 hover:bg-amber-50">Requires Correction</button>
                    </div>
                </form>
            @endif
            @if($docStatus !== 'verified')
                <form method="POST" action="{{ route('request.activity-proposal.deadline', $request->id) }}" class="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
                    @csrf
                    <p class="text-sm font-semibold text-slate-900">{{ $request->proposal_deadline ? 'Change or extend the deadline' : 'Set the submission deadline' }}</p>
                    <label class="block text-sm font-medium text-slate-700">Deadline
                        <input type="date" name="deadline" required min="{{ now()->toDateString() }}" value="{{ old('deadline', $request->proposal_deadline?->toDateString() ?? $suggestedDeadline?->toDateString()) }}" class="{{ $field }}">
                        @if(! $request->proposal_deadline && $suggestedDeadline)<span class="mt-1 block text-xs text-slate-500">Suggested: 3 working days before the activity.</span>@endif
                        @error('deadline')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                    </label>
                    @if($request->proposal_deadline)
                        <label class="block text-sm font-medium text-slate-700">Reason for the change
                            <input name="reason" required maxlength="1000" value="{{ old('reason') }}" class="{{ $field }}">
                            @error('reason')<span class="mt-1 block text-xs text-red-600">{{ $message }}</span>@enderror
                        </label>
                    @endif
                    <button type="submit" class="rounded-xl bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-900">Save Deadline</button>
                </form>
            @endif
            @if($proposalSummary['compliance'] === 'overdue' || $docStatus === 'requires_correction')
                <form method="POST" action="{{ route('request.activity-proposal.follow-up', $request->id) }}" class="space-y-3 rounded-2xl border border-rose-200 bg-rose-50/40 p-4 lg:col-span-2">
                    @csrf
                    <p class="text-sm font-semibold text-rose-950">Follow-up note</p>
                    <p class="text-xs text-rose-900">Contact: {{ $request->requester?->name }} · {{ $request->requester?->email ?? $request->requester?->username }}{{ $request->requester?->contact_number ? ' · ' . $request->requester->contact_number : '' }}. The reservation is not changed automatically.</p>
                    <textarea name="remarks" rows="2" required minlength="3" maxlength="2000" class="{{ $field }}" placeholder="e.g. Called the requestor; final copy promised by Friday"></textarea>
                    <button type="submit" class="rounded-xl bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-800">Record Follow-up</button>
                </form>
            @endif
        </div>
    @endif

    @if($previousVersions->isNotEmpty())
        <div class="mt-5" data-proposal-previous>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Previous submissions</h3>
            <ol class="mt-2 divide-y divide-slate-100 rounded-2xl border border-slate-200">
                @foreach($previousVersions as $version)
                    <li class="flex flex-col gap-1 p-3 text-sm sm:flex-row sm:items-center sm:justify-between" data-proposal-version="{{ $version->version_number }}">
                        <div>
                            <p class="font-semibold text-slate-900">Version {{ $version->version_number }} · {{ $version->typeLabel() }} <span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">{{ $version->reviewLabel() }}</span></p>
                            <p class="text-xs text-slate-500">
                                {{ $version->submitted_at?->format('M j, Y g:i A') }} by {{ $version->uploadedBy?->name ?? 'Requestor' }}
                                @if($version->deadline_at_submission) · deadline then {{ \Carbon\Carbon::parse($version->deadline_at_submission)->format('M j, Y') }} @endif
                                @if($version->reviewed_at) · reviewed {{ $version->reviewed_at->format('M j, Y g:i A') }} by {{ $version->reviewedBy?->name }} @endif
                                @if($version->imported) · uploaded before version tracking @endif
                            </p>
                            @if($version->remarks)<p class="mt-1 text-xs text-slate-600">Remarks: {{ $version->remarks }}</p>@endif
                        </div>
                        <a href="{{ route('request.activity-proposal.file', ['id' => $request->id, 'version' => $version->id]) }}" target="_blank" rel="noopener" class="shrink-0 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Open</a>
                    </li>
                @endforeach
            </ol>
        </div>
    @endif

    @if($deadlineChanges->isNotEmpty() || $followUps->isNotEmpty())
        <details class="mt-4 text-sm">
            <summary class="cursor-pointer text-xs font-semibold uppercase tracking-wide text-slate-500">Deadline and follow-up history</summary>
            <ul class="mt-2 space-y-1 text-xs text-slate-600">
                @foreach($deadlineChanges as $change)
                    <li>{{ $change->created_at->format('M j, Y g:i A') }} — {{ $change->previous_deadline ? 'Changed from ' . $change->previous_deadline->format('M j, Y') . ' to ' : 'Set to ' }}{{ $change->new_deadline->format('M j, Y') }}{{ $change->changedBy ? ' by ' . $change->changedBy->name : ' (default)' }}{{ $change->reason ? '. Reason: ' . $change->reason : '' }}</li>
                @endforeach
                @if($isSupply)
                    @foreach($followUps as $note)
                        <li>{{ \Carbon\Carbon::parse($note->occurred_at)->format('M j, Y g:i A') }} — {{ $note->detail }}</li>
                    @endforeach
                @endif
            </ul>
        </details>
    @endif
</section>
