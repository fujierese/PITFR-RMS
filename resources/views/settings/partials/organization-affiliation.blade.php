{{--
    FIX-02-DEC: Organization Affiliation in the student's profile. Shows the Organization
    Authorization status (separate from Account Verification), the current authorizations,
    a pending request, and lets a student request an affiliation later without a new account.
--}}
@php
    use App\Support\OrganizationAffiliation as Org;
    $orgStatus = Org::status($user);
    $orgMemberships = $user->organizationMemberships()->with('organization:id,name')->get()
        ->filter(fn ($m) => $m->membership_role !== 'Adviser');
    $orgOptions = \App\Models\StudentOrganization::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    $orgField = 'w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm';
@endphp
<section id="organization-affiliation" class="scroll-mt-24 rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7" data-organization-affiliation>
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 pb-4">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.2em] text-emerald-700">Student organization</p>
            <h2 class="mt-1 text-xl font-bold text-slate-950">Organization Affiliation</h2>
            <p class="mt-1 text-sm text-slate-600">Reservations on behalf of a student organization need a verified account and a current organization authorization.</p>
        </div>
        <div class="flex flex-wrap gap-2 text-xs font-semibold">
            <span class="inline-flex items-center rounded-full bg-slate-100 px-3 py-1 text-slate-700 ring-1 ring-slate-200">Account Verification: {{ $user->verificationStatusLabel() }}</span>
            <span class="inline-flex items-center rounded-full px-3 py-1 ring-1 {{ Org::STATUS_TONES[$orgStatus] }}" data-org-status="{{ $orgStatus }}">Organization Authorization: {{ Org::statusLabel($orgStatus) }}</span>
        </div>
    </div>

    @if($orgMemberships->isNotEmpty())
        <ul class="mt-4 space-y-2 text-sm">
            @foreach($orgMemberships as $membership)
                @php $mStatus = Org::membershipStatus($membership); @endphp
                <li class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-slate-200 px-4 py-3">
                    <span><span class="font-semibold text-slate-900">{{ $membership->organization?->name }}</span> · {{ $membership->membership_role }}
                        @if($mStatus === 'authorized' && $membership->authorized_until)<span class="text-slate-500"> · valid until {{ $membership->authorized_until->format('M j, Y') }}</span>@endif
                        @if($mStatus === 'not_authorized' && $membership->revocation_reason)<span class="text-rose-700"> · Revoked: {{ $membership->revocation_reason }}</span>@endif
                    </span>
                    <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ Org::STATUS_TONES[$mStatus] }}">{{ $mStatus === 'not_applicable' ? 'Member (no reservation privileges)' : Org::statusLabel($mStatus) }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    @if($user->org_affiliation_status === 'pending')
        <div class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-org-pending-request>
            <p><strong>Waiting for the organization authority:</strong> {{ $user->org_affiliation_position ?? $user->position }} of {{ Org::organizationName($user) ?? 'the organization' }}.</p>
            <p class="mt-1">You cannot submit reservations for this organization until it is authorized.</p>
            <form method="POST" action="{{ route('requestor.settings.organization-affiliation.withdraw') }}" class="mt-3">
                @csrf
                <button type="submit" class="rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900 hover:bg-amber-100">Withdraw request</button>
            </form>
        </div>
    @else
        @if($user->org_affiliation_status === 'not_authorized' && $user->org_affiliation_note)
            <p class="mt-4 rounded-2xl bg-rose-50 p-3 text-sm text-rose-800">Last decision: {{ $user->org_affiliation_note }}</p>
        @endif
        <form method="POST" action="{{ route('requestor.settings.organization-affiliation') }}" enctype="multipart/form-data" class="mt-5 grid max-w-3xl gap-4 sm:grid-cols-2" data-org-request-form>
            @csrf
            <p class="text-sm font-semibold text-slate-800 sm:col-span-2">Request organization authorization</p>
            <div>
                <label for="profile_org_search" class="mb-1 block text-sm font-semibold text-slate-700">Student Organization <span class="text-red-600">*</span></label>
                <input id="profile_org_search" type="search" placeholder="Search organizations" class="{{ $orgField }} mb-2" data-org-search="profile_student_organization_id" autocomplete="off">
                <select id="profile_student_organization_id" name="student_organization_id" required class="{{ $orgField }}">
                    <option value="">Choose the organization</option>
                    @foreach($orgOptions as $organization)
                        <option value="{{ $organization->id }}" @selected((string) old('student_organization_id') === (string) $organization->id)>{{ $organization->name }}</option>
                    @endforeach
                </select>
                @error('student_organization_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="profile_org_position" class="mb-1 block text-sm font-semibold text-slate-700">Position in Organization <span class="text-red-600">*</span></label>
                <select id="profile_org_position" name="org_position" required class="{{ $orgField }}">
                    <option value="">Choose your position</option>
                    @foreach(Org::POSITIONS as $position)
                        <option value="{{ $position }}" @selected(old('org_position') === $position)>{{ $position }}</option>
                    @endforeach
                </select>
                @error('org_position')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="profile_org_doc_type" class="mb-1 block text-sm font-semibold text-slate-700">Supporting evidence @if(Org::evidenceRequired())<span class="text-red-600">*</span>@else<span class="font-normal text-slate-400">(optional)</span>@endif</label>
                <select id="profile_org_doc_type" name="org_affiliation_document_type" @required(Org::evidenceRequired()) class="{{ $orgField }}">
                    <option value="">Choose a document</option>
                    @foreach(Org::DOCUMENT_TYPES as $value => $label)
                        <option value="{{ $value }}" @selected(old('org_affiliation_document_type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="profile_org_year" class="mb-1 block text-sm font-semibold text-slate-700">Academic year on the document</label>
                <select id="profile_org_year" name="org_affiliation_academic_year" @required(Org::evidenceRequired()) class="{{ $orgField }}">
                    <option value="">Choose the academic year</option>
                    @foreach(\App\Support\AccountVerificationDocuments::academicYears() as $year)
                        <option value="{{ $year }}" @selected(old('org_affiliation_academic_year') === $year)>{{ $year }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2">
                <label for="profile_org_document" class="mb-1 block text-sm font-semibold text-slate-700">Document photo or scan</label>
                <input id="profile_org_document" type="file" name="org_affiliation_document" accept=".jpg,.jpeg,.png,.pdf" @required(Org::evidenceRequired()) class="{{ $orgField }}">
                <p class="mt-1 text-xs text-slate-500">JPG, PNG or PDF, up to 5 MB. Deleted after the review. {{ Org::YES_AFFILIATION_MESSAGE }}</p>
                @error('org_affiliation_document')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="sm:col-span-2">
                <button type="submit" class="w-full rounded-xl bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 sm:w-auto">Request Authorization</button>
            </div>
        </form>
    @endif
</section>
@once
    <script>
        // Searchable organization dropdowns: filter the options of the linked select.
        document.querySelectorAll('[data-org-search]').forEach(function (search) {
            var select = document.getElementById(search.dataset.orgSearch);
            if (!select) return;
            search.addEventListener('input', function () {
                var term = search.value.trim().toLowerCase();
                Array.prototype.forEach.call(select.options, function (option) {
                    option.hidden = option.value !== '' && term !== '' && option.textContent.toLowerCase().indexOf(term) === -1;
                });
            });
        });
    </script>
@endonce
