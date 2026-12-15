<?php
namespace App\Http\Controllers;

use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Models\AuditLog;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\College;
use App\Models\Department;
use App\Models\AcademicProgram;
use Illuminate\Pagination\LengthAwarePaginator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Http\Controllers\Concerns\ManagesAccountSettings;

class AdminController extends Controller
{
    use ManagesAccountSettings;

    public const STAFF_DEPARTMENTS = [
        'Office of the President',
        'Office of the Vice President for Academic Affairs',
        'Office of the Vice President for Research, Innovation, and Extension Services',
        'Human Resource Office (HR)',
        'Accounting Office',
        'Office of Student Development and Services',
        'High School Office',
        'Supply Office',
        'Clinic',
        'Auxiliary and General Services (AGS)',
        'IGP Office',
    ];

    public function index(Request $request)
    {
        return app(SupplyOfficeController::class)->index($request);
    }

    public function update(Request $request)
    {
        return app(SupplyOfficeController::class)->update($request);
    }

    public function destroy(Request $request)
    {
        return redirect()->route('supply-office.index')
            ->withErrors(['id' => 'Requests cannot be permanently deleted. Use Cancel Request where applicable.']);
    }

    public function finalApproval(Request $request)
    {
        return app(SupplyOfficeController::class)->finalApprovalRequests($request);
    }

    public function users(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $accountType = (string) $request->query('account_type', '');
        $accountTypes = ['student', 'faculty', 'staff', 'outsider', 'igp', 'custodian_venue', 'custodian_equipment'];
        if (!in_array($accountType, $accountTypes, true)) {
            $accountType = '';
        }

        // DEC15-001: accounts still awaiting email verification are not listed.
        $query = User::query()
            ->emailConfirmed()
            ->with('academicProgram')
            ->orderBy('surname')
            ->orderBy('first_name')
            ->orderBy('middle_name');
        if ($request->routeIs('admin.users')) {
            $query->whereNotIn('role', ['admin', 'supply_office']);
        }
        if ($search !== '') {
            $term = '%' . mb_strtolower($search) . '%';
            $query->where(function ($innerQuery) use ($term) {
                $innerQuery->whereRaw('LOWER(COALESCE(name, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(surname, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(first_name, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(middle_name, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(suffix, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(username, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(role, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(requestor_type, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(department, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(office_or_organization, "")) LIKE ?', [$term])
                    ->orWhereHas('college', fn ($collegeQuery) => $collegeQuery->whereRaw('LOWER(name) LIKE ?', [$term]))
                    ->orWhereHas('departmentRecord', fn ($departmentQuery) => $departmentQuery->whereRaw('LOWER(name) LIKE ?', [$term]))
                    ->orWhereHas('academicProgram', fn ($programQuery) => $programQuery->whereRaw('LOWER(name) LIKE ?', [$term]))
                    ->orWhereRaw('LOWER(COALESCE(major, "")) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(grade_level, "")) LIKE ?', [$term]);
            });
        }
        if (str_starts_with($accountType, 'custodian_')) {
            $query->withAnyRole([$accountType === 'custodian_venue' ? 'custodian-venue' : 'custodian-equipment']);
        } elseif ($accountType === 'igp') {
            $query->withAnyRole(['igp']);
        } elseif ($accountType !== '') {
            $query->where('requestor_type', $accountType);
        }

        $users = $query->get();
        $editUserId = (int) $request->get('edit_user', 0);

        return view('supply-office.users', [
            'users' => $users,
            'editUserId' => $editUserId,
            'showAddUser' => $request->boolean('add_user'),
            'colleges' => College::with('departments')->orderBy('name')->get(),
            'academicPrograms' => AcademicProgram::query()->orderBy('name')->get(),
            'studentOrganizations' => StudentOrganization::query()->where('is_active', true)->orderBy('name')->get(),
            'staffDepartments' => self::STAFF_DEPARTMENTS,
            'searchQuery' => $search,
            'accountTypeFilter' => $accountType,
        ]);
    }

    public function organizations()
    {
        return view('supply-office.organizations', [
            'organizations' => StudentOrganization::with('memberships.user')->orderBy('name')->get(),
            'students' => User::where('requestor_type', 'student')->orderBy('name')->get(),
        ]);
    }

    public function storeOrganization(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191', 'unique:student_organizations,name'],
            'acronym' => ['nullable', 'string', 'max:50'],
            'college_id' => ['nullable', 'exists:colleges,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'organization_type' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'adviser' => ['nullable', 'string', 'max:191'],
        ]);

        StudentOrganization::create($validated + ['is_active' => true]);

        return back()->with('success', 'Student organization created.');
    }

    public function updateOrganization(Request $request, StudentOrganization $organization)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191', 'unique:student_organizations,name,' . $organization->id],
            'acronym' => ['nullable', 'string', 'max:50'],
            'college_id' => ['nullable', 'exists:colleges,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'organization_type' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'adviser' => ['nullable', 'string', 'max:191'],
            'is_active' => ['required', 'boolean'],
        ]);

        $organization->update($validated);

        return back()->with('success', 'Student organization updated.');
    }

    public function storeOrganizationMembership(Request $request, StudentOrganization $organization)
    {
        $validated = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'membership_role' => ['required', 'string', 'max:100'],
            'can_submit_requests' => ['sometimes', 'boolean'],
        ]);
        $student = User::findOrFail($validated['user_id']);
        abort_unless($student->isStudent(), 422, 'Only Student accounts may be organization members.');

        // FIX-02-DEC: reservation rights come only from the designated organization authority.
        $membership = StudentOrganizationMember::firstOrNew(['user_id' => $student->id, 'student_organization_id' => $organization->id]);
        $membership->fill(['membership_role' => $validated['membership_role'], 'is_active' => true]);
        if (\App\Support\OrganizationAffiliation::canAuthorize(Auth::user())) {
            $membership->can_submit_requests = $request->boolean('can_submit_requests');
        } elseif (! $membership->exists) {
            $membership->can_submit_requests = false;
        }
        $membership->save();

        return back()->with('success', 'Organization membership saved.');
    }

    public function updateOrganizationMembership(Request $request, StudentOrganizationMember $membership)
    {
        $validated = $request->validate([
            'membership_role' => ['required', 'string', 'max:100'],
            'can_submit_requests' => ['sometimes', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);
        $membership->update([
            'membership_role' => $validated['membership_role'],
            // FIX-02-DEC: only the designated organization authority changes reservation rights.
            'can_submit_requests' => \App\Support\OrganizationAffiliation::canAuthorize(Auth::user())
                ? $request->boolean('can_submit_requests')
                : $membership->can_submit_requests,
            'is_active' => $validated['is_active'],
        ]);

        return back()->with('success', 'Organization membership updated.');
    }

    private function resolvePreferredStudentOrganizationId(?int $collegeId, ?int $departmentId, ?int $selectedId = null): ?int
    {
        if ($selectedId) {
            return $selectedId;
        }

        $query = StudentOrganization::query()->where('is_active', true);

        if ($departmentId) {
            $query->where('department_id', $departmentId);
        } elseif ($collegeId) {
            $query->where('college_id', $collegeId);
        }

        return $query->orderBy('name')->value('id');
    }

    private function resolveAdminCreatedAccountMap(string $accountType): array
    {
        return match ($accountType) {
            'student' => ['role' => 'requestor', 'requestor_type' => 'student'],
            'faculty' => ['role' => 'requestor', 'requestor_type' => 'faculty'],
            'staff' => ['role' => 'requestor', 'requestor_type' => 'staff'],
            'supply_office' => ['role' => 'supply_office', 'requestor_type' => null],
            'custodian_venue' => ['role' => 'custodian-venue', 'requestor_type' => null],
            'custodian_equipment' => ['role' => 'custodian-equipment', 'requestor_type' => null],
            'igp' => ['role' => 'igp', 'requestor_type' => null],
            default => throw new \InvalidArgumentException('Unsupported admin-created account type.'),
        };
    }

    public function storeUser(Request $request)
    {
        $isStudentSubmission = $request->input('account_type') === 'student';
        $isStaffSubmission = $request->input('account_type') === 'staff';
        $isSupplyOfficeSubmission = $request->input('account_type') === 'supply_office';
        $isVenueCustodianSubmission = $request->input('account_type') === 'custodian_venue';
        $isEquipmentCustodianSubmission = $request->input('account_type') === 'custodian_equipment';
        $isIgpSubmission = $request->input('account_type') === 'igp';
        $requiresPersonName = $isStudentSubmission
            || $isStaffSubmission
            || $isSupplyOfficeSubmission
            || $isVenueCustodianSubmission
            || $isEquipmentCustodianSubmission
            || $isIgpSubmission;
        $isCreatingStudentOrganization = $isStudentSubmission
            && $request->input('student_organization_id') === '__new__';

        $validated = $request->validate([
            'account_type' => ['required', 'in:student,faculty,staff,supply_office,custodian_venue,custodian_equipment,igp'],
            'surname' => [$requiresPersonName ? 'required' : 'nullable', 'string', 'max:100'],
            'first_name' => [$requiresPersonName ? 'required' : 'nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'username' => ['required', 'email', 'max:255', 'unique:users,username'],
            'college_id' => ['required_if:account_type,student,faculty', 'nullable', 'exists:colleges,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'academic_program_id' => ['nullable', 'integer', 'exists:academic_programs,id'],
            'major' => ['nullable', 'string', 'max:255'],
            'grade_level' => ['nullable', Rule::in(['Grade 7', 'Grade 8', 'Grade 9', 'Grade 10'])],
            'school_id_number' => ['required_if:account_type,student', 'nullable', 'string', 'regex:/^\d{2}-\d{4}-\d{3}$/'],
            'faculty_id' => ['required_if:account_type,faculty', 'nullable', 'string', 'max:50', 'unique:users,faculty_id'],
            'faculty_adviser' => ['nullable', 'in:yes,no'],
            'position' => ['nullable', 'string', 'max:100'],
            'student_organization_id' => $isCreatingStudentOrganization
                ? ['required', 'in:__new__']
                : [
                    $isStudentSubmission ? 'required' : 'nullable',
                    'integer',
                    Rule::exists('student_organizations', 'id')->where('is_active', true),
                ],
            'new_student_organization_name' => [
                $isCreatingStudentOrganization ? 'required' : 'nullable',
                'string',
                'max:191',
                Rule::unique('student_organizations', 'name'),
            ],
            'new_student_organization_acronym' => ['nullable', 'string', 'max:50'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'office_or_organization' => $isSupplyOfficeSubmission
                ? ['required', Rule::in(['Supply Office'])]
                : ($isStaffSubmission || $isIgpSubmission
                ? ['nullable', Rule::in([...self::STAFF_DEPARTMENTS, 'other'])]
                : ['nullable', 'string', 'max:191']),
            'other_office_name' => ['required_if:office_or_organization,other', 'nullable', 'string', 'max:191'],
        ], [
            'school_id_number.regex' => 'Student ID must be in format: 23-0098-635 (2 digits - 4 digits - 3 digits).',
        ]);

        $accountMapping = $this->resolveAdminCreatedAccountMap($validated['account_type']);
        $selectedCollege = !empty($validated['college_id'])
            ? College::find($validated['college_id'])
            : null;
        $isHighSchoolStudent = $validated['account_type'] === 'student'
            && $selectedCollege?->abbreviation === 'PIT-HS';
        $academicProgram = !empty($validated['academic_program_id'])
            ? AcademicProgram::find($validated['academic_program_id'])
            : null;

        if ($validated['account_type'] === 'student') {
            if ($isHighSchoolStudent) {
                if (empty($validated['grade_level'])) {
                    return back()->withErrors(['grade_level' => 'Please select the student grade level.'])->withInput();
                }
                $validated['academic_program_id'] = null;
                $validated['major'] = null;
                $validated['department_id'] = null;
            } else {
                if (empty($validated['academic_program_id'])) {
                    return back()->withErrors(['academic_program_id' => 'Please select the student academic program.'])->withInput();
                }
                if (!$academicProgram || (int) $academicProgram->college_id !== (int) $validated['college_id']) {
                    return back()->withErrors(['academic_program_id' => 'Please select a program offered by the selected college.'])->withInput();
                }
                if (empty($validated['department_id'])) {
                    return back()->withErrors(['department_id' => 'Please select the student department.'])->withInput();
                }

                $availableMajors = $academicProgram->majors ?? [];
                if ($availableMajors !== [] && empty($validated['major'])) {
                    return back()->withErrors(['major' => 'Please select a major for this program.'])->withInput();
                }
                if (!empty($validated['major']) && !in_array($validated['major'], $availableMajors, true)) {
                    return back()->withErrors(['major' => 'Please select a major offered by the selected program.'])->withInput();
                }
                $validated['grade_level'] = null;
            }
        } else {
            $validated['academic_program_id'] = null;
            $validated['major'] = null;
            $validated['grade_level'] = null;
        }

        if ($validated['account_type'] === 'faculty' && empty($validated['department_id'])) {
            return back()->withErrors(['department_id' => 'Please select the faculty member department.'])->withInput();
        }
        $facultyAdviser = $request->input('faculty_adviser') === 'yes';

        if ($validated['account_type'] === 'faculty' && $facultyAdviser && empty($validated['student_organization_id'])) {
            $validated['student_organization_id'] = $this->resolvePreferredStudentOrganizationId(
                $validated['college_id'] ?? null,
                $validated['department_id'] ?? null,
            );
        }

        if ($validated['account_type'] === 'faculty' && $facultyAdviser && empty($validated['student_organization_id'])) {
            return back()->withErrors(['student_organization_id' => 'Please select the student organization this faculty adviser belongs to.'])->withInput();
        }

        $fullName = User::formatFullName(
            $validated['surname'] ?? null,
            $validated['first_name'] ?? null,
            $validated['middle_name'] ?? null,
            $validated['suffix'] ?? null,
        );
        if (trim((string) $fullName) === '') {
            $fullName = preg_replace('/[^A-Za-z0-9. _-]+/', '', (string) ($validated['username'] ?? ''));
            $fullName = trim((string) $fullName);
            if ($fullName === '') {
                $fullName = 'New User';
            }
        }

        $department = null;
        if (!empty($validated['department_id'])) {
            $department = Department::find($validated['department_id']);
            if ($department && (int) $department->college_id !== (int) $validated['college_id']) {
                return back()->withErrors(['department_id' => 'Please select a department under the selected college.'])
                    ->withInput();
            }
        }

        $isStudent = $validated['account_type'] === 'student';
        $isStaff = $validated['account_type'] === 'staff';
        $isSupplyOffice = $validated['account_type'] === 'supply_office';
        $isIgp = $validated['account_type'] === 'igp';
        $isAcademic = in_array($validated['account_type'], ['student', 'faculty'], true);
        $staffDepartment = $isSupplyOffice
            ? 'Supply Office'
            : ($isStaff || $isIgp
            ? (($validated['office_or_organization'] ?? null) === 'other'
                ? trim((string) ($validated['other_office_name'] ?? ''))
                : ($validated['office_or_organization'] ?? null))
            : null);
        $position = trim((string) ($validated['position'] ?? ''));
        $actor = Auth::user();

        $createdUser = DB::transaction(function () use (
            $validated,
            $accountMapping,
            $fullName,
            $position,
            $department,
            $isStudent,
            $isStaff,
            $isSupplyOffice,
            $isIgp,
            $isAcademic,
            $staffDepartment,
            $isHighSchoolStudent,
            $selectedCollege,
            $facultyAdviser,
            $isCreatingStudentOrganization,
            $actor,
        ): User {
            $studentOrganizationId = $validated['student_organization_id'] ?? null;
            if ($isCreatingStudentOrganization) {
                $organization = StudentOrganization::create([
                    'name' => trim($validated['new_student_organization_name']),
                    'acronym' => trim((string) ($validated['new_student_organization_acronym'] ?? '')) ?: null,
                    'college_id' => $validated['college_id'] ?? null,
                    'department_id' => $validated['department_id'] ?? null,
                    'organization_type' => 'Student Organization',
                    'is_active' => true,
                ]);
                $studentOrganizationId = $organization->id;
            }

            $createdUser = User::create([
                'username' => strtolower(trim($validated['username'])),
                'name' => $fullName,
                'surname' => trim((string) ($validated['surname'] ?? '')) ?: null,
                'first_name' => trim((string) ($validated['first_name'] ?? '')) ?: null,
                'middle_name' => trim((string) ($validated['middle_name'] ?? '')) ?: null,
                'suffix' => trim((string) ($validated['suffix'] ?? '')) ?: null,
                'role' => $accountMapping['role'],
                'requestor_type' => $accountMapping['requestor_type'],
                'school_id_number' => $isStudent ? $validated['school_id_number'] : null,
                'faculty_id' => $validated['account_type'] === 'faculty' ? $validated['faculty_id'] : null,
                'position' => match ($validated['account_type']) {
                    'custodian_venue' => 'Facility Custodian',
                    'custodian_equipment' => 'Equipment Custodian',
                    'supply_office' => $position !== '' ? $position : 'Supply Office Staff',
                    'igp' => 'IGP Coordinator',
                    default => $position !== '' ? $position : match ($validated['account_type']) {
                        'student' => 'Student Representative',
                        'faculty' => 'Faculty',
                        'staff' => null,
                        default => null,
                    },
                },
                'office_or_organization' => $isStaff || $isSupplyOffice || $isIgp
                    ? ($staffDepartment !== '' ? $staffDepartment : null)
                    : (! $isStudent && ($validated['office_or_organization'] ?? null)),
                'contact_number' => $validated['contact_number'] ?? null,
                'department' => $isHighSchoolStudent
                    ? $selectedCollege->name
                    : ($isAcademic ? $department?->name : ($isStaff || $isSupplyOffice || $isIgp ? ($staffDepartment !== '' ? $staffDepartment : null) : null)),
                'college_id' => $isAcademic ? $validated['college_id'] : null,
                'department_id' => $isAcademic ? $validated['department_id'] : null,
                'academic_program_id' => $isStudent ? ($validated['academic_program_id'] ?? null) : null,
                'major' => $isStudent ? ($validated['major'] ?? null) : null,
                'grade_level' => $isStudent ? ($validated['grade_level'] ?? null) : null,
                'is_active' => true,
                'google_id' => null,
                'email_verified_at' => now(),
            ]);

            if ($isStudent && $studentOrganizationId) {
                StudentOrganizationMember::updateOrCreate(
                    ['user_id' => $createdUser->id, 'student_organization_id' => $studentOrganizationId],
                    // FIX-02-DEC: reservation rights only when the creator is the organization authority.
                    ['membership_role' => 'Member', 'can_submit_requests' => \App\Support\OrganizationAffiliation::canAuthorize($actor), 'is_active' => true],
                );
            }

            if ($validated['account_type'] === 'faculty' && $facultyAdviser && ! empty($studentOrganizationId)) {
                StudentOrganizationMember::updateOrCreate(
                    ['user_id' => $createdUser->id, 'student_organization_id' => $studentOrganizationId],
                    ['membership_role' => 'Adviser', 'can_submit_requests' => false, 'is_active' => true],
                );
            }

            $this->recordUserAudit($actor, $createdUser, 'user_created', 'Created a new user account.', [], [
                'name' => $createdUser->name,
                'username' => $createdUser->username,
                'role' => $createdUser->role,
                'requestor_type' => $createdUser->requestor_type,
            ]);

            return $createdUser;
        });

        $redirect = redirect()->route('admin.users')
            ->with('success', 'User account created. A secure password setup link will be sent to the registered email address.');

        try {
            $status = Password::sendResetLink(['username' => $createdUser->username]);
            if ($status !== Password::RESET_LINK_SENT) {
                $redirect->with('warning', 'User account created, but the password setup link could not be sent.');
            }
        } catch (\Throwable $exception) {
            Password::broker()->deleteToken($createdUser);
            Log::warning('Failed to send password setup link for admin-created user.', [
                'user_id' => $createdUser->id,
                'exception' => $exception::class,
            ]);
            $redirect->with('warning', 'User account created, but the password setup link could not be sent.');
        }

        return $redirect;
    }

    public function updateUser(Request $request, User $user)
    {
        $currentUser = Auth::user();
        if ($currentUser && $currentUser->id === $user->id) {
            return redirect()->route('admin.users')->with('error', 'You cannot change your own admin account.');
        }
        if ($request->routeIs('admin.users.update')
            && in_array($user->role, ['admin', 'facility_admin', 'supply_office'], true)) {
            return redirect()->route('admin.users')->with('error', 'Privileged accounts can only receive secondary role assignments through Supply Office user management.');
        }

        $editableRoles = ['requestor', 'custodian-venue', 'custodian-equipment', 'admin', 'supply_office', $user->role];

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'username' => ['required', 'string', 'max:255', 'unique:users,username,' . $user->id],
            'role' => ['required', 'in:' . implode(',', $editableRoles)],
            'additional_roles_present' => ['nullable', 'boolean'],
            'additional_roles' => ['nullable', 'array'],
            'additional_roles.*' => ['string', 'distinct', 'in:custodian-venue,custodian-equipment'],
            'is_active' => ['sometimes', 'boolean'],
            'department' => ['nullable', 'string', 'max:255'],
            'requestor_type' => ['nullable', 'in:student,faculty,staff,outsider'],
            'college_id' => ['nullable', 'exists:colleges,id'],
            'department_id' => ['nullable', 'exists:departments,id'],
            'school_id_number' => ['nullable', 'string', 'max:255'],
            'faculty_id' => ['nullable', 'string', 'max:50', 'unique:users,faculty_id,' . $user->id],
            'staff_id' => ['nullable', 'string', 'max:50'],
            'faculty_adviser' => ['nullable', 'in:yes,no'],
            'position' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string', PasswordRule::defaults(), 'confirmed'],
            'student_organization_id' => ['nullable', 'integer', 'exists:student_organizations,id'],
            'office_or_organization' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:255'],
            'org_authority' => ['sometimes', 'boolean'],
        ]);

        $previousRole = $user->role;
        $newRole = $validated['role'];
        $newAdditionalRoles = $request->has('additional_roles_present')
            ? array_values(array_diff(array_unique($validated['additional_roles'] ?? []), [$newRole]))
            : ($user->additional_roles ?? []);
        $newRequestorType = match ($newRole) {
            'requestor' => $validated['requestor_type'] ?? $user->requestor_type,
            'student', 'faculty', 'outsider' => $newRole,
            default => null,
        };
        $facultyAdviser = $newRequestorType === 'faculty' && $request->input('faculty_adviser') === 'yes';
        $selectedOrganizationId = (int) ($validated['student_organization_id'] ?? 0);
        $department = !empty($validated['department_id']) ? Department::find($validated['department_id']) : null;
        if ($department && !empty($validated['college_id']) && (int) $department->college_id !== (int) $validated['college_id']) {
            return redirect()->route('admin.users')->withErrors(['department_id' => 'Please select a department under the selected college.'])->withInput();
        }
        if ($newRequestorType === 'faculty' && $facultyAdviser && empty($selectedOrganizationId)) {
            $selectedOrganizationId = (int) $this->resolvePreferredStudentOrganizationId(
                $validated['college_id'] ?? $user->college_id,
                $validated['department_id'] ?? $user->department_id,
                null,
            ) ?: 0;
        }

        if ($newRequestorType === 'faculty' && $facultyAdviser && $selectedOrganizationId <= 0) {
            return redirect()->route('admin.users')->withErrors(['student_organization_id' => 'Faculty advisers must be linked to a student organization.'])->withInput();
        }

        $explicitName = trim((string) ($validated['name'] ?? ''));
        $nameToStore = $explicitName !== ''
            ? $explicitName
            : User::formatFullName(
                $validated['surname'] ?? null,
                $validated['first_name'] ?? null,
                $validated['middle_name'] ?? null,
                $validated['suffix'] ?? null,
            );

        $adminRoles = ['admin', 'supply_office'];
        $newIsActive = $request->boolean('is_active', $user->is_active ?? true);
        $privilegedRoles = ['admin', 'facility_admin', 'supply_office'];
        $isPrivilegedTarget = in_array($previousRole, $privilegedRoles, true);

        if ($isPrivilegedTarget && ($newRole !== $previousRole || $newIsActive !== (bool) $user->is_active)) {
            return redirect()->route('admin.users')->with('error', 'Privileged administrator roles and account status cannot be changed through user management.');
        }

        if ($currentUser
            && in_array($currentUser->role, $adminRoles, true)
            && ! in_array($previousRole, $adminRoles, true)
            && in_array($newRole, $adminRoles, true)) {
            if (! ($newRole === 'supply_office' && $currentUser->role === 'admin')) {
                return redirect()->route('admin.users')->with('error', 'Admin role assignment is restricted. Please keep the existing privilege model unchanged.');
            }
        }

        // Identity and Affiliation Verification: a self-registered account becomes a Student,
        // Faculty or Staff account only through the Supply Office document review.
        if (User::verificationEnabled()
            && $user->role === 'requestor'
            && ! $user->isVerified()
            && in_array($newRequestorType, ['student', 'faculty', 'staff'], true)
            && $newRequestorType !== $user->requestor_type) {
            return redirect()->route('admin.users')->with('error', 'This account is waiting for identity and affiliation verification. Approve it from Account Verification to change its category.');
        }

        $previouslyCustodian = $user->isCustodian();
        $newlyCustodian = in_array($newRole, ['custodian', 'custodian-venue', 'custodian-equipment'], true)
            || collect($newAdditionalRoles)->contains(fn (string $role): bool => str_starts_with($role, 'custodian'));

        if ($previouslyCustodian && ! $newlyCustodian) {
            $venueAssignments = $user->venues()->where('is_active', true)->pluck('name')->filter()->all();
            $equipmentAssignments = $user->equipmentItems()->where('is_active', true)->pluck('name')->filter()->all();
            $affected = array_values(array_filter(array_merge($venueAssignments, $equipmentAssignments), fn ($value) => is_string($value) && trim($value) !== ''));

            if ($affected !== []) {
                $names = implode(', ', $affected);
                return redirect()->route('admin.users')->with('error', 'This user is still assigned as custodian for active resources (' . $names . '). Reassign those items before changing the role.');
            }
        }

        $oldValues = [
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role,
            'additional_roles' => $user->additional_roles ?? [],
            'requestor_type' => $user->requestor_type,
            'is_active' => $user->is_active,
        ];

        $passwordChanged = ! empty($validated['password']);
        DB::transaction(function () use ($user, $nameToStore, $validated, $newRole, $newAdditionalRoles, $newRequestorType, $newIsActive, $department, $passwordChanged, $facultyAdviser, $selectedOrganizationId, $currentUser, $oldValues): void {
            $user->fill([
                'name' => $nameToStore,
                'surname' => trim((string) ($validated['surname'] ?? '')) ?: null,
                'first_name' => trim((string) ($validated['first_name'] ?? '')) ?: null,
                'middle_name' => trim((string) ($validated['middle_name'] ?? '')) ?: null,
                'suffix' => trim((string) ($validated['suffix'] ?? '')) ?: null,
                'username' => strtolower(trim($validated['username'])),
                'role' => $newRole,
                'is_active' => $newIsActive,
                'department' => $validated['department'] ?? null,
                'requestor_type' => $newRequestorType,
                'school_id_number' => $newRequestorType === 'student' ? ($validated['school_id_number'] ?? null) : null,
                'college_id' => in_array($newRequestorType, ['student', 'faculty'], true) ? ($validated['college_id'] ?? null) : null,
                'department_id' => in_array($newRequestorType, ['student', 'faculty'], true) ? ($validated['department_id'] ?? null) : null,
                'department' => $newRole === 'supply_office'
                    ? 'Supply Office'
                    : (in_array($newRequestorType, ['student', 'faculty'], true) ? ($department?->name ?? $validated['department'] ?? null) : null),
                'faculty_id' => $newRequestorType === 'faculty' ? ($validated['faculty_id'] ?? null) : null,
                'position' => $validated['position'] ?? null,
                'office_or_organization' => $newRole === 'supply_office'
                    ? 'Supply Office'
                    : (in_array($newRequestorType, ['staff', 'outsider'], true) ? ($validated['office_or_organization'] ?? null) : null),
                'contact_number' => $validated['contact_number'] ?? null,
            ]);
            $user->additional_roles = $newAdditionalRoles;
            // FIX-07: Employee ID for staff (cleared for other categories).
            if (\App\Support\OrganizationAffiliation::enabled()) {
                $user->staff_id = $newRequestorType === 'staff' ? (trim((string) ($validated['staff_id'] ?? '')) ?: null) : null;
            }
            if ($passwordChanged) {
                $user->password = Hash::make($validated['password']);
            }
            $user->save();
            if ($passwordChanged) {
                $user->tokens()->delete();
            }
            if (! $user->is_active) {
                $this->revokeUserAccess($user);
            }

            if ($user->isStudent() && !empty($validated['student_organization_id'])) {
                // FIX-02-DEC: saving the form does not re-grant a revoked or expired authorization;
                // a new link gets reservation rights only from the organization authority.
                $membership = StudentOrganizationMember::firstOrNew(['user_id' => $user->id, 'student_organization_id' => $validated['student_organization_id']]);
                if (! $membership->exists) {
                    $membership->forceFill(['membership_role' => 'Member', 'can_submit_requests' => \App\Support\OrganizationAffiliation::canAuthorize($currentUser)]);
                }
                $membership->is_active = true;
                $membership->save();
            }
            // FIX-02-DEC: the System Administrator designates the organization authority.
            if ($currentUser->isSystemAdmin() && \App\Support\OrganizationAffiliation::authorizationColumns() && array_key_exists('org_authority', $validated)) {
                $user->forceFill(['org_authority' => (bool) $validated['org_authority']])->save();
            }

            if ($user->isFaculty() && $facultyAdviser && $selectedOrganizationId > 0) {
                StudentOrganizationMember::updateOrCreate(
                    ['user_id' => $user->id, 'student_organization_id' => $selectedOrganizationId],
                    ['membership_role' => 'Adviser', 'can_submit_requests' => false, 'is_active' => true],
                );
            }
            // FIX-07: an advising assignment is not kept after "No", another organization,
            // or a change away from Faculty.
            StudentOrganizationMember::query()
                ->where('user_id', $user->id)
                ->where('membership_role', 'Adviser')
                ->where('is_active', true)
                ->when($user->isFaculty() && $facultyAdviser && $selectedOrganizationId > 0, fn ($query) => $query->where('student_organization_id', '!=', $selectedOrganizationId))
                ->update(['is_active' => false]);

            $this->recordUserAudit($currentUser, $user, 'user_updated', 'Updated user account details.', $oldValues, [
                'name' => $user->name,
                'username' => $user->username,
                'role' => $user->role,
                'additional_roles' => $user->additional_roles ?? [],
                'requestor_type' => $user->requestor_type,
                'is_active' => $user->is_active,
            ]);
        });

        return redirect()->route('admin.users')->with('success', 'User updated successfully.');
    }

    public function destroyUser(User $user)
    {
        $currentUser = Auth::user();
        if ($currentUser && $currentUser->id === $user->id) {
            return redirect()->route('admin.users')->with('error', 'You cannot deactivate your own account.');
        }
        if (in_array($user->role, ['admin', 'facility_admin', 'supply_office'], true)) {
            return redirect()->route('admin.users')->with('error', 'Privileged administrator accounts cannot be deactivated through user management.');
        }

        $venueAssignments = $user->venues()->where('is_active', true)->pluck('name')->filter()->all();
        $equipmentAssignments = $user->equipmentItems()->where('is_active', true)->pluck('name')->filter()->all();
        $affected = array_values(array_filter(array_merge($venueAssignments, $equipmentAssignments), fn ($value) => is_string($value) && trim($value) !== ''));

        if ($affected !== []) {
            $names = implode(', ', $affected);
            return redirect()->route('admin.users')->with('error', 'This user has active custodian assignments (' . $names . '). Reassign them before deactivating the account.');
        }

        $oldValues = [
            'is_active' => $user->is_active,
        ];

        DB::transaction(function () use ($user, $currentUser, $oldValues): void {
            $user->update(['is_active' => false]);
            $this->revokeUserAccess($user);

            $this->recordUserAudit($currentUser, $user, 'user_deactivated', 'Deactivated the user account.', $oldValues, [
                'is_active' => $user->fresh()->is_active,
            ]);
        });

        return redirect()->route('admin.users')->with('success', 'User deactivated successfully.');
    }

    private function revokeUserAccess(User $user): void
    {
        $user->tokens()->delete();

        if (config('session.driver') !== 'database') {
            return;
        }

        $sessionTable = (string) config('session.table', 'sessions');
        if (Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)->where('user_id', $user->getKey())->delete();
        }
    }

    public function reactivateUser(User $user)
    {
        if (in_array($user->role, ['admin', 'facility_admin', 'supply_office'], true)) {
            return redirect()->route('admin.users')->with('error', 'Privileged administrator account status cannot be changed through user management.');
        }

        $oldValues = [
            'is_active' => $user->is_active,
        ];

        DB::transaction(function () use ($user, $oldValues): void {
            $user->update(['is_active' => true]);

            $this->recordUserAudit(Auth::user(), $user, 'user_reactivated', 'Reactivated a deactivated user account.', $oldValues, [
                'is_active' => $user->fresh()->is_active,
            ]);
        });

        return redirect()->route('admin.users')->with('success', 'User reactivated successfully.');
    }

    public function reports(Request $request)
    {
        return app(SupplyOfficeController::class)->usageReports($request);
    }

    public function settings(Request $request)
    {
        $user = Auth::user();

        return view('supply-office.settings', [
            'user' => $user,
            'appName' => config('app.name'),
            'appEnv' => config('app.env'),
            'appUrl' => config('app.url'),
            'maintenanceMode' => app()->isDownForMaintenance(),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'surname' => ['nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:50'],
            'contact_number' => ['nullable', 'string', 'max:255'],
            'office_or_organization' => ['nullable', 'string', 'max:255'],
        ]);

        $fullName = User::formatFullName(
            $validated['surname'] ?? null,
            $validated['first_name'] ?? null,
            $validated['middle_name'] ?? null,
            $validated['suffix'] ?? null,
        );

        $user->fill($validated + ['name' => $fullName]);
        $user->save();

        $route = $request->routeIs('admin.*') ? 'admin.settings' : 'supply-office.settings';

        return redirect()->route($route)->with('success', 'Profile updated successfully.');
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ]);

        $user = Auth::user();
        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $user->password = Hash::make($request->password);
        $user->save();
        $user->tokens()->delete();
        $this->notifyPasswordChanged($user);

        return redirect()->route('supply-office.settings')->with('success', 'Password updated successfully.');
    }

    public function updateNotificationPreferences(Request $request)
    {
        $route = $request->routeIs('admin.*') ? 'admin.settings' : 'supply-office.settings';

        return $this->saveNotificationPreferences($request, $route);
    }

    public function updateSignature(Request $request)
    {
        $route = $request->routeIs('admin.*') ? 'admin.settings' : 'supply-office.settings';

        return $this->saveSignature($request, $route);
    }

    public function calendar(Request $request)
    {
        $requests = FacilityRequest::where('venue_status', 'approved')
            ->where('equipment_status', 'approved')
            ->where('status', '!=', 'cancelled')
            ->orderBy('start_date')
            ->get();

        $calendarItems = [];
        foreach ($requests as $req) {
            $start = $req->start_date;
            $end = $req->end_date ?: $req->start_date;

            $current = $start->copy();
            while ($current->lte($end)) {
                $key = $current->toDateString();
                $calendarItems[$key][] = $req;
                $current->addDay();
            }
        }

        return view('supply-office.calendar', [
            'calendarItems' => $calendarItems,
        ]);
    }

    public function auditLogs(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $allLogs = $this->filteredAuditLogs($request);
        $perPage = 50;
        $auditLogs = new LengthAwarePaginator(
            $allLogs->forPage(LengthAwarePaginator::resolveCurrentPage(), $perPage)->values(),
            $allLogs->count(),
            $perPage,
            LengthAwarePaginator::resolveCurrentPage(),
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $actions = \App\Models\RequestHistory::query()->select('action')->distinct()->pluck('action')
            ->concat(AuditLog::query()->select('action')->distinct()->pluck('action'))
            ->unique()->sort()->values();

        return view('supply-office.audit-logs', [
            'auditLogs' => $auditLogs,
            'filters' => $request->only(['search', 'action', 'user_id', 'date_from', 'date_to']),
            'users' => User::orderBy('name')->get(['id', 'name']),
            'actions' => $actions,
            'totalMatchingLogs' => $allLogs->count(),
        ]);
    }

    public function exportAuditLogs(Request $request): StreamedResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $logs = $this->filteredAuditLogs($request);
        $filename = 'audit-logs-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($logs): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                throw new \RuntimeException('Unable to open CSV output stream.');
            }

            fwrite($handle, "\xEF\xBB\xBF");
            $safeCsvText = static function (?string $value): string {
                $value = $value ?? '';
                return preg_match('/^[\s\t\r]*[=+\-@]/u', $value) === 1 ? "'" . $value : $value;
            };

            fputcsv($handle, ['Timestamp', 'User', 'Action', 'Request', 'Details', 'Changes']);
            foreach ($logs as $log) {
                $oldValues = is_array($log->old_values ?? null) ? $log->old_values : [];
                $newValues = is_array($log->new_values ?? null) ? $log->new_values : [];
                $changes = [];
                foreach (array_unique(array_merge(array_keys($oldValues), array_keys($newValues))) as $field) {
                    $oldValue = $oldValues[$field] ?? null;
                    $newValue = $newValues[$field] ?? null;
                    if ($oldValue !== $newValue) {
                        $changes[] = $field . ': ' . json_encode($oldValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            . ' -> ' . json_encode($newValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }

                fputcsv($handle, [
                    $log->occurred_at?->format('Y-m-d H:i:s') ?? '',
                    $safeCsvText($log->user?->name ?? 'System'),
                    $safeCsvText((string) $log->action),
                    $safeCsvText($log->facilityRequest?->control_number ?? $log->targetUser?->name ?? ''),
                    $safeCsvText((string) ($log->detail ?? '')),
                    $safeCsvText(implode('; ', $changes)),
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filteredAuditLogs(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'action' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $search = trim((string) ($filters['search'] ?? ''));
        $action = $filters['action'] ?? null;
        $userId = $filters['user_id'] ?? null;
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;

        $requestHistoryQuery = \App\Models\RequestHistory::with(['facilityRequest', 'user'])
            ->when($action, fn ($query) => $query->where('action', $action))
            ->when($userId, fn ($query) => $query->where('user_id', $userId))
            ->when($dateFrom, fn ($query) => $query->whereDate('occurred_at', '>=', $dateFrom))
            ->when($dateTo, fn ($query) => $query->whereDate('occurred_at', '<=', $dateTo))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($searchQuery) use ($search): void {
                    $searchQuery->where('action', 'like', '%' . $search . '%')
                        ->orWhere('detail', 'like', '%' . $search . '%')
                        ->orWhereHas('facilityRequest', function ($requestQuery) use ($search): void {
                            $requestQuery->where('control_number', 'like', '%' . $search . '%')
                                ->orWhere('name_of_activity', 'like', '%' . $search . '%');
                        })
                        ->orWhereHas('user', fn ($userQuery) => $userQuery->where('name', 'like', '%' . $search . '%'));
                });
            });

        $requestLogs = $requestHistoryQuery->get()->map(function ($log) {
            $log->kind = 'request';
            $log->old_values = [];
            $log->new_values = [];
            return $log;
        });

        $userAuditLogs = AuditLog::with(['actor', 'targetUser'])
            ->when($action, fn ($query) => $query->where('action', $action))
            ->when($userId, fn ($query) => $query->where(fn ($userQuery) => $userQuery->where('actor_id', $userId)->orWhere('target_user_id', $userId)))
            ->when($dateFrom, fn ($query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo, fn ($query) => $query->whereDate('created_at', '<=', $dateTo))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($searchQuery) use ($search): void {
                    $searchQuery->where('action', 'like', '%' . $search . '%')
                        ->orWhere('details', 'like', '%' . $search . '%')
                        ->orWhereHas('actor', fn ($userQuery) => $userQuery->where('name', 'like', '%' . $search . '%'))
                        ->orWhereHas('targetUser', fn ($userQuery) => $userQuery->where('name', 'like', '%' . $search . '%'));
                });
            })
            ->get()
            ->map(function (AuditLog $log) {
                $log->kind = 'user_management';
                $log->occurred_at = $log->created_at;
                $log->user = $log->actor;
                $log->facilityRequest = null;
                $log->detail = $log->details;
                return $log;
            });

        return $requestLogs->concat($userAuditLogs)
            ->sortByDesc(fn ($log) => $log->occurred_at?->toDateTimeString() ?? $log->created_at?->toDateTimeString())
            ->values();
    }

    protected function recordUserAudit(?User $actor, ?User $targetUser, string $action, string $details = '', array $oldValues = [], array $newValues = []): void
    {
        AuditLog::create([
            'actor_id' => $actor?->id,
            'target_user_id' => $targetUser?->id,
            'action' => $action,
            'details' => $details,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }
}