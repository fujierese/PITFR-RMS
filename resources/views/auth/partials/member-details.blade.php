{{--
    Category-specific PIT details (FIX-07) and, for students, Organization Affiliation
    (FIX-02-DEC): "Are you registering as a representative of a student organization?"
    YES shows Student Organization, Position in Organization and the evidence; NO hides and
    clears them. The server applies the same rules whatever the form shows.
--}}
@php
    use App\Support\OrganizationAffiliation as Org;
    $organizations = $studentOrganizations ?? collect();
    $orgOn = Org::enabled();
    $representative = old('org_representative');
@endphp
<div id="member_details_section" class="space-y-4" data-member-details>
    <div class="grid gap-4 sm:grid-cols-2">
        <div data-for-category="student">
            <label for="school_id_number" class="reg-label">Student ID <span class="reg-required" aria-hidden="true">*</span></label>
            <input id="school_id_number" type="text" name="school_id_number" value="{{ old('school_id_number') }}" maxlength="50" placeholder="23-0098-635" pattern="\d{2}-\d{4}-\d{3}" title="Format: 23-0098-635" class="reg-input">
        </div>
        <div data-for-category="faculty">
            <label for="faculty_id" class="reg-label">Faculty ID <span class="reg-required" aria-hidden="true">*</span></label>
            <input id="faculty_id" type="text" name="faculty_id" value="{{ old('faculty_id') }}" maxlength="50" class="reg-input">
        </div>
        <div data-for-category="staff">
            <label for="staff_id" class="reg-label">Employee ID <span class="reg-optional">(if applicable)</span></label>
            <input id="staff_id" type="text" name="staff_id" value="{{ old('staff_id') }}" maxlength="50" class="reg-input">
        </div>
        <div data-for-category="faculty staff">
            <label for="position" class="reg-label">Position or Title <span class="reg-optional">(optional)</span></label>
            <input id="position" type="text" name="position" value="{{ old('position') }}" maxlength="100" placeholder="e.g. Instructor I, Administrative Aide" class="reg-input">
        </div>
        <div data-for-category="faculty">
            <label for="faculty_adviser" class="reg-label">Advises a Student Organization?</label>
            <select id="faculty_adviser" name="faculty_adviser" class="reg-input" data-faculty-adviser>
                <option value="no" @selected(old('faculty_adviser', 'no') === 'no')>No</option>
                <option value="yes" @selected(old('faculty_adviser') === 'yes')>Yes</option>
            </select>
            <p class="reg-hint">Advisers do not receive organization representative privileges.</p>
        </div>
        <div data-for-category="faculty" data-adviser-organization>
            <label for="adviser_organization_id" class="reg-label">Student Organization advised <span class="reg-required" aria-hidden="true">*</span></label>
            <select id="adviser_organization_id" name="adviser_organization_id" class="reg-input">
                <option value="">Choose the organization</option>
                @foreach($organizations as $organization)
                    <option value="{{ $organization->id }}" @selected((string) old('adviser_organization_id') === (string) $organization->id)>{{ $organization->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
</div>

@if($orgOn)
    {{-- Organization Affiliation (students only). --}}
    <fieldset id="organization_affiliation_section" class="reg-section space-y-4" data-org-affiliation>
        <legend class="reg-section-title">Organization Affiliation</legend>
        <div>
            <p class="reg-label" id="org_representative_label">Are you registering as a representative of a student organization? <span class="reg-required" aria-hidden="true">*</span></p>
            <div class="grid grid-cols-2 gap-2 sm:max-w-sm" role="radiogroup" aria-labelledby="org_representative_label">
                @foreach(['yes' => 'Yes', 'no' => 'No'] as $value => $label)
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-300 px-3 py-2.5 text-sm font-semibold text-slate-800 transition hover:border-emerald-400 has-[:checked]:border-emerald-600 has-[:checked]:bg-emerald-50 has-[:checked]:ring-2 has-[:checked]:ring-emerald-100">
                        <input type="radio" name="org_representative" value="{{ $value }}" @checked($representative === $value) class="accent-emerald-600" data-org-representative>
                        {{ $label }}
                    </label>
                @endforeach
            </div>
            @error('org_representative')<p class="mt-1 text-xs font-medium text-red-600" data-server-error>{{ $message }}</p>@enderror
        </div>

        <p class="hidden rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700" data-org-no-message role="status">{{ Org::NO_AFFILIATION_MESSAGE }}</p>

        <div class="hidden space-y-4" data-org-yes-fields>
            <p class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900" role="status">{{ Org::YES_AFFILIATION_MESSAGE }}</p>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="student_organization_id" class="reg-label">Student Organization <span class="reg-required" aria-hidden="true">*</span></label>
                    <input type="search" placeholder="Search organizations" class="reg-input mb-2" data-org-search="student_organization_id" aria-label="Search student organizations" autocomplete="off">
                    <select id="student_organization_id" name="student_organization_id" class="reg-input" data-org-field>
                        <option value="">Choose your organization</option>
                        @foreach($organizations as $organization)
                            <option value="{{ $organization->id }}" @selected((string) old('student_organization_id') === (string) $organization->id)>{{ $organization->name }}</option>
                        @endforeach
                    </select>
                    @error('student_organization_id')<p class="mt-1 text-xs font-medium text-red-600" data-server-error>{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="org_position" class="reg-label">Position in Organization <span class="reg-required" aria-hidden="true">*</span></label>
                    <select id="org_position" name="org_position" class="reg-input" data-org-field>
                        <option value="">Choose your position</option>
                        @foreach(Org::POSITIONS as $position)
                            <option value="{{ $position }}" @selected(old('org_position') === $position)>{{ $position }}</option>
                        @endforeach
                    </select>
                    @error('org_position')<p class="mt-1 text-xs font-medium text-red-600" data-server-error>{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="space-y-3 rounded-xl border border-slate-200 p-4">
                <p class="text-sm text-slate-700"><strong>Authorization evidence</strong> @if(Org::evidenceRequired())<span class="reg-required" aria-hidden="true">*</span>@else<span class="reg-optional">(optional)</span>@endif — a document that shows your full name, the organization, your position and the academic year. Your PIT ID and COR prove who you are, not your position.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="org_affiliation_document_type" class="reg-label">Document</label>
                        <select id="org_affiliation_document_type" name="org_affiliation_document_type" class="reg-input" data-org-field data-org-evidence>
                            <option value="">Choose a document</option>
                            @foreach(Org::DOCUMENT_TYPES as $value => $label)
                                <option value="{{ $value }}" @selected(old('org_affiliation_document_type') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="org_affiliation_academic_year" class="reg-label">Academic year on the document</label>
                        <select id="org_affiliation_academic_year" name="org_affiliation_academic_year" class="reg-input" data-org-field data-org-evidence>
                            <option value="">Choose the academic year</option>
                            @foreach(\App\Support\AccountVerificationDocuments::academicYears() as $year)
                                <option value="{{ $year }}" @selected(old('org_affiliation_academic_year') === $year)>{{ $year }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="org_affiliation_document" class="reg-label">Document photo or scan</label>
                        <input id="org_affiliation_document" type="file" name="org_affiliation_document" accept=".jpg,.jpeg,.png,.pdf" class="reg-input py-2" data-org-field data-org-evidence>
                        <p class="reg-hint">JPG, PNG or PDF, up to 5 MB. Deleted after the review.</p>
                        @error('org_affiliation_document')<p class="mt-1 text-xs font-medium text-red-600" data-server-error>{{ $message }}</p>@enderror
                    </div>
                </div>
            </div>
        </div>
    </fieldset>
@endif
<script>
    (function () {
        var root = document.querySelector('[data-member-details]');
        if (!root) return;
        var orgSection = document.querySelector('[data-org-affiliation]');
        var evidenceRequired = @json(\App\Support\OrganizationAffiliation::evidenceRequired());
        function type() {
            var checked = document.querySelector('[data-requestor-type]:checked');
            return checked ? checked.value : 'outsider';
        }
        function setVisible(el, show) {
            el.classList.toggle('hidden', !show);
            el.querySelectorAll('input, select').forEach(function (i) { i.disabled = !show; });
        }
        function clearFields(container) {
            container.querySelectorAll('[data-org-field]').forEach(function (i) { i.value = ''; });
        }
        function update() {
            var current = type();
            var member = ['student', 'faculty', 'staff'].indexOf(current) !== -1;
            root.classList.toggle('hidden', !member);
            root.querySelectorAll('[data-for-category]').forEach(function (el) {
                setVisible(el, el.dataset.forCategory.split(' ').indexOf(current) !== -1);
            });
            var adviser = root.querySelector('[data-faculty-adviser]');
            setVisible(root.querySelector('[data-adviser-organization]'), current === 'faculty' && adviser && adviser.value === 'yes');

            if (!orgSection) return;
            var student = current === 'student';
            orgSection.classList.toggle('hidden', !student);
            orgSection.querySelectorAll('[data-org-representative]').forEach(function (r) { r.disabled = !student; r.required = student; });
            var answer = document.querySelector('[data-org-representative]:checked');
            var yes = student && !!answer && answer.value === 'yes';
            var yesFields = orgSection.querySelector('[data-org-yes-fields]');
            if (!yes) clearFields(yesFields);
            setVisible(yesFields, yes);
            yesFields.querySelectorAll('[data-org-field]').forEach(function (i) {
                i.required = yes && (!i.hasAttribute('data-org-evidence') || evidenceRequired);
            });
            orgSection.querySelector('[data-org-no-message]').classList.toggle('hidden', !(student && answer && answer.value === 'no'));
        }
        document.querySelectorAll('[data-requestor-type]').forEach(function (r) {
            r.addEventListener('change', function () {
                // Changing the category clears the answer and any organization details.
                document.querySelectorAll('[data-org-representative]').forEach(function (o) { o.checked = false; });
                update();
            });
        });
        root.addEventListener('change', update);
        if (orgSection) orgSection.addEventListener('change', function (e) { if (e.target.matches('[data-org-representative]')) update(); });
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
        update();
    })();
</script>
