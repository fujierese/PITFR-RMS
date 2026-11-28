{{--
    FIX-07: category-specific details, the same fields as Edit User Account.
    Student: Student ID, Position or Title, Student Organization (+ officer proof when a
    position is claimed). Faculty: Faculty ID, Position or Title, Advises a Student
    Organization? Staff: Employee ID, Position or Title. Outsiders see none of these.
--}}
@php
    $organizations = $studentOrganizations ?? collect();
@endphp
<div id="member_details_section" class="reg-section space-y-4" data-member-details>
    <p class="reg-section-title">PIT details</p>
    <div class="grid gap-4 sm:grid-cols-2">
        <div data-for-category="student">
            <label for="school_id_number" class="reg-label">Student ID <span class="reg-required" aria-hidden="true">*</span></label>
            <input id="school_id_number" type="text" name="school_id_number" value="{{ old('school_id_number') }}" maxlength="50" placeholder="23-0098-635" class="reg-input">
        </div>
        <div data-for-category="faculty">
            <label for="faculty_id" class="reg-label">Faculty ID <span class="reg-required" aria-hidden="true">*</span></label>
            <input id="faculty_id" type="text" name="faculty_id" value="{{ old('faculty_id') }}" maxlength="50" class="reg-input">
        </div>
        <div data-for-category="staff">
            <label for="staff_id" class="reg-label">Employee ID <span class="font-normal text-slate-400">(if applicable)</span></label>
            <input id="staff_id" type="text" name="staff_id" value="{{ old('staff_id') }}" maxlength="50" class="reg-input">
        </div>
        <div data-for-category="student faculty staff">
            <label for="position" class="reg-label">Position or Title</label>
            <input id="position" type="text" name="position" value="{{ old('position') }}" maxlength="100" placeholder="e.g. President, Instructor I, Administrative Aide" class="reg-input" data-member-position>
        </div>
        <div data-for-category="student">
            <label for="student_organization_id" class="reg-label">Student Organization <span class="font-normal text-slate-400">(optional)</span></label>
            <select id="student_organization_id" name="student_organization_id" class="reg-input" data-member-organization>
                <option value="">None</option>
                @foreach($organizations as $organization)
                    <option value="{{ $organization->id }}" @selected((string) old('student_organization_id') === (string) $organization->id)>{{ $organization->name }}</option>
                @endforeach
            </select>
        </div>
        <div data-for-category="faculty">
            <label for="faculty_adviser" class="reg-label">Advises a Student Organization?</label>
            <select id="faculty_adviser" name="faculty_adviser" class="reg-input" data-faculty-adviser>
                <option value="no" @selected(old('faculty_adviser', 'no') === 'no')>No</option>
                <option value="yes" @selected(old('faculty_adviser') === 'yes')>Yes</option>
            </select>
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

    {{-- Officer / representative proof (separate from identity and enrolment). --}}
    <div class="hidden space-y-3 rounded-xl border border-sky-200 bg-sky-50/60 p-4" data-org-proof>
        <p class="text-sm text-slate-700"><strong>Proof of your organization position.</strong> Your PIT ID and COR prove who you are and that you are enrolled, not your position. Upload a document that shows your full name, the organization, your position and the academic year. The Supply Office reviews it separately.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="org_affiliation_document_type" class="reg-label">Document <span class="reg-required" aria-hidden="true">*</span></label>
                <select id="org_affiliation_document_type" name="org_affiliation_document_type" class="reg-input">
                    <option value="">Choose a document</option>
                    @foreach(\App\Support\OrganizationAffiliation::DOCUMENT_TYPES as $value => $label)
                        <option value="{{ $value }}" @selected(old('org_affiliation_document_type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="org_affiliation_academic_year" class="reg-label">Academic year on the document <span class="reg-required" aria-hidden="true">*</span></label>
                <select id="org_affiliation_academic_year" name="org_affiliation_academic_year" class="reg-input">
                    <option value="">Choose the academic year</option>
                    @foreach(\App\Support\AccountVerificationDocuments::academicYears() as $year)
                        <option value="{{ $year }}" @selected(old('org_affiliation_academic_year') === $year)>{{ $year }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2">
                <label for="org_affiliation_document" class="reg-label">Document photo or scan <span class="reg-required" aria-hidden="true">*</span></label>
                <input id="org_affiliation_document" type="file" name="org_affiliation_document" accept=".jpg,.jpeg,.png,.pdf" class="reg-input py-2">
                <p class="reg-hint">JPG, PNG or PDF, up to 5 MB. Deleted after the review.</p>
            </div>
        </div>
    </div>
</div>
<script>
    (function () {
        var root = document.querySelector('[data-member-details]');
        if (!root) return;
        function type() {
            var checked = document.querySelector('[data-requestor-type]:checked');
            return checked ? checked.value : 'outsider';
        }
        function setVisible(el, show) {
            el.classList.toggle('hidden', !show);
            el.querySelectorAll('input, select').forEach(function (i) { i.disabled = !show; });
        }
        function update() {
            var current = type();
            var member = ['student', 'faculty', 'staff'].indexOf(current) !== -1;
            root.classList.toggle('hidden', !member);
            root.querySelectorAll('[data-for-category]').forEach(function (el) {
                setVisible(el, el.dataset.forCategory.split(' ').indexOf(current) !== -1);
            });
            var adviser = root.querySelector('[data-faculty-adviser]');
            var adviserOrg = root.querySelector('[data-adviser-organization]');
            setVisible(adviserOrg, current === 'faculty' && adviser && adviser.value === 'yes');
            var org = root.querySelector('[data-member-organization]');
            var position = (root.querySelector('[data-member-position]').value || '').trim().toLowerCase();
            var claims = current === 'student' && org && org.value && position && ['member', 'student', 'none', 'n/a'].indexOf(position) === -1;
            var proof = root.querySelector('[data-org-proof]');
            setVisible(proof, !!claims);
            proof.querySelectorAll('input, select').forEach(function (i) { i.required = !!claims; });
        }
        document.querySelectorAll('[data-requestor-type]').forEach(function (r) { r.addEventListener('change', update); });
        root.addEventListener('change', update);
        root.addEventListener('input', update);
        update();
    })();
</script>
