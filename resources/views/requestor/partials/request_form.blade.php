@php
    $editingRequest = $editingRequest ?? null;
    $currentUser = Auth::user();
    $colleges = $colleges ?? collect();
    $departments = $departments ?? collect();
    $studentOrganizations = $studentOrganizations ?? collect();
    $profileCollegeId = $profileCollegeId ?? null;
    $profileDepartmentId = $profileDepartmentId ?? null;
    $effectiveRequestorType = $currentUser?->requestor_type ?? ($requestorType ?? null);
    $venueDefaultEquipmentMap = $venueDefaultEquipmentMap ?? [];
    $venueEquipmentVisibilityMap = $venueEquipmentVisibilityMap ?? [];
    $selectedVenues = (array) old('venue', []);
    // DEC15-003 §7: the saved schedule's conflict, shown when an edit opens.
    $editScheduleConflict = null;
    if ($editingRequest && in_array($editingRequest->status, ['pending', 'needs_reschedule'], true)) {
        try {
            $editScheduleConflict = app(\App\Services\AvailabilityService::class)->checkFacilityRequest($editingRequest, $editingRequest->id);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
    $oldVenueEquipment = (array) old('venue_equipment', []);
    $oldVenueEquipmentQuantities = (array) old('venue_equipment_quantities', []);
    $requestClassification = 'Standard Request';
    $classificationTone = 'emerald';
    $urgentRequested = old('is_emergency') ? true : false;

    if ($currentUser?->isFacilityAdministrator()) {
        $requestClassification = 'Institutional Priority';
        $classificationTone = 'amber';
    } elseif ($currentUser?->isFaculty() || $currentUser?->role === 'faculty') {
        $requestClassification = 'Institutional Priority';
        $classificationTone = 'amber';
    } elseif ($currentUser?->isOutsider() || $currentUser?->requestor_type === 'outsider' || $currentUser?->role === 'outsider') {
        $requestClassification = 'Outside Organization Request';
        $classificationTone = 'sky';
    }

    $isStudent = $effectiveRequestorType === 'student';
    $isFaculty = $effectiveRequestorType === 'faculty' || ($currentUser?->role ?? null) === 'faculty';
    $isExternal = in_array($effectiveRequestorType, ['outsider'], true);
    // A.1: accounts created without a college/department pick them on the form instead
    // of failing a hidden, read-only check they cannot fix.
    $needsCollegeChoice = ! $isExternal
        && (empty($profileCollegeId ?? null) || empty($profileDepartmentId ?? null))
        && isset($colleges) && $colleges->isNotEmpty();
    $selectedCollegeId = old('college_id', $profileCollegeId ?? null);
    $selectedDepartmentId = old('department_id', $profileDepartmentId ?? null);
    $positionOptions = ['Student', 'Faculty', 'Staff', 'Instructor', 'Professor', 'Department Chair', 'Coordinator', 'Office Staff', 'External Partner', 'Student Organization', 'Other'];
    $savedPosition = old('requested_by_position', $currentUser?->position);
    $selectedPosition = in_array($savedPosition, $positionOptions, true) ? $savedPosition : ($savedPosition ? 'Other' : '');
    $otherPosition = old('requested_by_position_other', $selectedPosition === 'Other' ? $savedPosition : '');
    $profileCollege = $colleges->firstWhere('id', $profileCollegeId);
    $profileDepartment = $departments->firstWhere('id', $profileDepartmentId);
    $studentOrganizationOptions = $currentUser && $currentUser->isStudent() ? $currentUser->studentOrganizations()->orderBy('student_organizations.name')->get() : collect();
    $activeStudentOrganization = $studentOrganizationOptions->firstWhere('id', (int) old('student_organization_id')) ?? $studentOrganizationOptions->first();
    $trustedOrganizationDisplay = $activeStudentOrganization?->name ?? $currentUser?->office_or_organization ?? 'Organization not provided';
@endphp
<style>
    .required-asterisk {
        color: #dc2626;
        font-weight: 800;
        font-size: 1rem;
        line-height: 1;
        vertical-align: middle;
    }

    .venue-option [data-venue-schedule] {
        display: none;
    }

    .venue-option:has(> label input[name="venue[]"]:checked) [data-venue-schedule] {
        display: block;
    }
</style>

<form method="POST" action="{{ $editingRequest ? route('requestor.update', $editingRequest) : route('requestor.store') }}" id="request-form" enctype="multipart/form-data" data-page-loader data-swal-confirm data-swal-title="{{ $editingRequest ? 'Save these changes?' : 'Submit this request?' }}" data-swal-text="{{ $editingRequest ? 'The request goes back to review with the new details.' : 'Please confirm that the request details are complete and correct.' }}" data-swal-icon="question" data-swal-confirm-text="{{ $editingRequest ? 'Yes, save changes' : 'Yes, submit request' }}" data-swal-confirm-color="#059669" data-equipment-availability-url="{{ route('equipment.availability') }}" data-venue-availability-url="{{ route('requestor.venue.availability') }}" data-exclude-request-id="{{ $editingRequest?->id }}" data-draft-owner-id="{{ $editingRequest ? '' : ($currentUser?->id ?? '') }}" data-is-student="{{ ($currentUser->requestor_type ?? null) === 'student' ? '1' : '0' }}" data-requestor-type="{{ $currentUser->requestor_type ?? '' }}" data-can-request-urgent="{{ $isExternal ? '0' : '1' }}" data-urgent-timezone="{{ config('app.timezone') }}" data-venue-capacities="{{ json_encode($venueCapacityMap ?? []) }}" data-venue-default-equipment="{{ json_encode($venueDefaultEquipmentMap ?? []) }}">
    @csrf
    @if($editingRequest)
        {{-- QA-7: editing an existing request; REQ-13 refuses saving over newer changes. --}}
        @method('PUT')
        <input type="hidden" name="form_version" value="{{ \App\Http\Controllers\RequestorController::editFormVersion($editingRequest) }}">
    @else
        {{-- REQ-14: one token per form, so sending it twice makes one request. --}}
        <input type="hidden" name="submission_token" value="{{ old('submission_token', (string) \Illuminate\Support\Str::uuid()) }}">
    @endif

<div class="mx-auto w-full max-w-none overflow-hidden rounded-none border-0 bg-slate-950/90 shadow-none backdrop-blur-xl md:mx-auto md:max-w-7xl md:rounded-[40px] md:border md:border-white/10 md:shadow-[0_60px_120px_rgba(15,23,42,0.55)]">
    <section class="bg-white p-4 sm:p-6 lg:p-8">
        <div class="mx-auto w-full max-w-none md:max-w-6xl">
            <div class="mb-6 flex flex-col gap-3 rounded-[24px] border border-slate-200 bg-slate-50 px-4 py-5 shadow-sm sm:flex-row sm:items-start sm:justify-between sm:px-6 md:mb-8 lg:px-8">
                <div class="max-w-3xl">
                    <p class="text-xs font-semibold uppercase tracking-[0.32em] text-emerald-600">Official request form</p>
                    <h2 class="mt-2 text-2xl font-semibold text-slate-950">Request for the Use of Facility and Equipment</h2>
                    <p class="mt-3 text-sm leading-6 text-slate-600">Fields marked <span class="required-asterisk">*</span> are required.</p>
                </div>
                <div class="flex shrink-0 flex-wrap items-center gap-y-2 sm:justify-end">
                    <span id="draft-status" class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 shadow-sm ring-1 ring-amber-200">
                        <span data-draft-status-indicator class="h-2.5 w-2.5 shrink-0 rounded-full bg-slate-400"></span>
                        <span data-draft-status-label>No changes yet</span>
                    </span>
                    <button type="button" data-discard-request-draft aria-label="Discard this account's saved request draft" class="ml-3 text-xs font-semibold text-slate-600 underline decoration-slate-300 underline-offset-2 transition hover:text-red-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600">
                        Discard saved draft
                    </button>
                </div>
            </div>

            <div id="draft-restored-notice" class="hidden mb-6 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status" aria-live="polite">
                <span data-draft-restored-text>We restored your draft.</span>
            </div>

            <div class="rounded-[24px] border border-slate-200 bg-slate-50 p-4 shadow-sm sm:p-6 md:rounded-[28px] md:p-8 lg:p-10">
                <div class="space-y-8">

                    @if ($errors->any())
                <div role="alert" aria-live="assertive" aria-label="Validation errors" class="mb-6 rounded-3xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 shadow-sm">
                    <div class="flex gap-3">
                        <svg class="w-5 h-5 text-red-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                        <div class="flex-1">
                            <p class="font-semibold">Please fix the errors below before submitting.</p>
                            <ul class="mt-3 list-disc pl-5 space-y-1">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    </div>
                </div>
            @endif

            <div class="space-y-9">
                {{-- FRM-01: the form header, reference code and TUV NORD mark appear on the printed form only. --}}
                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Section I. Requestor Information</p>
                    </div>
                    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-6">
                        @if ($isExternal)
                            <div class="space-y-3">
                                <label for="organization_name" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Organization Name <span class="required-asterisk">*</span></label>
                                <input id="organization_name" type="text" name="organization_name" maxlength="191" value="{{ old('organization_name', trim((string) $currentUser?->office_or_organization) ?: 'Individual / Personal') }}" readonly required class="w-full rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500 focus:bg-white @error('organization_name') border-red-300 bg-red-50 @enderror">
                                <p class="text-xs text-slate-500">This is your registered organization. If it is missing or incorrect, update your account details before submitting.</p>
                                @error('organization_name')
                                    <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                            {{-- B.1: inquiry contact details; IGP uses these to coordinate with the client. --}}
                            <div class="grid gap-4 sm:grid-cols-3 sm:gap-5" data-outsider-contact>
                                <div class="space-y-3">
                                    <label for="contact_person" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Contact person <span class="required-asterisk">*</span></label>
                                    <input id="contact_person" type="text" name="contact_person" maxlength="191" required value="{{ old('contact_person', $currentUser?->name) }}" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                    @error('contact_person')<p class="text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                                </div>
                                <div class="space-y-3">
                                    <label for="contact_number" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Contact number <span class="required-asterisk">*</span></label>
                                    <input id="contact_number" type="tel" name="contact_number" maxlength="50" required value="{{ old('contact_number', $currentUser?->contact_number) }}" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                    @error('contact_number')<p class="text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                                </div>
                                <div class="space-y-3">
                                    <label for="contact_email" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Email address <span class="required-asterisk">*</span></label>
                                    <input id="contact_email" type="email" name="contact_email" maxlength="191" required value="{{ old('contact_email', $currentUser?->username) }}" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                    @error('contact_email')<p class="text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                                </div>
                            </div>
                            <div class="space-y-3">
                                <label for="additional_remarks" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Additional remarks <span class="font-normal normal-case tracking-normal text-slate-400">(optional)</span></label>
                                <textarea id="additional_remarks" name="additional_remarks" rows="3" maxlength="2000" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">{{ old('additional_remarks') }}</textarea>
                                <p class="text-xs text-slate-500">IGP reviews your inquiry first. Once it receives Final Approval, IGP sends you the Request Letter requirements.</p>
                            </div>
                        @elseif ($isStudent)
                            <div class="space-y-3">
                                <p class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Student Organization</p>
                                @if ($studentOrganizationOptions->count() > 1)
                                    <label for="student_organization_id" class="sr-only">Student Organization</label>
                                    <select id="student_organization_id" name="student_organization_id" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                        @foreach ($studentOrganizationOptions as $organizationOption)
                                            <option value="{{ $organizationOption->id }}" @selected($activeStudentOrganization?->id === $organizationOption->id)>{{ $organizationOption->name }}</option>
                                        @endforeach
                                    </select>
                                    <p class="text-xs text-slate-500">You are an active member of several organizations. Choose the one this request is for.</p>
                                @else
                                    <div class="rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-600" aria-readonly="true">{{ $trustedOrganizationDisplay }}</div>
                                    <input type="hidden" name="student_organization_id" value="{{ old('student_organization_id', $activeStudentOrganization?->id) }}">
                                @endif
                                @error('student_organization_id')
                                    <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                                <input type="hidden" name="organization_name" value="{{ old('organization_name', $trustedOrganizationDisplay) }}">
                                @unless ($needsCollegeChoice)
                                    <input type="hidden" name="college_id" value="{{ $profileCollegeId }}">
                                    <input type="hidden" name="department_id" value="{{ $profileDepartmentId }}">
                                    @error('department_id')
                                        <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                    @enderror
                                @endunless
                            </div>
                            @if ($needsCollegeChoice)
                            <div class="grid gap-4 sm:grid-cols-2 sm:gap-5" data-college-picker>
                                <div class="space-y-3">
                                    <label for="college_id" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">College <span class="required-asterisk">*</span></label>
                                    <select id="college_id" name="college_id" required class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                        <option value="">Select college</option>
                                        @foreach ($colleges as $collegeOption)
                                            <option value="{{ $collegeOption->id }}" @selected((string) $selectedCollegeId === (string) $collegeOption->id)>{{ $collegeOption->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('college_id')
                                        <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="space-y-3">
                                    <label for="department_id" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Department / Requesting Office <span class="required-asterisk">*</span></label>
                                    <select id="department_id" name="department_id" required data-selected="{{ $selectedDepartmentId }}" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                        @foreach ($colleges as $collegeOption)
                                            @foreach ($collegeOption->departments as $departmentOption)
                                                <option value="{{ $departmentOption->id }}" data-college-id="{{ $collegeOption->id }}">{{ $departmentOption->name }}</option>
                                            @endforeach
                                        @endforeach
                                    </select>
                                    @error('department_id')
                                        <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                                <p class="text-xs text-slate-500 sm:col-span-2">Your account has no college or department on file. Choose them here; you can also save them in Settings.</p>
                            </div>
                        @endif
                        @elseif ($needsCollegeChoice)
                            @if ($needsCollegeChoice)
                            <div class="grid gap-4 sm:grid-cols-2 sm:gap-5" data-college-picker>
                                <div class="space-y-3">
                                    <label for="college_id" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">College <span class="required-asterisk">*</span></label>
                                    <select id="college_id" name="college_id" required class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                        <option value="">Select college</option>
                                        @foreach ($colleges as $collegeOption)
                                            <option value="{{ $collegeOption->id }}" @selected((string) $selectedCollegeId === (string) $collegeOption->id)>{{ $collegeOption->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('college_id')
                                        <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="space-y-3">
                                    <label for="department_id" class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Department / Requesting Office <span class="required-asterisk">*</span></label>
                                    <select id="department_id" name="department_id" required data-selected="{{ $selectedDepartmentId }}" class="w-full rounded-3xl border border-slate-200 bg-white px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500">
                                        @foreach ($colleges as $collegeOption)
                                            @foreach ($collegeOption->departments as $departmentOption)
                                                <option value="{{ $departmentOption->id }}" data-college-id="{{ $collegeOption->id }}">{{ $departmentOption->name }}</option>
                                            @endforeach
                                        @endforeach
                                    </select>
                                    @error('department_id')
                                        <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                                <p class="text-xs text-slate-500 sm:col-span-2">Your account has no college or department on file. Choose them here; you can also save them in Settings.</p>
                            </div>
                        @endif
                        @else
                            <div class="space-y-3">
                                <p class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">College</p>
                                <div class="rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-600" aria-readonly="true">{{ $profileCollege?->name ?? 'College not provided' }}</div>
                                <input type="hidden" name="college_id" value="{{ $profileCollegeId }}">
                                @error('college_id')
                                    <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <div class="space-y-3">
                                <p class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Department / Requesting Office</p>
                                <div class="rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-600" aria-readonly="true">{{ $profileDepartment?->name ?? $currentUser?->department ?? 'Department not provided' }}</div>
                                <input type="hidden" name="department_id" value="{{ $profileDepartmentId }}">
                                @error('department_id')
                                    <p class="text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                        <div class="grid gap-4 sm:grid-cols-2 sm:gap-5">
                            <div class="space-y-3">
                                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Control Number</p>
                                <input type="text" value="{{ $controlNumber ?: 'Assigned when you submit' }}" readonly aria-label="Control number" class="w-full rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-600 cursor-not-allowed">
                            </div>
                            <div class="space-y-3">
                                <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Date Requested</p>
                                <input type="text" value="{{ now()->format('m/d/Y') }}" readonly class="w-full rounded-3xl border border-slate-200 bg-slate-100 px-5 py-4 text-sm text-slate-600 cursor-not-allowed">
                            </div>
                        </div>
                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Section II. Activity Details</p>
                    </div>
                    <div class="space-y-4 md:space-y-6">
                        <div>
                            <label for="name_of_activity" class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Activity Name <span class="required-asterisk">*</span></label>
                            <input id="name_of_activity" type="text" name="name_of_activity" required maxlength="200" value="{{ old('name_of_activity') }}" class="mt-2 w-full rounded-3xl border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500 focus:bg-white @error('name_of_activity') border-red-300 bg-red-50 @enderror" aria-invalid="{{ $errors->has('name_of_activity') ? 'true' : 'false' }}">
                            @error('name_of_activity')
                                <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="purpose" class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Purpose <span class="required-asterisk">*</span></label>
                            <textarea id="purpose" name="purpose" rows="3" required maxlength="2000" class="mt-2 w-full rounded-3xl border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500 focus:bg-white @error('purpose') border-red-300 bg-red-50 @enderror">{{ old('purpose') }}</textarea>
                            @error('purpose')
                                <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                                <label for="expected_participants" class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Expected No. of Participants <span class="required-asterisk">*</span></label>
                                <input id="expected_participants" type="number" name="expected_participants" required min="1" max="100000" value="{{ old('expected_participants') }}" class="mt-2 w-full rounded-3xl border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-700 shadow-sm outline-none transition focus:border-emerald-500 focus:bg-white @error('expected_participants') border-red-300 bg-red-50 @enderror" aria-invalid="{{ $errors->has('expected_participants') ? 'true' : 'false' }}">
                                @error('expected_participants')
                                    <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                                @enderror
                                <div id="capacity-warning-banner" role="status" aria-live="polite" class="mt-3 hidden rounded-lg border border-red-300 bg-red-50 px-3 py-3 text-sm text-red-900"></div>
                        </div>
                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <div class="flex items-center justify-between gap-4">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Section III. Facility</p>
                            </div>
                            <p class="text-xs text-slate-500">Choose one or more</p>
                        </div>
                    </div>
                    @if ($editingRequest)
                        {{-- DEC15-003 §7: shown while the availability check reports a conflict; it is
                             cleared only by a check that finds none, not by changing a field. --}}
                        <div data-edit-conflict-banner role="alert" class="{{ $editScheduleConflict ? '' : 'hidden' }} mb-4 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                            <p class="font-semibold text-red-900">Schedule Conflict Detected</p>
                            <p class="mt-1">The currently selected schedule conflicts with an existing reservation. Choose another date, time or facility, then save.</p>
                            <ul data-edit-conflict-list class="mt-2 list-disc space-y-1 pl-5">
                                @if ($editScheduleConflict)
                                    <li>{{ $editScheduleConflict }}</li>
                                @endif
                            </ul>
                            <div data-edit-conflict-actions class="mt-3 flex flex-wrap gap-2">
                                @if ($editScheduleConflict)
                                    @foreach ($selectedVenues as $conflictVenue)
                                        <button type="button" data-edit-conflict-calendar="{{ $conflictVenue }}" class="inline-flex items-center gap-1 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-semibold text-red-800 hover:bg-red-100">Choose date on calendar — {{ $conflictVenue }}</button>
                                    @endforeach
                                @endif
                            </div>
                        </div>
                    @endif
                    <div class="mt-4 space-y-3">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            @php $capacityRulesEnabled = \App\Models\FacilityRequest::capacityRulesEnabled(); @endphp
                            @foreach($venueOptions as $v)
                                @php
                                    $venueCapacity = $venueCapacityMap[$v] ?? null;
                                    $venueScheduleOld = old('venue_schedules', [])[$v] ?? [];
                                    $isVenueSelected = in_array($v, $selectedVenues, true);
                                    $venueCalendarUrl = route('calendar.embed', array_filter([
                                        'date' => $venueScheduleOld['start_date'] ?? now()->toDateString(),
                                        'venue' => $v,
                                        'select' => 1,
                                    ]));
                                @endphp
                                <div class="venue-option rounded-2xl border border-slate-200 bg-slate-50 p-3 transition hover:border-emerald-300 hover:bg-emerald-50/60 {{ $isVenueSelected ? 'border-emerald-500 bg-emerald-50 shadow-sm' : '' }}" data-venue-option data-venue-name="{{ $v }}" data-venue-capacity="{{ $venueCapacity ?? '' }}">
                                    <label class="flex cursor-pointer items-start gap-3">
                                        <input type="checkbox" name="venue[]" value="{{ $v }}"
                                               {{ $isVenueSelected ? 'checked' : '' }}
                                               class="mt-0.5 h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                                        <span class="flex-1 text-sm font-medium text-slate-700">{{ $v }}</span>
                                        <span class="shrink-0 text-xs text-slate-500">{{ $venueCapacity !== null ? $venueCapacity . ' people' : 'Capacity not set' }}</span>
                                        <span class="venue-checkmark {{ $isVenueSelected ? '' : 'hidden' }} text-emerald-600">✓</span>
                                    </label>
                                    @if ($capacityRulesEnabled)
                                        {{-- D2: each venue is its own booking with its own participant count. --}}
                                        <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-slate-600">
                                            <label for="venue_participants_{{ $loop->index }}">Participants at this facility</label>
                                            <input id="venue_participants_{{ $loop->index }}" type="number" min="1" inputmode="numeric" name="venue_participants[{{ $v }}]" value="{{ old('venue_participants', [])[$v] ?? '' }}" data-venue-participants class="w-24 rounded-lg border border-slate-300 bg-white px-2 py-1 text-sm text-slate-800">
                                        </div>
                                        <p class="mt-2 hidden rounded-lg bg-slate-100 px-2 py-1.5 text-xs font-medium text-slate-600" data-capacity-block></p>
                                        <div class="mt-2 hidden" data-capacity-exception>
                                            <button type="button" class="text-xs font-semibold text-amber-700 underline" data-capacity-exception-toggle>Need this facility anyway? Request a capacity exception</button>
                                            <div class="mt-2 hidden" data-capacity-exception-fields>
                                                <label for="capacity_exception_{{ $loop->index }}" class="text-xs font-semibold text-slate-600">Reason for the exception</label>
                                                <textarea id="capacity_exception_{{ $loop->index }}" name="capacity_exceptions[{{ $v }}]" rows="2" maxlength="500" data-capacity-exception-reason class="mt-1 w-full rounded-lg border border-amber-300 bg-white px-2 py-1.5 text-sm text-slate-800" placeholder="e.g. Only part of the group is inside at one time">{{ old('capacity_exceptions', [])[$v] ?? '' }}</textarea>
                                                <div class="mt-1 flex flex-wrap items-center justify-between gap-2">
                                                    <p class="text-xs text-amber-700">The Supply Office must approve this exception. Set the schedule below.</p>
                                                    <button type="button" class="text-xs font-semibold text-slate-600 underline" data-capacity-exception-cancel>Cancel exception</button>
                                                </div>
                                            </div>
                                        </div>
                                        @error('venue_participants.' . $v)<p class="mt-1 text-xs font-medium text-red-600">{{ $message }}</p>@enderror
                                    @endif
                                    <div class="venue-schedule mt-4 {{ $isVenueSelected ? '' : 'hidden' }}" data-venue-schedule data-venue-name="{{ $v }}">
                                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                            <p class="text-xs font-semibold uppercase tracking-[0.16em] text-slate-600">Reservation Schedule</p>
                                            <button type="button" data-open-venue-calendar data-calendar-url="{{ $venueCalendarUrl }}" data-venue-name="{{ $v }}" class="inline-flex items-center gap-1 rounded-lg border border-emerald-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-50">
                                                Choose date on calendar
                                            </button>
                                        </div>
                                        <div class="grid gap-3 sm:grid-cols-2">
                                            <div>
                                                <label class="text-xs font-semibold text-slate-600">Start Date <span class="required-asterisk">*</span></label>
                                                <input type="date" name="venue_schedules[{{ $v }}][start_date]" {{ $isVenueSelected ? 'required' : '' }} min="{{ now()->toDateString() }}" value="{{ $venueScheduleOld['start_date'] ?? old('start_date') }}" class="venue-schedule-input mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                            </div>
                                            <div>
                                                <label class="text-xs font-semibold text-slate-600">End Date (inclusive) <span class="required-asterisk">*</span></label>
                                                <input type="date" name="venue_schedules[{{ $v }}][end_date]" {{ $isVenueSelected ? 'required' : '' }} min="{{ now()->toDateString() }}" value="{{ $venueScheduleOld['end_date'] ?? old('end_date') }}" class="venue-schedule-input mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                            </div>
                                            <div>
                                                <label class="text-xs font-semibold text-slate-600">Start Time <span class="required-asterisk">*</span></label>
                                                <input type="time" name="venue_schedules[{{ $v }}][start_time]" {{ $isVenueSelected ? 'required' : '' }} value="{{ $venueScheduleOld['start_time'] ?? old('start_time') }}" class="venue-schedule-input mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                            </div>
                                            <div>
                                                <label class="text-xs font-semibold text-slate-600">End Time <span class="required-asterisk">*</span></label>
                                                <input type="time" name="venue_schedules[{{ $v }}][end_time]" {{ $isVenueSelected ? 'required' : '' }} value="{{ $venueScheduleOld['end_time'] ?? old('end_time') }}" class="venue-schedule-input mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                            </div>
                                        </div>
                                        <fieldset class="mt-3 flex flex-wrap gap-3">
                                            <legend class="sr-only">Reservation duration for {{ $v }}</legend>
                                            <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                                <input type="radio" name="venue_schedules[{{ $v }}][reservation_duration]" value="specific_time" @checked(($venueScheduleOld['reservation_duration'] ?? 'specific_time') === 'specific_time')>
                                                Specific time
                                            </label>
                                            <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                                <input type="radio" name="venue_schedules[{{ $v }}][reservation_duration]" value="whole_day" @checked(($venueScheduleOld['reservation_duration'] ?? '') === 'whole_day')>
                                                Whole day (8:00 AM–5:00 PM)
                                            </label>
                                        </fieldset>
                                        <p class="venue-availability mt-3 text-xs text-slate-500" aria-live="polite">Select dates and times to check availability.</p>
                                        @if (in_array($v, $venueActivityRequired ?? [], true))
                                            {{-- REQ-19: this venue asks for the type of school activity. --}}
                                            <div class="mt-3" data-venue-activity>
                                                <label for="venue_activity_{{ $loop->index }}" class="text-xs font-semibold text-slate-600">Type of activity <span class="required-asterisk">*</span></label>
                                                <select id="venue_activity_{{ $loop->index }}" name="venue_schedules[{{ $v }}][activity_type]" {{ $isVenueSelected ? 'required' : '' }} data-venue-activity-type class="mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                                    <option value="">Choose the activity</option>
                                                    @foreach (\App\Support\VenueRules::ACTIVITY_TYPES as $activityKey => $activityLabel)
                                                        <option value="{{ $activityKey }}" @selected(($venueScheduleOld['activity_type'] ?? '') === $activityKey)>{{ $activityLabel }} — {{ \App\Support\VenueRules::ACTIVITY_TYPE_HINTS[$activityKey] ?? '' }}</option>
                                                    @endforeach
                                                </select>
                                                <input type="text" name="venue_schedules[{{ $v }}][activity_type_detail]" maxlength="200" value="{{ $venueScheduleOld['activity_type_detail'] ?? '' }}" placeholder="Describe the activity" aria-label="Describe the activity" data-venue-activity-detail class="{{ ($venueScheduleOld['activity_type'] ?? '') === 'other' ? '' : 'hidden' }} mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800">
                                                @error('venue_schedules.' . $v . '.activity_type')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                            </div>
                                        @endif
                                        @error('venue_schedules.' . $v . '.start_date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                        @error('venue_schedules.' . $v . '.end_date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                        @error('venue_schedules.' . $v . '.start_time')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                        @error('venue_schedules.' . $v . '.end_time')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @error('venue')
                            <p class="mt-2 text-xs font-medium text-red-600">{{ $message }}</p>
                        @enderror
                        <div id="venue-conflict-alert-wrap" class="mt-4"></div>
                    </div>
                </section>

                <section id="equipment-selection-panel" class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <div class="flex items-center justify-between gap-4">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Equipment by Facility</p>
                                <p class="mt-1 text-sm text-slate-500">Equipment that comes with a facility is already included. Select only extra items.</p>
                            </div>
                            <div class="flex items-center gap-2">
                            </div>
                        </div>
                    </div>
                    <p class="mb-3 text-xs text-slate-500">Choose either wireless or non-wireless microphones, not both.</p>
                    <p id="microphone-selection-error" class="mb-3 hidden text-sm font-medium text-red-600" role="alert">Select either Wireless or Non-Wireless Microphones, not both.</p>
                    @php
                        $equipmentList = $equipment instanceof \Illuminate\Support\Collection ? $equipment->all() : $equipment;
                        $equipmentItems = !empty($equipmentList) ? $equipmentList : collect([
                            ['name' => 'Sound System', 'quantity' => 3, 'quantity_available' => 3],
                            ['name' => 'Wireless Microphones', 'quantity' => 3, 'quantity_available' => 3],
                            ['name' => 'Non-Wireless Microphones', 'quantity' => 3, 'quantity_available' => 3],
                            ['name' => 'Aircon', 'quantity' => 1, 'quantity_available' => 1],
                            ['name' => 'Canopies', 'quantity' => 3, 'quantity_available' => 3],
                            ['name' => 'Industrial Fans', 'quantity' => 4, 'quantity_available' => 4],
                            ['name' => 'Iwata Cooler Fans', 'quantity' => 2, 'quantity_available' => 2],
                            ['name' => 'Tables', 'quantity' => 10, 'quantity_available' => 10],
                            ['name' => 'Chairs', 'quantity' => 50, 'quantity_available' => 50],
                            ['name' => 'Monobloc Chairs', 'quantity' => 12, 'quantity_available' => 12],
                            ['name' => 'Lights', 'quantity' => 1, 'quantity_available' => 1],
                            ['name' => 'Podium', 'quantity' => 1, 'quantity_available' => 1],
                            ['name' => 'Television (CHIC)', 'quantity' => 1, 'quantity_available' => 1],
                            ['name' => 'HDMI', 'quantity' => 1, 'quantity_available' => 1],
                        ]);
                    @endphp
                    <div class="mt-4 space-y-4">
                        @foreach($venueOptions as $venueName)
                            @php
                                $venueDefaults = $venueDefaultEquipmentMap[$venueName] ?? [];
                                $venueIncompatible = \App\Services\VenueEquipmentPolicy::getIncompatibleEquipment($venueName);
                                $venueIsSelected = in_array($venueName, $selectedVenues, true);
                            @endphp
                            <div class="venue-equipment-group {{ $venueIsSelected ? '' : 'hidden' }} rounded-2xl border border-slate-200 p-4" data-venue-equipment-group data-venue-name="{{ $venueName }}">
                                <h4 class="mb-3 font-semibold text-slate-800">{{ $venueName }} equipment</h4>
                                @if($venueDefaults !== [])
                                    <p class="mb-3 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">
                                        Provided with this facility (not a separate equipment request): {{ implode(', ', $venueDefaults) }}
                                    </p>
                                @endif
                                @if($venueName === 'Balay Alumni')
                                    <div class="mb-3 rounded-xl border border-cyan-200 bg-cyan-50 px-3 py-2 text-xs text-cyan-900" role="note">
                                        Balay Alumni has 50 Chairs onsite. Request Monobloc Chairs only if additional seating is needed.
                                    </div>
                                @endif
                                <div class="space-y-3">
                                    @foreach($equipmentItems as $eq)
                                        @php
                                            $itemName = is_object($eq) ? $eq->name : ($eq['name'] ?? '');
                                            $itemQty = (int) (is_object($eq) ? ($eq->quantity ?? 0) : ($eq['quantity'] ?? 0));
                                            $itemAvailable = max(0, (int) (is_object($eq) ? ($eq->quantity_available ?? $itemQty) : ($eq['quantity_available'] ?? $itemQty)));
                                            $badgeClass = $itemAvailable <= 0 ? 'bg-red-100 text-red-700' : ($itemAvailable == $itemQty ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-700');
                                            $isVenueRequired = in_array($itemName, $venueDefaults, true);
                                            $oldVenueItems = (array) ($oldVenueEquipment[$venueName] ?? []);
                                            $legacySelected = !array_key_exists('venue_equipment', session()->getOldInput()) && $venueName === ($selectedVenues[0] ?? null) && in_array($itemName, (array) old('equipment', []), true);
                                            $isSelected = in_array($itemName, $oldVenueItems, true) || $legacySelected;
                                            $allowedVenues = $venueEquipmentVisibilityMap[$itemName] ?? [];
                                            $isOtherVenueEquipment = in_array($itemName, ['Podium', 'HDMI', 'Television (CHIC)'], true);
                                            $isVisible = !in_array($itemName, $venueIncompatible, true) && ($allowedVenues === [] || in_array($venueName, $allowedVenues, true));
                                            $itemIndex = $loop->parent->index . '-' . $loop->index;
                                            // QA-6: no pre-filled quantity; "1" is only a placeholder until the requestor enters one.
                                            $itemQuantity = $oldVenueEquipmentQuantities[$venueName][$itemName] ?? '';
                                        @endphp
                                        @if($isVenueRequired)
                                            @php $providedQuantity = \App\Services\VenueEquipmentPolicy::providedEquipment($venueName)[$itemName] ?? 1; @endphp
                                            {{-- Follow-up fixes: provided with the venue; read-only, not taken from inventory. --}}
                                            <div class="flex items-center justify-between gap-3 rounded-2xl border border-emerald-200 bg-emerald-50/60 p-4" data-included-equipment="{{ $itemName }}" data-provided-venue="{{ $venueName }}" data-provided-quantity="{{ $providedQuantity }}">
                                                <span class="text-sm font-medium text-slate-700">{{ $itemName }} <span class="text-xs font-normal text-slate-500">× {{ $providedQuantity }}</span></span>
                                                <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.16em] text-emerald-700">Provided with facility</span>
                                            </div>
                                        @elseif($isVisible)
                                            <div class="equipment-row flex flex-col gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 sm:flex-row sm:items-center sm:justify-between {{ $itemAvailable > 0 ? 'hover:border-purple-400 hover:bg-purple-50/70' : 'border-red-100 bg-red-50/70 opacity-70' }} {{ $isSelected ? 'border-emerald-300 bg-emerald-50/60' : '' }}" data-available="{{ $itemAvailable }}" data-total="{{ $itemQty }}" data-name="{{ $itemName }}" data-venue="{{ $venueName }}" data-index="{{ $itemIndex }}">
                                                <label class="flex flex-1 cursor-pointer items-center gap-3">
                                                    <input type="checkbox" name="venue_equipment[{{ $venueName }}][]" value="{{ $itemName }}" {{ $itemAvailable <= 0 ? 'disabled' : '' }} {{ $isSelected ? 'checked' : '' }} class="equipment-checkbox h-4 w-4 rounded border-slate-300 text-purple-600" data-equipment="{{ $itemName }}">
                                                    <div class="flex flex-1 items-center gap-2">
                                                        <span class="text-sm font-medium text-slate-700">{{ $itemName }}</span>
                                                        @if($isOtherVenueEquipment)
                                                            <span data-other-venue-equipment-badge class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2 py-0.5 text-[9px] font-semibold uppercase tracking-[0.14em] text-slate-600">{{ $venueName === 'Conference Hall & Interaction Center (CHIC)' ? 'CHIC equipment' : 'Others' }}</span>
                                                        @endif
                                                    </div>
                                                </label>
                                                <div class="flex flex-col items-start gap-2 sm:items-end sm:text-right">
                                                    <span class="availability-badge rounded-full px-2.5 py-1 text-xs font-semibold {{ $badgeClass }}">{{ $itemAvailable }} / {{ $itemQty }} available</span>
                                                    <div class="quantity-input-wrap {{ $isSelected ? '' : 'hidden' }}" id="qty-wrap-{{ $itemIndex }}">
                                                        <label class="mr-2 text-[10px] font-semibold uppercase tracking-[0.18em] text-slate-500">Qty</label>
                                                        <input type="number" inputmode="numeric" step="1" name="venue_equipment_quantities[{{ $venueName }}][{{ $itemName }}]" min="1" max="{{ $itemAvailable }}" value="{{ $itemQuantity }}" placeholder="1" aria-label="Quantity of {{ $itemName }} for {{ $venueName }}" {{ $isSelected ? 'required' : 'disabled' }} class="w-24 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 shadow-sm focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-100" placeholder="Enter qty" aria-label="{{ $venueName }} {{ $itemName }} quantity">
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>

                <section id="venue-default-equipment-panel" class="hidden rounded-[32px] border border-emerald-200 bg-emerald-50/70 p-7 shadow-sm">
                    <div class="mb-5 border-b border-emerald-200 pb-4">
                        <div class="flex items-center justify-between gap-4">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-emerald-700">Facility Equipment Included</p>
                                <p class="mt-1 text-sm text-emerald-700">This facility already includes the following equipment.</p>
                            </div>
                            <span class="inline-flex items-center rounded-full border border-emerald-200 bg-white px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.18em] text-emerald-700">Included by facility</span>
                        </div>
                    </div>
                    <ul id="venue-default-equipment-list" class="space-y-2 text-sm text-emerald-800"></ul>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-slate-50 p-7 shadow-sm">
                    <div class="mb-5 flex items-center justify-between gap-4 border-b border-slate-200 pb-4">
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Selected Items Summary</p>
                        </div>
                        <span class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-[10px] font-semibold uppercase tracking-[0.2em] text-emerald-700">Live</span>
                    </div>
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        <div class="rounded-2xl border border-slate-200 bg-white p-4">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500">Activity</p>
                            <p id="summary-activity" class="mt-2 text-sm font-semibold text-slate-800">Not specified</p>
                        </div>
                        <div class="rounded-2xl border border-slate-200 bg-white p-4">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500">Facility</p>
                            <p id="summary-venue" class="mt-2 text-sm font-semibold text-slate-800">Not selected</p>
                        </div>
                        <div class="rounded-2xl border border-slate-200 bg-white p-4">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500">Date</p>
                            <p id="summary-date" class="mt-2 text-sm font-semibold text-slate-800">Not selected</p>
                        </div>
                        <div class="rounded-2xl border border-slate-200 bg-white p-4">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500">Time</p>
                            <p id="summary-time" class="mt-2 text-sm font-semibold text-slate-800">Not selected</p>
                        </div>
                    </div>
                    <div class="mt-4 rounded-2xl border border-slate-200 bg-white p-4">
                        <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-slate-500">Equipment</p>
                        <ul id="summary-equipment" class="mt-2 space-y-1 text-sm text-slate-700">
                            <li class="text-slate-500">No additional equipment selected</li>
                        </ul>
                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-slate-50 p-7 shadow-sm">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Name</p>
                            <input type="text" value="{{ $currentUser?->name ?? old('name', '') }}" readonly class="mt-2 w-full rounded-3xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600 cursor-not-allowed">
                        </div>
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Position</p>
                            <input type="text" value="{{ $currentUser?->position ?: ($currentUser?->requestPosition() ?? 'Position not provided') }}" readonly class="mt-2 w-full rounded-3xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600 cursor-not-allowed">
                            {{-- Same rule as the server (User::requestPosition): new accounts have no position yet. --}}
                            <input type="hidden" name="requested_by_position" value="{{ $currentUser?->requestPosition() ?? ($isExternal ? 'External Partner' : '') }}">
                        </div>
                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Section IV. Priority</p>
                    </div>
                    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[1.2fr_0.8fr]">
                        <div class="rounded-3xl border border-slate-200 bg-slate-50 p-5 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-[0.16em] text-slate-600">Request Classification</p>
                            <div class="mt-4 flex items-center gap-3">
                                <div class="flex h-10 w-10 items-center justify-center rounded-2xl bg-{{ $classificationTone === 'amber' ? 'amber' : ($classificationTone === 'sky' ? 'sky' : 'emerald') }}-100 text-{{ $classificationTone === 'amber' ? 'amber' : ($classificationTone === 'sky' ? 'sky' : 'emerald') }}-700">
                                    @if ($classificationTone === 'amber')
                                        <span class="text-lg">🟡</span>
                                    @elseif ($classificationTone === 'sky')
                                        <span class="text-lg">🔵</span>
                                    @else
                                        <span class="text-lg">🟢</span>
                                    @endif
                                </div>
                                <div>
                                    <p class="text-sm font-semibold text-slate-900">Priority Level:</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-700">{{ $requestClassification }}</p>
                                </div>
                            </div>
                            <div id="urgent-request-indicator" class="mt-4 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 {{ $urgentRequested && !$isExternal ? '' : 'hidden' }}">
                                <span class="font-semibold">🔴 Urgent Processing Requested</span>
                            </div>
                        </div>
                        <div class="rounded-3xl border border-amber-200 bg-amber-50/80 p-5 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-[0.16em] text-amber-700">Urgent Request</p>
                            @if ($isExternal)
                                <p class="mt-3 text-xs leading-5 text-slate-600">Urgent processing is for PIT requestors only.</p>
                            @else
                                <p class="mt-3 text-xs leading-5 text-slate-600">For events today only. Requires a reason and a supporting document.</p>
                                <label class="mt-4 flex items-start gap-3 cursor-pointer">
                                    <input type="checkbox" name="is_emergency" id="urgent-processing-checkbox" value="1" {{ old('is_emergency') ? 'checked' : '' }} class="mt-1 h-4 w-4 rounded border-amber-300 text-amber-600">
                                    <span class="text-sm font-semibold text-amber-800">Request Urgent Processing</span>
                                </label>
                                <div id="urgent-justification-wrap" class="mt-4 {{ old('is_emergency') ? '' : 'hidden' }} rounded-3xl border border-amber-200 bg-white p-3">
                                    <label for="emergency-office" class="text-xs font-semibold text-amber-700">Issuing Priority Office</label>
                                    <select name="emergency_office" id="emergency-office" class="mt-2 w-full rounded-2xl border border-slate-200 px-3 py-2 text-sm" {{ old('is_emergency') ? '' : 'disabled' }}>
                                        <option value="">Select office</option>
                                        <option value="CHED" @selected(old('emergency_office') === 'CHED')>CHED</option>
                                        <option value="OP" @selected(old('emergency_office') === 'OP')>Office of the President</option>
                                        <option value="OVP" @selected(old('emergency_office') === 'OVP')>Office of the Vice President</option>
                                    </select>
                                    @error('emergency_office')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                    <label for="emergency-justification" class="mt-3 block text-xs font-semibold text-amber-700">Reason for Urgent Processing</label>
                                    <textarea name="emergency_justification" id="emergency-justification" rows="3" class="mt-2 w-full rounded-2xl border border-slate-200 px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-amber-500" placeholder="Describe why this request requires urgent processing" {{ old('is_emergency') ? '' : 'disabled' }}>{{ old('emergency_justification') }}</textarea>
                                    @error('emergency_justification')
                                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif
                        </div>
                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Section V. Documents</p>
                    </div>

                    <div class="space-y-6">
                        {{-- DEC16-01: the outsider form has no Activity Proposal; it asks for the Request Letter below. --}}
                        @if (! $isExternal && ($isStudent || $isFaculty || \App\Services\ActivityProposals::enabled()))
                            {{-- Activity Proposal (Additional Part 2: required for every request) --}}
                            <div>
                                <label for="activity_proposal_file" class="mb-3 block text-sm font-semibold text-slate-700">
                                    Activity Proposal
                                    @if ($isExternal && ! $isStudent && ! $isFaculty)
                                        <span class="text-xs font-normal text-slate-500">(optional)</span>
                                    @else
                                        <span class="required-asterisk">*</span>
                                    @endif
                                </label>
                                <p class="mb-3 text-xs text-slate-500">Describe the activity, its objectives and how the facility and equipment will be used.</p>
                                <div data-upload-box class="rounded-[32px] border-2 border-dashed border-slate-300 bg-slate-50 px-8 pb-8 pt-8 transition duration-200 hover:border-emerald-400">
                                    <div class="space-y-3 text-center">
                                        <svg class="mx-auto h-14 w-14 text-slate-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                            <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                        <div class="flex flex-col items-center gap-1 text-sm text-slate-600 sm:flex-row sm:justify-center">
                                            <label for="activity_proposal_file" class="relative cursor-pointer rounded-full bg-white px-4 py-2 text-sm font-semibold text-emerald-600 shadow-sm hover:text-emerald-500 focus-within:outline-none focus-within:ring-2 focus-within:ring-offset-2 focus-within:ring-emerald-500">
                                                <span data-upload-action-label>Upload a file</span>
                                                <input id="activity_proposal_file" name="activity_proposal_file" type="file" accept=".pdf,.jpeg,.jpg,.png" class="sr-only" @if(($errors->any() && session('staged_uploads.activity_proposal_file')) || ($editingRequest?->activity_proposal_file || $editingRequest?->proposal_file)) data-kept="1" @endif>
                                            </label>
                                            <span>or drag and drop</span>
                                        </div>
                                        <p class="text-xs text-slate-500">PDF, JPEG, PNG up to 10MB</p>
                                        @if($editingRequest && ($editingRequest->activity_proposal_file || $editingRequest->proposal_file))
                                            <p class="text-xs font-medium text-emerald-700" data-current-document="activity_proposal">Current file: {{ data_get($editingRequest->document_metadata, 'activity_proposal.original_name') ?? data_get($editingRequest->document_metadata, 'proposal_file.original_name') ?? 'the uploaded file' }}. It is kept unless you upload a replacement.</p>
                                        @endif
                                        <div data-upload-progress class="mt-3 hidden">
                                            <div class="mb-2 flex items-center justify-between gap-4 text-xs text-slate-600">
                                                <span data-upload-file-name class="truncate max-w-[220px] text-left">activity-proposal.pdf</span>
                                                <span data-upload-percent>0%</span>
                                            </div>
                                            <div class="h-2.5 overflow-hidden rounded-full bg-slate-200">
                                                <div data-upload-bar class="h-full w-0 rounded-full bg-emerald-600 transition-all duration-300"></div>
                                            </div>
                                        </div>
                                        <p data-upload-status class="hidden text-xs font-medium text-slate-700">Uploading...</p>
                                        <div data-upload-error class="mt-3 hidden flex items-center justify-between gap-3 rounded-2xl border border-red-200 bg-red-50 px-3 py-2 text-left text-sm text-red-700">
                                            <div>
                                                <div class="font-semibold">Upload failed</div>
                                                <div class="text-xs text-red-600">Connection lost</div>
                                            </div>
                                            <button type="button" data-retry-upload class="rounded-full border border-red-200 bg-white px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100">Retry</button>
                                        </div>
                                    </div>
                                </div>
                                <div data-upload-file-card class="mt-3 hidden rounded-2xl border border-slate-200 bg-white p-3">
                                    <div class="flex items-center justify-between gap-3">
                                        <div class="flex min-w-0 items-center gap-3">
                                            <div class="flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200 bg-slate-100 text-slate-600">
                                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path d="M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path>
                                                    <path d="M14 2v6h6"></path>
                                                    <path d="M9 13h6M9 17h6"></path>
                                                </svg>
                                            </div>
                                            <div class="min-w-0">
                                                <div data-upload-filename class="truncate text-sm font-semibold text-slate-900">Activity Proposal</div>
                                                <div data-upload-subtitle class="text-xs text-slate-600">Activity Proposal</div>
                                            </div>
                                        </div>
                                        <div data-upload-check class="flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-1 text-[10px] font-semibold uppercase tracking-[0.12em] text-emerald-700">
                                            <span>Ready</span>
                                        </div>
                                    </div>
                                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-200">
                                        <div data-upload-file-progress class="h-full w-full rounded-full bg-emerald-600"></div>
                                    </div>
                                </div>
                                <div id="activity-proposal-preview" class="mt-3 hidden">
                                    <p class="flex items-center justify-between gap-3 text-sm text-slate-600">Selected file: <span id="activity-proposal-name" class="font-medium"></span><button type="button" data-remove-file="activity_proposal_file" class="shrink-0 text-xs font-semibold text-red-600 hover:text-red-700" aria-label="Remove activity proposal">Remove</button></p>
                                </div>
                                @if ($errors->any() && session('staged_uploads.activity_proposal_file'))
                                    {{-- REQ-05: the file from the failed submission is kept. --}}
                                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" data-kept-file="activity_proposal_file">
                                        <input type="hidden" name="kept_activity_proposal_file" value="{{ session('staged_uploads.activity_proposal_file.token') }}">
                                        <span>We kept your activity proposal: <strong>{{ session('staged_uploads.activity_proposal_file.name') }}</strong>. You don't need to upload it again; choose a new file only to replace it.</span>
                                        <button type="button" data-discard-kept="activity_proposal_file" class="text-xs font-semibold text-red-600 hover:text-red-700">Remove</button>
                                    </div>
                                @endif
                                @error('activity_proposal_file')
                                    <p class="mt-2 text-sm text-red-500">{{ $message }}</p>
                                @enderror
                                {{-- DEC15-001 §4: outsiders submit a document without the Draft/Final Copy classification. --}}
                                @if (\App\Services\ActivityProposals::enabled() && ! $isExternal)
                                    @php $submissionType = old('proposal_submission_type'); @endphp
                                    <fieldset class="mt-4">
                                        <legend class="text-sm font-semibold text-slate-700">Is this the final copy? @unless($editingRequest || ($isExternal && ! $isStudent && ! $isFaculty))<span class="required-asterisk">*</span>@endunless</legend>
                                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                            <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-slate-200 bg-white p-3 text-sm has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50">
                                                <input type="radio" name="proposal_submission_type" value="draft" class="mt-0.5 text-emerald-600" @checked($submissionType === 'draft') @unless($editingRequest || ($isExternal && ! $isStudent && ! $isFaculty)) required @endunless>
                                                <span><span class="block font-semibold text-slate-800">Draft / Preliminary Copy</span><span class="text-xs text-slate-500">Submit the final copy later, before the deadline.</span></span>
                                            </label>
                                            <label class="flex cursor-pointer items-start gap-3 rounded-2xl border border-slate-200 bg-white p-3 text-sm has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50">
                                                <input type="radio" name="proposal_submission_type" value="final" class="mt-0.5 text-emerald-600" @checked($submissionType === 'final')>
                                                <span><span class="block font-semibold text-slate-800">Final Copy</span><span class="text-xs text-slate-500">Complete and ready for Supply Office verification.</span></span>
                                            </label>
                                        </div>
                                        @error('proposal_submission_type')
                                            <p class="mt-2 text-sm text-red-500">{{ $message }}</p>
                                        @enderror
                                    </fieldset>
                                @endif
                            </div>
                        @endif
                        @if ($isExternal)
                            {{-- DEC16-01: outsiders upload one required Request Letter (no receipt or payment at submission). --}}
                            <div>
                                <label for="request_letter_file" class="mb-3 block text-sm font-semibold text-slate-700">
                                    Request Letter <span class="required-asterisk">*</span>
                                </label>
                                <p class="mb-3 text-xs text-slate-500">Upload an official request letter addressed to the appropriate PIT authority, stating the purpose of the activity, requested facility, proposed schedule, and other relevant details.</p>
                                <div data-upload-box data-request-letter-box class="rounded-[32px] border-2 border-dashed border-slate-300 bg-slate-50 px-8 pb-8 pt-8 transition duration-200 hover:border-emerald-400">
                                    <div class="space-y-3 text-center">
                                        <svg class="mx-auto h-14 w-14 text-slate-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                            <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                        <div class="flex flex-col items-center gap-1 text-sm text-slate-600 sm:flex-row sm:justify-center">
                                            <label for="request_letter_file" class="relative cursor-pointer rounded-full bg-white px-4 py-2 text-sm font-semibold text-emerald-600 shadow-sm hover:text-emerald-500 focus-within:outline-none focus-within:ring-2 focus-within:ring-offset-2 focus-within:ring-emerald-500">
                                                <span data-upload-action-label>Upload a file</span>
                                                <input id="request_letter_file" name="request_letter_file" type="file" accept=".pdf,.jpeg,.jpg,.png,application/pdf,image/jpeg,image/png" aria-required="true" class="sr-only" @if(($errors->any() && session('staged_uploads.request_letter_file')) || $editingRequest?->request_letter_file) data-kept="1" @endif>
                                            </label>
                                            <span>or drag and drop</span>
                                        </div>
                                        <p class="text-xs text-slate-500">PDF, JPEG, PNG up to 10MB</p>
                                        @if($editingRequest && $editingRequest->request_letter_file)
                                            <p class="text-xs font-medium text-emerald-700" data-current-document="request_letter">Current file: {{ data_get($editingRequest->document_metadata, 'request_letter.original_name') ?? 'the uploaded file' }}. It is kept unless you upload a replacement.</p>
                                        @endif
                                        <div data-upload-progress class="mt-3 hidden">
                                            <div class="mb-2 flex items-center justify-between gap-4 text-xs text-slate-600">
                                                <span data-upload-file-name class="truncate max-w-[220px] text-left">request-letter.pdf</span>
                                                <span data-upload-percent>0%</span>
                                            </div>
                                            <div class="h-2.5 overflow-hidden rounded-full bg-slate-200">
                                                <div data-upload-bar class="h-full w-0 rounded-full bg-gradient-to-r from-cyan-400 to-emerald-400 transition-all duration-300"></div>
                                            </div>
                                        </div>
                                        <p data-upload-status class="hidden text-xs font-medium text-cyan-400">Uploading...</p>
                                        <div data-upload-error class="mt-3 hidden flex items-center justify-between gap-3 rounded-2xl border border-red-200 bg-red-50 px-3 py-2 text-left text-sm text-red-700">
                                            <div>
                                                <div class="font-semibold">Upload failed</div>
                                                <div class="text-xs text-red-600">Connection lost</div>
                                            </div>
                                            <button type="button" data-retry-upload class="rounded-full border border-red-200 bg-white px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-100">Retry</button>
                                        </div>
                                    </div>
                                </div>
                                <div data-upload-file-card class="mt-3 hidden rounded-2xl border border-slate-200 bg-slate-900/20 p-3 shadow-inner shadow-slate-950/10">
                                    <div class="flex items-center justify-between gap-3">
                                        <div class="flex min-w-0 items-center gap-3">
                                            <div class="flex h-10 w-10 items-center justify-center rounded-xl border border-slate-500/30 bg-slate-800/80 text-slate-200">
                                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path d="M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path>
                                                    <path d="M14 2v6h6"></path>
                                                    <path d="M9 13h6M9 17h6"></path>
                                                </svg>
                                            </div>
                                            <div class="min-w-0">
                                                <div data-upload-filename class="truncate text-sm font-semibold text-slate-100">Request Letter</div>
                                                <div data-upload-subtitle class="text-xs text-slate-400">Request Letter</div>
                                            </div>
                                        </div>
                                        <div data-upload-check class="flex items-center gap-1 rounded-full bg-emerald-500/10 px-2 py-1 text-[10px] font-semibold uppercase tracking-[0.12em] text-emerald-300">
                                            <span>Ready</span>
                                        </div>
                                    </div>
                                    <div class="mt-3 h-2 overflow-hidden rounded-full bg-slate-700">
                                        <div data-upload-file-progress class="h-full w-full rounded-full bg-gradient-to-r from-cyan-400 to-emerald-400"></div>
                                    </div>
                                </div>
                                <div id="request-letter-preview" class="mt-3 hidden">
                                    <p class="flex items-center justify-between gap-3 text-sm text-slate-600">Selected file: <span id="request-letter-name" class="font-medium"></span><button type="button" data-remove-file="request_letter_file" class="shrink-0 text-xs font-semibold text-red-600 hover:text-red-700" aria-label="Remove request letter">Remove</button></p>
                                </div>
                                @if ($errors->any() && session('staged_uploads.request_letter_file'))
                                    {{-- REQ-05: the file from the failed submission is kept. --}}
                                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" data-kept-file="request_letter_file">
                                        <input type="hidden" name="kept_request_letter_file" value="{{ session('staged_uploads.request_letter_file.token') }}">
                                        <span>We kept your Request Letter: <strong>{{ session('staged_uploads.request_letter_file.name') }}</strong>. You don't need to upload it again; choose a new file only to replace it.</span>
                                        <button type="button" data-discard-kept="request_letter_file" class="text-xs font-semibold text-red-600 hover:text-red-700">Remove</button>
                                    </div>
                                @endif
                                @error('request_letter_file')
                                    <p class="mt-2 text-sm text-red-500">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif

                    </div>
                </section>

                <section class="rounded-[32px] border border-slate-200 bg-white p-7 shadow-sm">
                    <div class="mb-5 border-b border-slate-200 pb-4">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.24em] text-slate-500">Submission checklist</p>
                    </div>
                    <div id="submission-checklist-alert" role="alert" aria-live="assertive" class="mb-4 hidden rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"></div>
                    <div class="space-y-3">
                        <div class="flex items-start gap-3">
                            <input id="checklist-required-fields" type="checkbox" disabled class="mt-1 h-4 w-4 rounded border-slate-300 text-emerald-600">
                            <button type="button" data-checklist-target="checklist-required-fields" class="flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-left text-sm text-slate-700 transition hover:border-slate-300 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-emerald-500/30">
                                {{ $isExternal ? 'All required fields are completed.' : 'All required fields are completed' }}
                                <span id="checklist-required-hint" class="mt-0.5 block hidden text-xs font-normal text-amber-700" aria-live="polite"></span>
                            </button>
                        </div>
                        <div class="flex items-start gap-3">
                            <input id="checklist-venue-availability" type="checkbox" disabled class="mt-1 h-4 w-4 rounded border-slate-300 text-emerald-600">
                            <button type="button" data-checklist-target="checklist-venue-availability" class="flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-left text-sm text-slate-700 transition hover:border-slate-300 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-emerald-500/30">
                                {{ $isExternal ? 'Facility, schedule, and equipment details are complete.' : 'Facility, schedule and equipment are complete' }}
                            </button>
                        </div>
                        <div class="flex items-start gap-3">
                            <input id="checklist-document-upload" type="checkbox" disabled class="mt-1 h-4 w-4 rounded border-slate-300 text-emerald-600">
                            <button type="button" data-checklist-target="checklist-document-upload" class="flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-left text-sm text-slate-700 transition hover:border-slate-300 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-emerald-500/30">
                                <span id="checklist-document-label">{{ $isExternal ? 'Required Request Letter is uploaded.' : 'Supporting documents uploaded' }}</span>
                            </button>
                        </div>
                    </div>
                </section>

                <div class="rounded-[24px] border border-slate-200 bg-white p-4 shadow-sm sm:p-5">
                    <p class="text-sm leading-6 text-slate-600">By submitting, I confirm that the information above is true and complete.</p>
                </div>

                <div class="flex flex-col-reverse gap-3 pt-2 md:flex-row md:items-center md:justify-end md:pt-4">
                    <a href="{{ route('requestor.index', ['tab' => 'dashboard']) }}" class="inline-flex items-center justify-center rounded-[20px] border border-slate-200 bg-white px-5 py-3 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-100">
                        Cancel
                    </a>
                    <button type="submit" class="inline-flex w-full items-center justify-center gap-2 rounded-[20px] bg-emerald-600 px-6 py-3.5 text-sm font-semibold text-white shadow-lg shadow-emerald-600/20 transition hover:bg-emerald-700 md:w-auto md:px-8">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        {{ $editingRequest ? 'Save Changes' : 'Submit Request' }}
                    </button>
                </div>
                </div>
            </div>
        </div>
    </section>
</div>
</form>
<dialog id="venue-calendar-modal" style="width:min(96vw,1100px);max-width:none;height:min(92vh,900px);max-height:92vh;margin:auto" class="overflow-hidden rounded-2xl border-0 p-0 shadow-2xl backdrop:bg-slate-950/60">
    <div class="relative flex h-full flex-col bg-white">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-white px-4 py-3 sm:px-6">
            <div>
                <h2 id="venue-calendar-modal-title" class="text-lg font-semibold text-slate-900">Facility calendar</h2>
                <p id="venue-calendar-selection-status" class="mt-1 text-sm text-slate-600" aria-live="polite">Select a start date, then an end date. The end date is inclusive.</p>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" data-close-venue-calendar class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100" aria-label="Close facility calendar">Cancel</button>
                <button type="button" data-apply-venue-calendar-dates disabled class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300">Use dates</button>
            </div>
        </div>
        <iframe id="venue-calendar-modal-frame" title="Choose reservation date range" class="min-h-0 w-full flex-1 bg-slate-50" src="about:blank"></iframe>
        <section id="venue-calendar-confirmation" hidden role="alertdialog" aria-modal="true" aria-labelledby="venue-calendar-confirmation-title" aria-describedby="venue-calendar-confirmation-description" class="absolute inset-0 z-10 hidden items-center justify-center bg-slate-950/50 p-4">
            <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-5 shadow-2xl sm:p-6">
                <h3 id="venue-calendar-confirmation-title" class="text-lg font-semibold text-slate-900">Use these reservation dates?</h3>
                <p id="venue-calendar-confirmation-description" class="mt-2 text-sm leading-6 text-slate-600"></p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button type="button" data-cancel-calendar-date-confirmation class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-500">Keep selecting</button>
                    <button type="button" data-confirm-calendar-dates class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-emerald-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">Yes, use dates</button>
                </div>
            </div>
        </section>
    </div>
</dialog>
<script>
    window.syncVenueScheduleDuration = (group) => {
        const duration = group.querySelector('input[type="radio"][name$="[reservation_duration]"]:checked')?.value || 'specific_time';
        const startTime = group.querySelector('input[name$="[start_time]"]');
        const endTime = group.querySelector('input[name$="[end_time]"]');
        if (!startTime || !endTime) return;

        const wholeDay = duration === 'whole_day';
        startTime.readOnly = wholeDay;
        endTime.readOnly = wholeDay;
        if (!wholeDay) {
            // REQ-06: times filled in by "Whole day" are cleared when switching back,
            // so the requestor starts from empty fields instead of deleting 08:00/17:00.
            [['08:00', startTime], ['17:00', endTime]].forEach(([value, field]) => {
                if (field.dataset.autoFilled !== '1') return;
                delete field.dataset.autoFilled;
                if (field.value !== value) return;
                field.value = '';
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            });
            return;
        }

        [['08:00', startTime], ['17:00', endTime]].forEach(([value, field]) => {
            if (field.value === value) return;
            field.value = value;
            field.dataset.autoFilled = '1';
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.dispatchEvent(new Event('change', { bubbles: true }));
        });
    };

    document.addEventListener('change', (event) => {
        const radio = event.target;
        if (!(radio instanceof HTMLInputElement) || radio.type !== 'radio' || !radio.name.endsWith('[reservation_duration]')) return;
        const group = radio.closest('[data-venue-schedule]');
        if (group) window.syncVenueScheduleDuration(group);
    });

    document.querySelectorAll('[data-venue-schedule]').forEach((group) => {
        window.syncVenueScheduleDuration(group);
    });

    const initializeVenueCapacityWarning = () => {
        const form = document.getElementById('request-form');
        const participantCountInput = form?.querySelector('[name="expected_participants"]');
        const capacityWarningBanner = document.getElementById('capacity-warning-banner');
        if (!form || !participantCountInput || !capacityWarningBanner) return;

        const venueCapacities = JSON.parse(form.dataset.venueCapacities || '{}');
        const updateVenueCapacityWarning = () => {
            const participants = Number(participantCountInput.value);
            const selectedVenues = [...form.querySelectorAll('[name="venue[]"]:checked')];
            const exceededVenues = selectedVenues
                .map((venueInput) => ({
                    name: venueInput.value,
                    capacity: Number(venueCapacities[venueInput.value]),
                }))
                .filter(({ capacity }) => Number.isFinite(capacity) && capacity > 0 && participants > capacity);

            if (!Number.isInteger(participants) || participants < 1 || exceededVenues.length === 0) {
                capacityWarningBanner.textContent = '';
                capacityWarningBanner.classList.add('hidden');
                return;
            }

            const venueDetails = exceededVenues
                .map(({ name, capacity }) => `${name} (maximum ${capacity})`)
                .join(', ');
            if (form.querySelector('[data-venue-participants]')) {
                capacityWarningBanner.classList.add('hidden');
                return; // D2 rules handle capacity per venue.
            }
            capacityWarningBanner.textContent = `The expected ${participants} participants exceed the capacity of: ${venueDetails}. You may still submit the request, but the Supply Office will need to review it.`;
            capacityWarningBanner.classList.remove('hidden');
        };

        participantCountInput.addEventListener('input', updateVenueCapacityWarning);
        form.querySelectorAll('[name="venue[]"]').forEach((venueInput) => {
            venueInput.addEventListener('change', updateVenueCapacityWarning);
        });
        updateVenueCapacityWarning();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeVenueCapacityWarning, { once: true });
    } else {
        initializeVenueCapacityWarning();
    }

    // REQ-05: a file kept from a failed submission counts as uploaded.
    window.pitfrHasFile = window.pitfrHasFile || ((input) => Boolean(input?.files?.length || input?.dataset?.kept === '1'));
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-discard-kept]');
        if (!button) return;
        const field = button.dataset.discardKept;
        document.querySelector(`[data-kept-file="${field}"]`)?.remove();
        const input = document.querySelector(`input[type="file"][name="${field}"]`);
        if (input) delete input.dataset.kept;
    });
    document.addEventListener('change', (event) => {
        const input = event.target;
        if (input?.type === 'file' && input.files?.length && input.dataset.kept) {
            // A newly chosen file replaces the kept one.
            delete input.dataset.kept;
            document.querySelector(`[data-kept-file="${input.name}"]`)?.remove();
        }
    });

    // REQ-03: today's date in Asia/Manila, from the server.
    window.pitfrUrgentToday = @json(now()->timezone(config('app.timezone'))->toDateString());
    const urgentToday = window.pitfrUrgentToday;
    const initializeUrgentDateLimit = () => {
        const form = document.getElementById('request-form');
        const urgent = form?.querySelector('[name="is_emergency"]');
        if (!form || !urgent) return;
        const dateInputs = () => [...form.querySelectorAll('input[type="date"][name^="venue_schedules"]')];
        const apply = () => {
            dateInputs().forEach((input) => {
                if (urgent.checked) {
                    input.dataset.normalMax = input.dataset.normalMax ?? (input.max || '');
                    input.min = urgentToday;
                    input.max = urgentToday;
                    if (input.value && input.value !== urgentToday) {
                        input.value = urgentToday;
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                } else {
                    input.min = urgentToday;
                    input.max = input.dataset.normalMax || '';
                }
            });
        };
        urgent.addEventListener('change', apply);
        apply();
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeUrgentDateLimit, { once: true });
    } else {
        initializeUrgentDateLimit();
    }

    // D2: a venue whose capacity is below its participant count cannot be selected
    // unless the requestor asks for a capacity exception with a reason.
    const initializeVenueCapacityRules = () => {
        const form = document.getElementById('request-form');
        const totalInput = form?.querySelector('[name="expected_participants"]');
        if (!form || !totalInput || !form.querySelector('[data-venue-participants]')) return;

        const cards = [...form.querySelectorAll('[data-venue-option]')];
        const update = () => {
            const total = Number(totalInput.value);
            cards.forEach((card) => {
                const checkbox = card.querySelector('input[name="venue[]"]');
                const participantsInput = card.querySelector('[data-venue-participants]');
                const block = card.querySelector('[data-capacity-block]');
                const exception = card.querySelector('[data-capacity-exception]');
                const reason = card.querySelector('[data-capacity-exception-reason]');
                if (!checkbox || !participantsInput) return;

                if (!participantsInput.dataset.userEdited) {
                    participantsInput.value = Number.isInteger(total) && total > 0 ? total : '';
                }
                participantsInput.max = Number.isInteger(total) && total > 0 ? total : '';

                const capacity = Number(card.dataset.venueCapacity);
                const count = Number(participantsInput.value || total);
                const overCapacity = Number.isFinite(capacity) && capacity > 0 && Number.isInteger(count) && count > capacity;
                const hasReason = (reason?.value || '').trim() !== '';
                // The exception is open once requested (or when a reason was kept after an error).
                const exceptionOpen = overCapacity && (card.dataset.exceptionOpen === '1' || hasReason);

                card.classList.toggle('opacity-60', overCapacity && !exceptionOpen);
                block?.classList.toggle('hidden', !overCapacity);
                exception?.classList.toggle('hidden', !overCapacity);
                card.querySelector('[data-capacity-exception-fields]')?.classList.toggle('hidden', !exceptionOpen);
                card.querySelector('[data-capacity-exception-toggle]')?.classList.toggle('hidden', exceptionOpen);
                if (reason) reason.required = exceptionOpen && checkbox.checked;
                if (block && overCapacity) {
                    block.textContent = `Capacity ${capacity} — below the ${count} participants at this facility. Lower the number if your group is split across facilities, or choose another facility.`;
                }
                if (!overCapacity && card.dataset.exceptionOpen === '1') {
                    delete card.dataset.exceptionOpen; // fits again: no exception needed
                    if (reason) { reason.value = ''; reason.required = false; }
                }
                const blocked = overCapacity && !exceptionOpen;
                checkbox.disabled = blocked;
                if (blocked && checkbox.checked) {
                    checkbox.checked = false;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        };

        totalInput.addEventListener('input', update);
        cards.forEach((card) => {
            const participantsInput = card.querySelector('[data-venue-participants]');
            participantsInput?.addEventListener('input', () => {
                participantsInput.dataset.userEdited = '1';
                update();
            });
            if (participantsInput?.value) participantsInput.dataset.userEdited = '1';
            const checkbox = card.querySelector('input[name="venue[]"]');
            const reason = card.querySelector('[data-capacity-exception-reason]');
            const clearException = () => {
                delete card.dataset.exceptionOpen;
                if (reason) { reason.value = ''; reason.required = false; }
                card.querySelectorAll('[data-venue-schedule] .venue-schedule-input').forEach((input) => { input.value = ''; });
            };
            // Requesting the exception selects the venue: its reason and schedule appear in this card,
            // and the same availability check as any selected venue runs (on the change event).
            card.querySelector('[data-capacity-exception-toggle]')?.addEventListener('click', () => {
                card.dataset.exceptionOpen = '1';
                update();
                if (checkbox && !checkbox.checked) {
                    checkbox.disabled = false;
                    checkbox.checked = true;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                }
                update();
                reason?.focus();
            });
            card.querySelector('[data-capacity-exception-cancel]')?.addEventListener('click', () => {
                clearException();
                if (checkbox?.checked) {
                    checkbox.checked = false;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                }
                update();
            });
            checkbox?.addEventListener('change', () => {
                if (!checkbox.checked && card.dataset.exceptionOpen === '1') {
                    clearException();
                    update();
                }
            });
            if (reason?.value.trim()) card.dataset.exceptionOpen = '1';
            reason?.addEventListener('input', update);
        });
        update();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeVenueCapacityRules, { once: true });
    } else {
        initializeVenueCapacityRules();
    }

    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('request-form');
        if (!form) return;
        const requestContext = form.querySelector('[name="request_context"]');
        const organizationSelect = form.querySelector('[name="student_organization_id"]');
        const organizationGroup = document.getElementById('student-organization-group');
        const studentPersonalGuidance = document.getElementById('student-personal-guidance');
        const syncOrganizationVisibility = () => {
            if (organizationGroup && requestContext) {
                organizationGroup.classList.toggle('hidden', requestContext.value !== 'student_organization');
                if (requestContext.value !== 'student_organization' && organizationSelect) organizationSelect.value = '';
            }
            if (studentPersonalGuidance && requestContext) {
                studentPersonalGuidance.classList.toggle('hidden', requestContext.value === 'student_organization');
            }
        };
        requestContext?.addEventListener('change', syncOrganizationVisibility);
        organizationSelect?.addEventListener('change', function () {
            if (requestContext) requestContext.value = this.value ? 'student_organization' : 'personal';
            syncOrganizationVisibility();
        });
        syncOrganizationVisibility();

        const positionSelect = document.getElementById('requested_by_position');
        const otherPositionInput = document.getElementById('requested_by_position_other');
        if (positionSelect && otherPositionInput) {
            const updateOtherPosition = () => {
                const isOther = positionSelect.value === 'Other';
                otherPositionInput.classList.toggle('hidden', !isOther);
                otherPositionInput.disabled = !isOther;
                otherPositionInput.required = isOther;
            };

            positionSelect.addEventListener('change', updateOtherPosition);
            updateOtherPosition();
        }

        const collegeSelect = document.getElementById('college_id');
        const departmentSelect = document.getElementById('department_id');
        if (collegeSelect && departmentSelect) {
            const departmentOptions = Array.from(departmentSelect.options).map((option) => ({
                value: option.value,
                label: option.textContent,
                collegeId: option.dataset.collegeId || '',
            }));
            const selectedDepartment = departmentSelect.dataset.selected || departmentSelect.value;

            const filterDepartments = () => {
                const collegeId = collegeSelect.value;
                departmentSelect.innerHTML = '';
                departmentSelect.add(new Option('Select department', ''));
                departmentOptions
                    .filter((option) => option.value === '' || option.collegeId === collegeId)
                    .forEach((option) => departmentSelect.add(new Option(option.label, option.value)));

                const matchingOption = Array.from(departmentSelect.options).find((option) => option.value === selectedDepartment);
                departmentSelect.value = matchingOption ? selectedDepartment : '';
                departmentSelect.disabled = !collegeId || departmentSelect.dataset.profileLocked === '1';
            };

            departmentSelect.dataset.profileLocked = departmentSelect.disabled ? '1' : '0';
            collegeSelect.addEventListener('change', filterDepartments);
            filterDepartments();
        }

        // File input change handlers for preview
        const fileInputs = [
            { id: 'activity_proposal_file', previewId: 'activity-proposal-preview', nameId: 'activity-proposal-name' },
            { id: 'igp_receipt_file', previewId: 'igp-receipt-preview', nameId: 'igp-receipt-name' },
            { id: 'request_letter_file', previewId: 'request-letter-preview', nameId: 'request-letter-name' }
        ];

        const showInlineFileValidation = (input, message) => {
            const uploadBox = input.closest('[data-upload-box]');
            const parent = uploadBox ? uploadBox.parentElement : input.parentElement;
            if (!parent) return;

            const existingError = parent.querySelector('[data-file-validation-error]');
            if (existingError) {
                existingError.remove();
            }

            const error = document.createElement('div');
            error.setAttribute('role', 'alert');
            error.setAttribute('aria-live', 'assertive');
            error.dataset.fileValidationError = 'true';
            error.className = 'mt-3 flex items-start gap-2 rounded-2xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 shadow-sm';
            error.innerHTML = `
                <svg class="mt-0.5 h-4 w-4 shrink-0 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
                <span>${message}</span>
            `;

            parent.appendChild(error);
            input.focus();
        };

        fileInputs.forEach(({ id, previewId, nameId }) => {
            const input = document.getElementById(id);
            if (input) {
                input.addEventListener('change', function() {
                    const allowedExtensions = id === 'e_signature_file' ? ['jpg', 'jpeg', 'png'] : ['pdf', 'jpg', 'jpeg', 'png'];
                    const allowedMimeTypes = id === 'e_signature_file' ? ['image/jpeg', 'image/png'] : ['application/pdf', 'image/jpeg', 'image/png'];
                    const maxFileSize = 10 * 1024 * 1024;
                    const file = this.files[0];
                    const extension = file?.name.split('.').pop()?.toLowerCase();

                    const uploadBox = this.closest('[data-upload-box]');
                    const parent = uploadBox ? uploadBox.parentElement : this.parentElement;
                    const existingError = parent ? parent.querySelector('[data-file-validation-error]') : null;
                    if (existingError) {
                        existingError.remove();
                    }

                    if (file && file.size > maxFileSize) {
                        this.value = '';
                        showInlineFileValidation(this, 'File is too large. Please upload a file smaller than 10MB.');
                        updateChecklistState();
                        return;
                    }

                    if (file && (!allowedExtensions.includes(extension) || (file.type && !allowedMimeTypes.includes(file.type)))) {
                        this.value = '';
                        showInlineFileValidation(this, `Invalid file type. Please upload ${allowedExtensions.map((ext) => ext.toUpperCase()).join(', ')}.`);
                        updateChecklistState();
                        return;
                    }

                    const preview = document.getElementById(previewId);
                    const name = document.getElementById(nameId);
                    if (this.files.length > 0) {
                        if (name) name.textContent = this.files[0].name;
                        if (preview) preview.classList.remove('hidden');
                    } else {
                        if (preview) preview.classList.add('hidden');
                    }
                });
            }
        });

        form.querySelectorAll('[data-remove-file]').forEach((button) => {
            button.addEventListener('click', () => {
                const input = document.getElementById(button.dataset.removeFile);
                const preview = input ? document.getElementById(fileInputs.find((item) => item.id === input.id)?.previewId) : null;
                const uploadBox = input ? input.closest('[data-upload-box]') : null;
                const parent = uploadBox ? uploadBox.parentElement : null;
                if (parent) {
                    const existingError = parent.querySelector('[data-file-validation-error]');
                    if (existingError) {
                        existingError.remove();
                    }
                }
                if (input) {
                    input.value = '';
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
                if (preview) preview.classList.add('hidden');
            });
        });

    });

    const initializeRequestFormDraftUi = () => {
        const form = document.getElementById('request-form');
        if (!form || form.dataset.requestDraftUiInitialized === '1') return;
        form.dataset.requestDraftUiInitialized = '1';
        const venueCalendarModal = document.getElementById('venue-calendar-modal');
        const venueCalendarFrame = document.getElementById('venue-calendar-modal-frame');
        const venueCalendarTitle = document.getElementById('venue-calendar-modal-title');
        const venueCalendarSelectionStatus = document.getElementById('venue-calendar-selection-status');
        const applyVenueCalendarDates = venueCalendarModal?.querySelector('[data-apply-venue-calendar-dates]');
        const venueCalendarConfirmation = document.getElementById('venue-calendar-confirmation');
        const venueCalendarConfirmationDescription = document.getElementById('venue-calendar-confirmation-description');
        const cancelVenueCalendarConfirmation = venueCalendarConfirmation?.querySelector('[data-cancel-calendar-date-confirmation]');
        const confirmVenueCalendarDates = venueCalendarConfirmation?.querySelector('[data-confirm-calendar-dates]');
        let selectedCalendarRange = null;
        let pendingCalendarRange = null;
        let pendingCalendarVenue = '';
        const setCalendarConfirmationVisible = (visible) => {
            if (!venueCalendarConfirmation) return;
            venueCalendarConfirmation.hidden = !visible;
            venueCalendarConfirmation.classList.toggle('hidden', !visible);
            venueCalendarConfirmation.classList.toggle('flex', visible);
        };
        const closeVenueCalendarModal = () => {
            if (!venueCalendarModal?.open) return;
            setCalendarConfirmationVisible(false);
            venueCalendarModal.close();
            if (venueCalendarFrame) venueCalendarFrame.src = 'about:blank';
        };

        form.querySelectorAll('[data-open-venue-calendar]').forEach((button) => {
            button.addEventListener('click', () => {
                if (!venueCalendarModal || !venueCalendarFrame) return;
                const venueName = button.dataset.venueName || 'Facility';
                venueCalendarModal.dataset.venueName = venueName;
                selectedCalendarRange = null;
                pendingCalendarRange = null;
                pendingCalendarVenue = '';
                setCalendarConfirmationVisible(false);
                if (applyVenueCalendarDates) applyVenueCalendarDates.disabled = true;
                if (venueCalendarSelectionStatus) {
                    venueCalendarSelectionStatus.textContent = 'Select a start date, then an end date. The end date is inclusive.';
                }
                if (venueCalendarTitle) venueCalendarTitle.textContent = `${venueName} calendar`;
                venueCalendarFrame.src = button.dataset.calendarUrl || 'about:blank';
                venueCalendarModal.showModal();
            });
        });
        venueCalendarModal?.querySelector('[data-close-venue-calendar]')?.addEventListener('click', closeVenueCalendarModal);
        venueCalendarModal?.addEventListener('click', (event) => {
            if (event.target === venueCalendarModal) closeVenueCalendarModal();
        });
        venueCalendarModal?.addEventListener('close', () => {
            pendingCalendarRange = null;
            pendingCalendarVenue = '';
            setCalendarConfirmationVisible(false);
            if (venueCalendarFrame) venueCalendarFrame.src = 'about:blank';
        });
        venueCalendarModal?.addEventListener('cancel', (event) => {
            if (!venueCalendarConfirmation || venueCalendarConfirmation.hidden) return;
            event.preventDefault();
            cancelVenueCalendarConfirmation?.click();
        });
        window.addEventListener('message', (event) => {
            if (
                event.origin !== window.location.origin
                || event.source !== venueCalendarFrame?.contentWindow
                || event.data?.type !== 'venue-calendar-date-selected'
                || event.data.venue !== venueCalendarModal?.dataset.venueName
                || typeof event.data.startDate !== 'string'
                || typeof event.data.endDate !== 'string'
                || !/^\d{4}-\d{2}-\d{2}$/.test(event.data.startDate)
                || (event.data.endDate !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(event.data.endDate))
                || (event.data.endDate !== '' && event.data.endDate < event.data.startDate)
            ) {
                return;
            }

            // REQ-03: urgent requests can only be held today (institutional timezone).
            if (form.querySelector('[name="is_emergency"]')?.checked
                && (event.data.startDate !== window.pitfrUrgentToday || (event.data.endDate !== '' && event.data.endDate !== window.pitfrUrgentToday))) {
                selectedCalendarRange = null;
                if (applyVenueCalendarDates) applyVenueCalendarDates.disabled = true;
                if (venueCalendarSelectionStatus) {
                    venueCalendarSelectionStatus.textContent = `Urgent requests can only be held today (${window.pitfrUrgentToday}). Select today on the calendar.`;
                }
                return;
            }

            selectedCalendarRange = event.data.endDate
                ? { startDate: event.data.startDate, endDate: event.data.endDate }
                : null;
            if (venueCalendarSelectionStatus) {
                venueCalendarSelectionStatus.textContent = event.data.endDate
                    ? `${event.data.startDate} – ${event.data.endDate} (inclusive). Choose “Use dates” to apply.`
                    : `Start date: ${event.data.startDate}. Now select the end date (inclusive).`;
            }
            if (applyVenueCalendarDates) applyVenueCalendarDates.disabled = !selectedCalendarRange;
        });
        applyVenueCalendarDates?.addEventListener('click', () => {
            if (!selectedCalendarRange || !venueCalendarModal?.dataset.venueName) return;

            pendingCalendarRange = { ...selectedCalendarRange };
            pendingCalendarVenue = venueCalendarModal.dataset.venueName;
            if (venueCalendarConfirmationDescription) {
                venueCalendarConfirmationDescription.textContent = `${pendingCalendarVenue}: ${pendingCalendarRange.startDate} – ${pendingCalendarRange.endDate} (inclusive).`;
            }
            setCalendarConfirmationVisible(true);
            cancelVenueCalendarConfirmation?.focus();
        });

        cancelVenueCalendarConfirmation?.addEventListener('click', () => {
            pendingCalendarRange = null;
            pendingCalendarVenue = '';
            setCalendarConfirmationVisible(false);
            if (applyVenueCalendarDates) {
                applyVenueCalendarDates.disabled = false;
                applyVenueCalendarDates.focus();
            }
        });

        confirmVenueCalendarDates?.addEventListener('click', () => {
            if (!pendingCalendarRange || !pendingCalendarVenue) return;
            const rangeToApply = pendingCalendarRange;
            const venueSchedule = [...form.querySelectorAll('[data-venue-schedule]')]
                .find((group) => group.dataset.venueName === pendingCalendarVenue);
            if (!venueSchedule) {
                setCalendarConfirmationVisible(false);
                pendingCalendarRange = null;
                pendingCalendarVenue = '';
                if (applyVenueCalendarDates) applyVenueCalendarDates.disabled = false;
                venueCalendarSelectionStatus.textContent = 'Could not find the schedule fields for this facility.';
                return;
            }

            [
                ['start_date', rangeToApply.startDate],
                ['end_date', rangeToApply.endDate],
            ].forEach(([fieldName, date]) => {
                const field = venueSchedule.querySelector(`[name$="[${fieldName}]"]`);
                if (!field) return;
                field.value = date;
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            });
            pendingCalendarRange = null;
            pendingCalendarVenue = '';
            closeVenueCalendarModal();
        });

        // Draft status and the leave-page warning are handled by resources/js/request_form.js (A.4).

        const microphoneSelectionIsInvalid = () => {
            const hasBothMicrophoneTypes = [...form.querySelectorAll('[data-venue-equipment-group]:not(.hidden)')].some((group) => (
                group.querySelector('.equipment-checkbox:checked[value="Wireless Microphones"]')
                && group.querySelector('.equipment-checkbox:checked[value="Non-Wireless Microphones"]')
            ));
            const microphoneError = document.getElementById('microphone-selection-error');
            if (hasBothMicrophoneTypes) {
                microphoneError?.classList.remove('hidden');
                microphoneError?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return hasBothMicrophoneTypes;
        };

        form.addEventListener('swal-before-confirm', (event) => {
            if (microphoneSelectionIsInvalid()) {
                event.preventDefault();
            }
        });

        form.addEventListener('submit', (event) => {
            if (microphoneSelectionIsInvalid()) {
                event.preventDefault();
            }
        });


        const venueScheduleGroups = form.querySelectorAll('[data-venue-schedule]');

        const summaryDetails = {
            activity: document.getElementById('summary-activity'),
            venue: document.getElementById('summary-venue'),
            date: document.getElementById('summary-date'),
            time: document.getElementById('summary-time'),
            equipment: document.getElementById('summary-equipment')
        };

        function formatDisplayDate(value) {
            if (!value) return 'Not selected';
            const date = new Date(`${value}T00:00:00`);
            if (Number.isNaN(date.getTime())) return value;
            return new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', year: 'numeric' }).format(date);
        }

        function formatDisplayTime(value) {
            if (!value) return 'Not selected';
            const [hours, minutes] = value.split(':').map(Number);
            const safeHours = Number.isFinite(hours) ? hours : 0;
            const safeMinutes = Number.isFinite(minutes) ? minutes : 0;
            const date = new Date();
            date.setHours(safeHours, safeMinutes, 0, 0);
            return new Intl.DateTimeFormat('en-US', { hour: 'numeric', minute: '2-digit' }).format(date);
        }

        function updateSummary() {
            const activityInput = form.querySelector('[name="name_of_activity"]');
            const selectedVenues = [...form.querySelectorAll('input[name="venue[]"]:checked')].map((input) => input.value);
            const venueText = selectedVenues.length ? selectedVenues.join(', ') : 'Not selected';
            const scheduleSummary = [...venueScheduleGroups]
                .filter((group) => group.closest('[data-venue-option]')?.querySelector('input[name="venue[]"]')?.checked)
                .map((group) => {
                    const fields = Object.fromEntries(['start_date', 'end_date', 'start_time', 'end_time']
                        .map((field) => [field, group.querySelector(`[name$="[${field}]"]`)?.value || '']));
                    const duration = group.querySelector('input[type="radio"]:checked')?.value;
                    const date = fields.start_date && fields.end_date
                        ? `${formatDisplayDate(fields.start_date)}${fields.start_date === fields.end_date ? '' : ` – ${formatDisplayDate(fields.end_date)}`}`
                        : 'Dates not selected';
                    const time = duration === 'whole_day'
                        ? 'Whole day (8:00 AM–5:00 PM)'
                        : fields.start_time && fields.end_time
                            ? `${formatDisplayTime(fields.start_time)} – ${formatDisplayTime(fields.end_time)}`
                            : 'Times not selected';
                    return `${group.dataset.venueName}: ${date}, ${time}`;
                });

            if (summaryDetails.activity) summaryDetails.activity.textContent = activityInput?.value.trim() || 'Not specified';
            if (summaryDetails.venue) summaryDetails.venue.textContent = venueText;
            if (summaryDetails.date) summaryDetails.date.textContent = scheduleSummary.length ? scheduleSummary.join(' | ') : 'Not selected';
            if (summaryDetails.time) summaryDetails.time.textContent = 'Schedules are specified separately for each selected facility.';

            const selectedEquipment = [...form.querySelectorAll('.equipment-row')].filter((row) => {
                const checkbox = row.querySelector('.equipment-checkbox');
                return checkbox && checkbox.checked;
            }).map((row) => {
                const name = row.dataset.name || 'Equipment';
                const venue = row.dataset.venue || 'Facility';
                const qtyInput = row.querySelector('input[type="number"]');
                const qty = qtyInput?.value || 'Enter quantity';
                return `${venue}: ${name} × ${qty}`;
            });

            // Follow-up fixes: equipment provided with each selected venue is listed too,
            // labelled, as its own line (a manual request for the same item stays separate).
            const selectedVenueNames = [...form.querySelectorAll('input[name="venue[]"]:checked')].map((input) => input.value);
            const providedLines = [];
            const seenProvided = new Set();
            form.querySelectorAll('[data-provided-venue]').forEach((row) => {
                const venue = row.dataset.providedVenue;
                const key = `${venue}|${row.dataset.includedEquipment}`;
                if (!selectedVenueNames.includes(venue) || seenProvided.has(key)) return;
                seenProvided.add(key);
                providedLines.push({ text: `${venue}: ${row.dataset.includedEquipment} × ${row.dataset.providedQuantity || 1}`, provided: true });
            });
            const summaryLines = selectedEquipment.map((text) => ({ text, provided: false })).concat(providedLines);

            if (summaryDetails.equipment) {
                if (summaryLines.length) {
                    // REQ-15: names are inserted as text, never as HTML.
                    summaryDetails.equipment.replaceChildren(...summaryLines.map((line) => {
                        const li = document.createElement('li');
                        li.className = 'text-sm text-slate-700';
                        li.textContent = line.text;
                        if (line.provided) {
                            const badge = document.createElement('span');
                            badge.className = 'ml-2 rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-[0.12em] text-emerald-700';
                            badge.textContent = 'Provided with facility';
                            li.appendChild(badge);
                        }
                        return li;
                    }));
                } else {
                    summaryDetails.equipment.innerHTML = '<li class="text-sm text-slate-500">No additional equipment selected</li>';
                }
            }

            // Update checklist state
            updateChecklistState();
        }

        // DEC15-003: request_form.js defers to this per-facility summary.
        form.pitfrUpdateSummary = updateSummary;

        const venueInputs = form.querySelectorAll('input[name="venue[]"]');
        const venueAvailabilityContainer = document.getElementById('venue-conflict-alert-wrap');
        let venueAvailabilityState = null;
        let venueAvailabilitySequence = 0;
        let venueAvailabilityTimer = null;
        // QA-5: one status per selected venue (Available, Pending schedule conflict or
        // Unavailable), shown the same way on the venue and in this summary.
        const venueStatusOf = (result) => result.status || (!result.available ? 'unavailable' : (result.pending_notice ? 'pending_conflict' : 'available'));
        const venueStatusLabels = { available: 'Available', pending_conflict: 'Pending schedule conflict', unavailable: 'Unavailable' };
        const describeSchedule = (schedule) => {
            if (!schedule || !schedule.startDate) return '';
            const date = (value) => {
                const [year, month, day] = String(value).split('-').map(Number);
                return new Date(year, month - 1, day).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
            };
            const time = (value) => {
                const [hours, minutes] = String(value).split(':').map(Number);
                const reference = new Date(2000, 0, 1, hours, minutes);
                return reference.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
            };
            const dates = schedule.endDate && schedule.endDate !== schedule.startDate ? `${date(schedule.startDate)} – ${date(schedule.endDate)}` : date(schedule.startDate);
            const times = schedule.duration === 'whole_day' ? 'whole day (8:00 AM – 5:00 PM)' : `${time(schedule.startTime)} – ${time(schedule.endTime)}`;
            return `${dates}, ${times}`;
        };
        const venueStatusDetail = (result) => {
            const status = venueStatusOf(result);
            if (status === 'unavailable') return `${result.message || 'It is not available for this schedule.'} Choose another date, time or facility.`;
            if (status === 'pending_conflict') return result.pending_notice || 'Another request for the same facility and time is waiting for review. You can still submit; the Supply Office will confirm only one of them.';
            return 'No other booking or pending request at this time. Waiting for Supply Office confirmation.';
        };

        const renderVenueAvailability = (state, message, results = [], tone = null) => {
            venueAvailabilityState = state;
            if (!venueAvailabilityContainer) return;
            venueAvailabilityContainer.replaceChildren();

            const noticeTone = tone || (state === true ? 'green' : (state === false ? 'amber' : 'slate'));
            const notice = document.createElement('div');
            notice.className = noticeTone === 'green'
                ? 'rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800'
                : noticeTone === 'red'
                    ? 'rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800'
                    : noticeTone === 'amber'
                        ? 'rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900'
                        : 'rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600';
            notice.setAttribute('role', 'status');
            notice.setAttribute('aria-live', 'polite');
            notice.textContent = message;
            venueAvailabilityContainer.appendChild(notice);

            if (results.length) {
                const list = document.createElement('ul');
                list.className = 'mt-2 space-y-1';
                results.forEach((result) => {
                    const item = document.createElement('li');
                    const schedule = describeSchedule(result.schedule);
                    item.textContent = `${result.venue}${schedule ? ` (${schedule})` : ''}: ${venueStatusLabels[venueStatusOf(result)]}`;
                    item.dataset.venueStatus = venueStatusOf(result);
                    list.appendChild(item);
                });
                notice.appendChild(list);
            }
        };

        // DEC15-003 §7: the edit form's conflict indicator follows the availability results only.
        const editConflictBanner = form.querySelector('[data-edit-conflict-banner]');
        const openVenueCalendarFor = (venueName) => {
            [...form.querySelectorAll('[data-open-venue-calendar]')]
                .find((button) => button.dataset.venueName === venueName)
                ?.click();
        };
        editConflictBanner?.addEventListener('click', (event) => {
            const button = event.target.closest('[data-edit-conflict-calendar]');
            if (button) openVenueCalendarFor(button.dataset.editConflictCalendar);
        });
        const updateEditConflictBanner = (results) => {
            if (!editConflictBanner) return;
            const conflicts = results.filter((result) => ['unavailable', 'pending_conflict'].includes(venueStatusOf(result)));
            const list = editConflictBanner.querySelector('[data-edit-conflict-list]');
            const actions = editConflictBanner.querySelector('[data-edit-conflict-actions]');
            list?.replaceChildren(...conflicts.map((result) => {
                const item = document.createElement('li');
                const schedule = describeSchedule(result.schedule);
                const detail = venueStatusOf(result) === 'unavailable'
                    ? (result.message || 'Already reserved for this time.')
                    : (result.pending_notice || 'Overlaps another request under review.');
                item.textContent = `${result.venue}${schedule ? ` (${schedule})` : ''}: ${detail}`;
                return item;
            }));
            actions?.replaceChildren(...conflicts.map((result) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.editConflictCalendar = result.venue;
                button.className = 'inline-flex items-center gap-1 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-semibold text-red-800 hover:bg-red-100';
                button.textContent = `Choose date on calendar — ${result.venue}`;
                return button;
            }));
            editConflictBanner.classList.toggle('hidden', conflicts.length === 0);
        };

        const checkVenueAvailability = () => {
            window.clearTimeout(venueAvailabilityTimer);
            const selectedGroups = [...venueScheduleGroups].filter((group) => {
                return group.closest('[data-venue-option]')?.querySelector('input[name="venue[]"]')?.checked;
            });
            const preparedSchedules = selectedGroups.map((group) => ({
                group,
                venue: group.dataset.venueName,
                startDate: group.querySelector('[name$="[start_date]"]')?.value,
                endDate: group.querySelector('[name$="[end_date]"]')?.value,
                startTime: group.querySelector('[name$="[start_time]"]')?.value,
                endTime: group.querySelector('[name$="[end_time]"]')?.value,
                duration: group.querySelector('input[type="radio"]:checked')?.value || 'specific_time',
            }));

            if (!preparedSchedules.length) {
                venueAvailabilitySequence += 1;
                venueAvailabilityState = null;
                renderVenueAvailability(null, 'Select a facility and enter its schedule to check availability.');
                updateChecklistState();
                return;
            }

            const sequence = ++venueAvailabilitySequence;
            const incompleteSchedules = preparedSchedules.filter((schedule) => {
                return !schedule.startDate || !schedule.endDate || !schedule.startTime || !schedule.endTime;
            });
            if (incompleteSchedules.length) {
                venueAvailabilityState = null;
                incompleteSchedules.forEach(({ group }) => {
                    const status = group.querySelector('.venue-availability');
                    if (status) {
                        status.textContent = 'Select dates and times to check availability.';
                        status.className = 'venue-availability mt-3 text-xs text-slate-500';
                    }
                });
                renderVenueAvailability(null, 'Enter dates and times for each selected facility.');
                updateChecklistState();
                return;
            }

            preparedSchedules.forEach(({ group }) => {
                const status = group.querySelector('.venue-availability');
                if (status) {
                    status.textContent = 'Checking availability…';
                    status.className = 'venue-availability mt-3 text-xs text-slate-500';
                }
            });
            renderVenueAvailability(null, 'Checking selected facility schedules…');
            updateChecklistState();
            venueAvailabilityTimer = window.setTimeout(async () => {
                try {
                    const results = await Promise.all(preparedSchedules.map(async (schedule) => {
                        const query = new URLSearchParams({
                            start_date: schedule.startDate,
                            end_date: schedule.endDate,
                            start_time: schedule.startTime,
                            end_time: schedule.endTime,
                            reservation_duration: schedule.duration,
                        });
                        query.append('venues[]', schedule.venue);
                        if (form.dataset.excludeRequestId) query.append('exclude_request_id', form.dataset.excludeRequestId);
                        const response = await fetch(`${form.dataset.venueAvailabilityUrl}?${query.toString()}`, {
                            headers: { Accept: 'application/json' },
                            credentials: 'same-origin',
                        });
                        if (!response.ok) throw new Error('Availability check failed.');
                        const payload = await response.json();
                        return { group: schedule.group, schedule, ...(payload.venues?.[0] || { venue: schedule.venue, available: false }) };
                    }));
                    if (sequence !== venueAvailabilitySequence) return;
                    results.forEach((result) => {
                        const status = result.group.querySelector('.venue-availability');
                        if (status) {
                            const venueStatus = venueStatusOf(result);
                            const schedule = describeSchedule(result.schedule);
                            status.textContent = `${venueStatusLabels[venueStatus]}: ${result.venue}${schedule ? `, ${schedule}` : ''}. ${venueStatusDetail(result)}`;
                            status.dataset.venueStatus = venueStatus;
                            status.className = `venue-availability mt-3 text-xs ${venueStatus === 'available' ? 'text-emerald-700' : (venueStatus === 'unavailable' ? 'text-red-700' : 'text-amber-800')}`;
                        }
                    });
                    const unavailableCount = results.filter((result) => venueStatusOf(result) === 'unavailable').length;
                    const pendingCount = results.filter((result) => venueStatusOf(result) === 'pending_conflict').length;
                    updateEditConflictBanner(results);
                    renderVenueAvailability(
                        unavailableCount === 0,
                        unavailableCount > 0
                            ? 'One or more selected facilities are unavailable for their schedule. Choose another date, time or facility before submitting.'
                            : (pendingCount > 0
                                ? `${pendingCount === 1 ? 'One selected facility has' : `${pendingCount} selected facilities have`} a pending schedule conflict. You can still submit; the Supply Office will confirm only one of the competing requests. All selected facilities are waiting for Supply Office confirmation.`
                                : 'All selected facilities are available for their schedules. They are waiting for Supply Office confirmation.'),
                        results,
                        unavailableCount > 0 ? 'red' : (pendingCount > 0 ? 'amber' : 'green'),
                    );
                } catch {
                    if (sequence !== venueAvailabilitySequence) return;
                    preparedSchedules.forEach(({ group }) => {
                        const status = group.querySelector('.venue-availability');
                        if (status) {
                            status.textContent = 'Availability could not be checked. Please try again.';
                            status.className = 'venue-availability mt-3 text-xs text-red-700';
                        }
                    });
                    renderVenueAvailability(null, 'Availability could not be checked. Please try again before submitting.');
                }
                updateChecklistState();
            }, 250);
        };

        const toggleScheduleFields = () => {
            venueScheduleGroups.forEach((group) => {
                const isSelected = group.closest('[data-venue-option]')?.querySelector('input[name="venue[]"]')?.checked === true;
                group.classList.toggle('hidden', !isSelected);
                group.style.display = isSelected ? 'block' : 'none';
                group.querySelectorAll('.venue-schedule-input').forEach((field) => {
                    field.required = isSelected;
                });
            });
        };

        const applyVenueDuration = (group) => {
            window.syncVenueScheduleDuration(group);
        };

        const updateVenueEquipmentDefaults = () => {
            const selectedVenues = [...venueInputs].filter((input) => input.checked).map((input) => input.value);
            form.querySelectorAll('[data-venue-equipment-group]').forEach((group) => {
                const venue = group.dataset.venueName || '';
                const venueIsSelected = selectedVenues.includes(venue);
                group.classList.toggle('hidden', !venueIsSelected);
                group.querySelectorAll('.equipment-row').forEach((row) => {
                    const checkbox = row.querySelector('.equipment-checkbox');
                    const quantityWrap = row.querySelector('.quantity-input-wrap');
                    const quantity = quantityWrap?.querySelector('input[type="number"]');
                    if (!checkbox) return;

                    if (!venueIsSelected) {
                        checkbox.checked = false;
                    }

                    const isSelected = venueIsSelected && checkbox.checked;
                    quantityWrap?.classList.toggle('hidden', !isSelected);
                    if (quantity) {
                        quantity.disabled = !isSelected;
                        quantity.required = isSelected;
                    }
                    row.classList.toggle('border-emerald-300', isSelected);
                    row.classList.toggle('bg-emerald-50/60', isSelected);
                });
            });
            updateSummary();
        };

        form.querySelectorAll('.equipment-checkbox').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                if (checkbox.checked && ['Wireless Microphones', 'Non-Wireless Microphones'].includes(checkbox.value)) {
                    const otherMicrophone = checkbox.value === 'Wireless Microphones' ? 'Non-Wireless Microphones' : 'Wireless Microphones';
                    const otherCheckbox = checkbox.closest('[data-venue-equipment-group]')?.querySelector(`.equipment-checkbox[value="${otherMicrophone}"]`);
                    if (otherCheckbox) otherCheckbox.checked = false;
                    document.getElementById('microphone-selection-error')?.classList.add('hidden');
                }
                updateVenueEquipmentDefaults();
            });
        });

        venueScheduleGroups.forEach((group) => {
            group.querySelectorAll('input[type="radio"][name$="[reservation_duration]"]').forEach((radio) => {
                radio.addEventListener('change', () => {
                    applyVenueDuration(group);
                    checkVenueAvailability();
                    updateSummary();
                });
            });
            group.querySelectorAll('.venue-schedule-input').forEach((field) => {
                field.addEventListener('input', () => {
                    if (field.name.endsWith('[start_date]')) {
                        const endDate = group.querySelector('[name$="[end_date]"]');
                        if (endDate) endDate.min = field.value || '{{ now()->toDateString() }}';
                        group.querySelectorAll('[data-calendar-url]').forEach((button) => {
                            const calendarUrl = new URL(button.dataset.calendarUrl, window.location.origin);
                            calendarUrl.searchParams.set('date', field.value || '{{ now()->toDateString() }}');
                            button.dataset.calendarUrl = calendarUrl.toString();
                        });
                    }
                    checkVenueAvailability();
                    updateSummary();
                });
                field.addEventListener('change', () => {
                    checkVenueAvailability();
                    updateSummary();
                });
            });
            applyVenueDuration(group);
        });

        venueInputs.forEach((input) => {
            input.addEventListener('mousedown', () => {
                input.dataset.wasChecked = input.checked ? 'true' : 'false';
            });
            input.addEventListener('click', (event) => {
                if (input.dataset.wasChecked === 'true' && input.checked) {
                    event.preventDefault();
                    input.checked = false;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
            input.addEventListener('change', function () {
                toggleScheduleFields();
                venueSelectionState();
                updateVenueEquipmentDefaults();
                venueScheduleGroups.forEach((group) => {
                    const isSelected = group.closest('[data-venue-option]')?.querySelector('input[name="venue[]"]')?.checked === true;
                    if (!isSelected) return;

                    group.querySelectorAll('.venue-schedule-input').forEach((field) => {
                        field.required = true;
                    });
                    applyVenueDuration(group);
                });
                checkVenueAvailability();
                updateSummary();
            });
        });

        form.querySelectorAll('input, textarea, select').forEach((field) => {
            field.addEventListener('input', updateSummary);
            field.addEventListener('change', updateSummary);
        });

        const checklistRequiredFields = document.getElementById('checklist-required-fields');
        const checklistVenueAvailability = document.getElementById('checklist-venue-availability');
        const checklistDocumentUpload = document.getElementById('checklist-document-upload');

        const isChecklistFieldComplete = (field) => {
            if (!field) return true;
            if (field.type === 'radio' || field.type === 'checkbox') return field.checked;
            if (field.type === 'file') return Boolean(field.files && field.files.length);
            return String(field.value || '').trim() !== '';
        };

        const getChecklistTarget = (checklistId) => {
            const requestorType = form.dataset.requestorType || '';
            const positionSelect = form.querySelector('[name="requested_by_position"]');
            const otherPositionInput = form.querySelector('[name="requested_by_position_other"]');

            if (checklistId === 'checklist-required-fields') {
                return window.pitfrRequiredFieldsState
                    ? window.pitfrRequiredFieldsState(form).missing
                    : form.querySelector('[name="name_of_activity"]');
            }

            if (checklistId === 'checklist-venue-availability') {
                const selectedVenues = [...form.querySelectorAll('[name="venue[]"]:checked')];
                if (!selectedVenues.length) return form.querySelector('[name="venue[]"]') || null;

                const hasEquipmentSelection = form.querySelectorAll('.equipment-row .equipment-checkbox:checked').length > 0;
                const hasAvailableEquipmentSelected = [...form.querySelectorAll('.equipment-row')].filter((row) => {
                    return row.querySelector('.equipment-checkbox')?.checked;
                }).every((row) => {
                    const checkbox = row.querySelector('.equipment-checkbox');
                    const quantity = row.querySelector('.quantity-input-wrap input[type="number"]');
                    const requested = Number(quantity?.value);
                    return checkbox?.checked && Number.isInteger(requested) && requested >= 1 && requested <= Number(row.dataset.available || 0);
                });

                if (hasEquipmentSelection && !hasAvailableEquipmentSelected) {
                    return form.querySelector('.equipment-row .equipment-checkbox, .equipment-row input[type="number"]') || selectedVenues[0];
                }

                return null;
            }

            if (checklistId === 'checklist-document-upload') {
                // DEC16-01: outsiders upload the Request Letter.
                const requestLetterInput = form.querySelector('[name="request_letter_file"]');
                if (requestLetterInput) {
                    return window.pitfrHasFile(requestLetterInput) ? null : requestLetterInput;
                }
                const requestContext = form.querySelector('[name="request_context"]')?.value;
                const isStudent = form.dataset.isStudent === '1';
                const supportInput = isStudent && requestContext === 'student_organization'
                    ? form.querySelector('[name="activity_proposal_file"], [name="proposal_file"]')
                    : form.querySelector('[name="igp_receipt_file"], [name="activity_proposal_file"], [name="proposal_file"]');

                if (supportInput && !supportInput.files?.length) {
                    return supportInput;
                }

                return null;
            }

            return null;
        };

        document.querySelectorAll('[data-checklist-target]').forEach((button) => {
            button.addEventListener('click', () => {
                const checklistId = button.dataset.checklistTarget;
                if (!checklistId || document.getElementById(checklistId)?.checked === true) {
                    return;
                }

                const target = getChecklistTarget(checklistId);
                if (!target) {
                    return;
                }

                target.scrollIntoView({ block: 'center', behavior: 'smooth' });
                target.focus({ preventScroll: true });
            });
        });

        const updateChecklistState = () => {
            const requestorType = form.dataset.requestorType;
            const positionSelect = form.querySelector('[name="requested_by_position"]');
            const otherPositionInput = form.querySelector('[name="requested_by_position_other"]');
            const requiredFields = [
                requestorType === 'outsider' ? form.querySelector('[name="organization_name"]') : form.querySelector('[name="college_id"]'),
                requestorType === 'outsider' ? null : form.querySelector('[name="department_id"]'),
                form.querySelector('[name="name_of_activity"]'),
                form.querySelector('[name="purpose"]'),
                form.querySelector('[name="expected_participants"]'),
                form.querySelector('[name="requested_by_position"]'),
                positionSelect?.value === 'Other' ? otherPositionInput : null,
            ];

            const selectedScheduleGroups = [...venueScheduleGroups].filter((group) => {
                return group.closest('[data-venue-option]')?.querySelector('input[name="venue[]"]')?.checked;
            });
            const schedulesComplete = selectedScheduleGroups.length > 0 && selectedScheduleGroups.every((group) => {
                return [...group.querySelectorAll('.venue-schedule-input')].every(isChecklistFieldComplete)
                    && Boolean(group.querySelector('input[type="radio"]:checked'));
            });
            // One rule with request_form.js (window.pitfrRequiredFieldsState).
            const allRequiredComplete = window.pitfrRequiredFieldsState
                ? window.pitfrRequiredFieldsState(form).complete
                : requiredFields.every(isChecklistFieldComplete) && schedulesComplete;
            const selectedVenue = form.querySelector('[name="venue[]"]:checked');
            const hasEquipmentSelection = form.querySelectorAll('.equipment-row .equipment-checkbox:checked').length > 0;
            const hasAvailableEquipmentSelected = [...form.querySelectorAll('.equipment-row')].filter((row) => {
                return row.querySelector('.equipment-checkbox')?.checked;
            }).every((row) => {
                const quantity = row.querySelector('.quantity-input-wrap input[type="number"]');
                const requested = Number(quantity?.value);
                return Number.isInteger(requested) && requested >= 1 && requested <= Number(row.dataset.available || 0);
            });
            const isStudent = form.dataset.isStudent === '1';
            const requestContext = form.querySelector('[name="request_context"]')?.value;
            const activityProposalFile = window.pitfrHasFile(form.querySelector('[name="activity_proposal_file"]'));
            const proposalFile = window.pitfrHasFile(form.querySelector('[name="proposal_file"]'));
            const igpReceiptFile = window.pitfrHasFile(form.querySelector('[name="igp_receipt_file"]'));
            const requestLetterInput = form.querySelector('[name="request_letter_file"]');
            const hasSupportingDocument = requestLetterInput
                ? window.pitfrHasFile(requestLetterInput)
                : isStudent && requestContext === 'student_organization'
                ? (activityProposalFile || proposalFile)
                : (isStudent || requestorType === 'faculty') && !requestContext
                    ? (activityProposalFile || proposalFile)
                    : requestorType === 'outsider'
                        ? (!form.querySelector('[name="is_emergency"]')?.checked || activityProposalFile || proposalFile)
                        : igpReceiptFile;

            if (checklistRequiredFields) {
                checklistRequiredFields.checked = allRequiredComplete;
            }

            if (checklistVenueAvailability) {
                checklistVenueAvailability.checked = Boolean(selectedVenue)
                    && schedulesComplete
                    && (!hasEquipmentSelection || hasAvailableEquipmentSelected);
            }

            if (checklistDocumentUpload) {
                checklistDocumentUpload.checked = hasSupportingDocument;
            }

        };

        const venueSelectionState = () => {
            venueInputs.forEach((input) => {
                const label = input.closest('.venue-option');
                if (!label) return;
                const isSelected = input.checked;
                label.classList.toggle('border-emerald-500', isSelected);
                label.classList.toggle('bg-emerald-50', isSelected);
                label.classList.toggle('shadow-sm', isSelected);
                const checkmark = label.querySelector('span:last-child');
                if (checkmark) {
                    checkmark.classList.toggle('hidden', !isSelected);
                    checkmark.classList.toggle('inline', isSelected);
                }
            });
        };

        form.querySelectorAll('input, textarea, select').forEach((field) => {
            field.addEventListener('input', () => {
                updateSummary();
                updateChecklistState();
            });
            field.addEventListener('change', () => {
                updateSummary();
                updateChecklistState();
            });
        });

        toggleScheduleFields();
        venueSelectionState();
        updateVenueEquipmentDefaults();
        updateSummary();
        updateChecklistState();
        checkVenueAvailability();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeRequestFormDraftUi, { once: true });
    } else {
        initializeRequestFormDraftUi();
    }
</script>

{{-- REQ-19: the activity type is required only while its venue is selected; "Other" asks for a description. --}}
<script>
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-venue-activity]').forEach(function (box) {
            var option = box.closest('[data-venue-option]');
            var checkbox = option ? option.querySelector('input[name="venue[]"]') : null;
            var select = box.querySelector('[data-venue-activity-type]');
            var detail = box.querySelector('[data-venue-activity-detail]');
            if (!select || !detail) return;
            var sync = function () {
                var selected = !!(checkbox && checkbox.checked);
                var other = select.value === 'other';
                select.required = selected;
                detail.classList.toggle('hidden', !other);
                detail.required = selected && other;
            };
            if (checkbox) checkbox.addEventListener('change', sync);
            select.addEventListener('change', sync);
            sync();
        });
    });
</script>

{{-- QA-1: a form restored by Back/Forward from the browser cache is reloaded, so the server can show the request that was already submitted. --}}
<script>
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.location.reload();
        }
    });
</script>
