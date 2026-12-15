<?php
namespace App\Models;

use App\Models\Equipment;
use App\Models\College;
use App\Models\Department;
use App\Models\Venue;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Auth\Passwords\CanResetPassword as CanResetPasswordTrait;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\HasApiTokens;
use App\Notifications\ResetPasswordNotification;

class User extends Authenticatable implements CanResetPassword
{
    use \App\Models\Concerns\SerializesDatesInAppTimezone;

    use HasFactory, Notifiable, HasApiTokens, CanResetPasswordTrait;

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if (empty($user->getAttribute('name')) && (
                ! empty($user->surname)
                || ! empty($user->first_name)
                || ! empty($user->middle_name)
                || ! empty($user->suffix)
            )) {
                $user->attributes['name'] = self::formatFullName(
                    $user->surname,
                    $user->first_name,
                    $user->middle_name,
                    $user->suffix,
                );
            }

            if (! empty($user->getAttribute('name')) && empty($user->surname) && empty($user->first_name) && empty($user->middle_name) && empty($user->suffix)) {
                $parsed = self::parseFullName($user->getAttribute('name'));
                $user->attributes['surname'] = $parsed['surname'];
                $user->attributes['first_name'] = $parsed['first_name'];
                $user->attributes['middle_name'] = $parsed['middle_name'];
                $user->attributes['suffix'] = $parsed['suffix'];
            }
        });
    }

    public static function parseFullName(?string $value): array
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return ['surname' => null, 'first_name' => null, 'middle_name' => null, 'suffix' => null];
        }

        $suffixPattern = '/^(jr\.?|sr\.?|ii|iii|iv|v)$/i';
        $normalized = str_replace(['  ', "\t", "\n", "\r"], ' ', $raw);
        $parts = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($normalized !== '' && str_contains($normalized, ',')) {
            [$surname, $rest] = array_map('trim', explode(',', $normalized, 2));
            $suffix = '';
            $restParts = preg_split('/\s+/', trim((string) $rest), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($restParts !== [] && preg_match($suffixPattern, end($restParts))) {
                $suffix = array_pop($restParts);
            }
            $firstName = $restParts[0] ?? null;
            $middleName = count($restParts) > 1 ? implode(' ', array_slice($restParts, 1)) : null;

            return [
                'surname' => trim((string) $surname) !== '' ? trim((string) $surname) : null,
                'first_name' => $firstName !== '' ? $firstName : null,
                'middle_name' => $middleName !== '' ? $middleName : null,
                'suffix' => $suffix !== '' ? $suffix : null,
            ];
        }

        $suffix = '';
        if ($parts !== [] && preg_match($suffixPattern, end($parts))) {
            $suffix = array_pop($parts);
        }

        if (count($parts) <= 1) {
            return [
                'surname' => count($parts) === 1 ? $parts[0] : null,
                'first_name' => null,
                'middle_name' => null,
                'suffix' => $suffix !== '' ? $suffix : null,
            ];
        }

        $firstName = array_shift($parts);
        $lastName = array_pop($parts);

        return [
            'surname' => $lastName !== '' ? $lastName : null,
            'first_name' => $firstName !== '' ? $firstName : null,
            'middle_name' => $parts !== [] ? implode(' ', $parts) : null,
            'suffix' => $suffix !== '' ? $suffix : null,
        ];
    }

    protected $fillable = [
        'username',
        'e_signature_file',
        'notification_preferences',
        'password',
        'name',
        'surname',
        'first_name',
        'middle_name',
        'suffix',
        'role',
        'additional_roles',
        'is_active',
        'department',
        'college_id',
        'department_id',
        'academic_program_id',
        'major',
        'grade_level',
        'position',
        'requestor_type',
        'school_id_number',
        'faculty_id',
        'staff_id',
        'office_or_organization',
        'organization_acronym',
        'organization_type',
        'contact_number',
        'email_verified_at',
        'otp_hash',
        'otp_expires_at',
        'otp_attempts',
        'otp_last_sent_at',
        'google_id',
    ];

    public static function formatFullName(?string $surname = null, ?string $firstName = null, ?string $middleName = null, ?string $suffix = null): string
    {
        $surname = trim((string) ($surname ?? ''));
        $firstName = trim((string) ($firstName ?? ''));
        $middleName = trim((string) ($middleName ?? ''));
        $suffix = trim((string) ($suffix ?? ''));

        // Build user-friendly format: FirstName MiddleName Surname Suffix
        $parts = array_filter([
            $firstName,
            $middleName,
            $surname,
            $suffix,
        ], static fn ($part) => $part !== '');

        return implode(' ', $parts);
    }

    public function getNameAttribute(): string
    {
        // Return stored name if it exists; only format from components if name is empty
        if (!empty($this->attributes['name'])) {
            return (string) $this->attributes['name'];
        }

        // Format from split-name components as fallback
        return self::formatFullName($this->surname, $this->first_name, $this->middle_name, $this->suffix);
    }

    public function setNameAttribute($value): void
    {
        $raw = trim((string) $value);
        $this->attributes['name'] = $raw !== '' ? $raw : null;

        if ($raw === '') {
            $this->attributes['surname'] = null;
            $this->attributes['first_name'] = null;
            $this->attributes['middle_name'] = null;
            $this->attributes['suffix'] = null;
            return;
        }

        $suffixPattern = '/^(jr\.?|sr\.?|ii|iii|iv|v)$/i';
        $normalized = str_replace(['  ', "\t", "\n", "\r"], ' ', $raw);
        $parts = preg_split('/\s+/', trim($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($normalized !== '' && str_contains($normalized, ',')) {
            [$surname, $rest] = array_map('trim', explode(',', $normalized, 2));
            $surname = trim((string) $surname);
            $restParts = preg_split('/\s+/', trim((string) $rest), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $suffix = '';
            if ($restParts !== [] && preg_match($suffixPattern, end($restParts))) {
                $suffix = array_pop($restParts);
            }
            $firstName = $restParts[0] ?? null;
            $middleName = count($restParts) > 1 ? implode(' ', array_slice($restParts, 1)) : null;

            $this->attributes['surname'] = $surname !== '' ? $surname : null;
            $this->attributes['first_name'] = $firstName !== '' ? $firstName : null;
            $this->attributes['middle_name'] = $middleName !== '' ? $middleName : null;
            $this->attributes['suffix'] = $suffix !== '' ? $suffix : null;
            return;
        }

        $suffix = '';
        if ($parts !== [] && preg_match($suffixPattern, end($parts))) {
            $suffix = array_pop($parts);
        }

        if (count($parts) <= 1) {
            $this->attributes['surname'] = count($parts) === 1 ? $parts[0] : null;
            $this->attributes['first_name'] = null;
            $this->attributes['middle_name'] = null;
            $this->attributes['suffix'] = $suffix !== '' ? $suffix : null;
            return;
        }

        $firstName = array_shift($parts);
        $lastName = array_pop($parts);

        $this->attributes['surname'] = $lastName !== '' ? $lastName : null;
        $this->attributes['first_name'] = $firstName !== '' ? $firstName : null;
        $this->attributes['middle_name'] = $parts !== [] ? implode(' ', $parts) : null;
        $this->attributes['suffix'] = $suffix !== '' ? $suffix : null;
    }

    protected $hidden = ['password', 'remember_token', 'verification_resubmit_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'org_authority' => 'boolean',
            'otp_expires_at' => 'datetime',
            'verification_resubmit_expires_at' => 'datetime',
            'otp_last_sent_at' => 'datetime',
            'notification_preferences' => 'array',
            'additional_roles' => 'array',
            'is_active' => 'boolean',
            'verified_at' => 'datetime',
            'verification_submitted_at' => 'datetime',
        ];
    }

    /** Decision D4: accepted IDs for account verification. */
    /** QA-10: organization types offered at sign-up ("Other" asks for a description). */
    public const ORGANIZATION_TYPES = [
        'Government Agency',
        'Private Organization',
        'School or Educational Institution',
        'Other',
    ];

    public const VERIFICATION_ID_TYPES = [
        // Identity and Affiliation Verification: the PIT ID matching the account type.
        'pit_student_id' => 'PIT Student ID',
        'pit_faculty_id' => 'PIT Faculty ID',
        'pit_staff_id' => 'PIT Staff ID',
        'pit_id' => 'PIT ID (student, faculty or staff)', // older submissions
        'philsys' => 'National ID (PhilSys)',
        'drivers_license' => "Driver's license",
        'passport' => 'Passport',
        'umid' => 'UMID',
        'prc' => 'PRC ID',
        'postal' => 'Postal ID',
        'voters' => "Voter's ID",
        'other_government' => 'Other government-issued ID',
    ];

    /** Categories a requestor can claim at registration. */
    public const CLAIMABLE_REQUESTOR_TYPES = ['student', 'faculty', 'staff', 'outsider'];

    private static ?bool $verificationColumns = null;

    /** False until the D4 migration has run, so a code-only deploy keeps working. */
    public static function verificationEnabled(): bool
    {
        return self::$verificationColumns ??= \Illuminate\Support\Facades\Schema::hasColumn('users', 'verification_status');
    }

    public function isVerified(): bool
    {
        return ($this->verification_status ?? 'verified') === 'verified';
    }

    public function verificationStatusLabel(): string
    {
        return match ($this->verification_status ?? 'verified') {
            'verified' => 'Verified',
            'pending' => 'Pending Verification',
            'documents_requested' => 'Additional Document Required',
            'rejected' => 'Rejected — please upload again',
            default => 'Unverified',
        };
    }

    /** DEC15-005: an applicant whose account is not verified cannot sign in to the system. */
    public function isLoginBlockedByVerification(): bool
    {
        return $this->role === 'requestor' && self::verificationEnabled() && ! $this->isVerified();
    }

    /** DEC15-005: earlier verification uploads kept after a replacement (audit). */
    public function verificationDocuments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AccountVerificationDocument::class);
    }

    public function verificationIdTypeLabel(): ?string
    {
        return self::VERIFICATION_ID_TYPES[$this->verification_id_type] ?? null;
    }

    public function verificationAffiliationTypeLabel(): ?string
    {
        return \App\Support\AccountVerificationDocuments::AFFILIATION_TYPES[$this->verification_affiliation_type ?? ''] ?? null;
    }

    // Override default auth field
    public function getAuthIdentifierName(): string
    {
        return 'username';
    }

    public function getEmailForPasswordReset(): string
    {
        return $this->username;
    }

    /** Request positions the form and the server accept. */
    public const REQUEST_POSITIONS = ['Student', 'Faculty', 'Staff', 'Instructor', 'Professor', 'Department Chair', 'Coordinator', 'Office Staff', 'External Partner', 'Student Organization', 'Other'];

    /**
     * The position used on a request: the account's own position, or a default for
     * the requestor type when the account has none (accounts from the public sign-up
     * have no position). The request form and the server both use this.
     */
    public function requestPosition(): string
    {
        $profile = trim((string) ($this->position ?? ''));
        if ($profile !== '') {
            return in_array($profile, self::REQUEST_POSITIONS, true) ? $profile : 'Other';
        }

        return self::defaultPositionFor($this->requestor_type);
    }

    public static function defaultPositionFor(?string $requestorType): string
    {
        return match ($requestorType) {
            'student' => 'Student Organization',
            'faculty' => 'Faculty',
            'staff' => 'Staff',
            'outsider' => 'External Partner',
            default => 'Requestor',
        };
    }

    public function routeNotificationForMail(): string
    {
        return $this->username;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function hasRole(string $role): bool
    {
        return $this->role === $role
            || in_array($role, $this->additional_roles ?? [], true);
    }

    /**
     * DEC15-001: a self-registered account whose email address is not confirmed yet (a code
     * was sent, the email is not verified). Accounts created by an administrator, through
     * Google, or before email codes existed never match.
     */
    public function isAwaitingEmailVerification(): bool
    {
        return $this->role === 'requestor'
            && $this->email_verified_at === null
            && $this->otp_last_sent_at !== null;
    }

    /** DEC15-001: leaves out accounts still awaiting email verification (Account Verification, Users Management). */
    public function scopeEmailConfirmed(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('role')
            ->orWhere('role', '!=', 'requestor')
            ->orWhereNotNull('email_verified_at')
            ->orWhereNull('otp_last_sent_at'));
    }

    public function scopeWithAnyRole(Builder $query, array $roles): Builder
    {
        return $query->where(function (Builder $roleQuery) use ($roles): void {
            $roleQuery->whereIn('role', $roles);
            foreach ($roles as $role) {
                $roleQuery->orWhereJsonContains('additional_roles', $role);
            }
        });
    }

    public function isRequestee(): bool
    {
        return $this->hasRole('requestor')
            || $this->hasRole('student')
            || $this->hasRole('faculty');
    }

    public function isStudent(): bool
    {
        return $this->requestor_type === 'student';
    }

    public function isFaculty(): bool
    {
        return $this->requestor_type === 'faculty';
    }

    public function isStaff(): bool
    {
        return $this->requestor_type === 'staff';
    }

    public function isOutsider(): bool
    {
        return $this->requestor_type === 'outsider';
    }

    public function isIgp(): bool
    {
        return $this->hasRole('igp');
    }

    public function isStudentOrganization(): bool
    {
        return $this->requestor_type === 'student_organization';
    }

    public function getAccountTypeLabelAttribute(): string
    {
        return match ($this->requestor_type) {
            'student' => 'Student Organization',
            'faculty' => 'Faculty',
            'staff' => 'Staff',
            'student_organization' => 'Student Organization',
            'outsider' => 'Outsider',
            default => $this->role_label,
        };
    }

    public function isRequestor(): bool
    {
        return $this->hasRole('requestor');
    }

    public function isCustodian(): bool
    {
        return collect($this->getRoles())->contains(
            fn (string $role): bool => $role === 'custodian' || str_starts_with($role, 'custodian')
        );
    }

    public function isCustodianVenue(): bool
    {
        if ($this->hasRole('custodian-venue')) {
            return true;
        }

        if ($this->hasRole('custodian')) {
            return $this->venues()->exists();
        }

        return false;
    }

    public function isCustodianEquipment(): bool
    {
        if ($this->hasRole('custodian-equipment')) {
            return true;
        }

        if ($this->hasRole('custodian')) {
            return $this->equipmentItems()->exists();
        }

        return false;
    }

    public function isFacilityAdministrator(): bool
    {
        return $this->hasRole('admin') || $this->hasRole('facility_admin') || $this->hasRole('supply_office');
    }

    public function isSupplyOffice(): bool
    {
        return $this->isFacilityAdministrator();
    }

    public function isSystemAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    public function isFinalApprover(): bool
    {
        $finalApproverUsername = trim((string) config('pitfr.final_approver_username'));

        return $this->isSystemAdmin()
            && $finalApproverUsername !== ''
            && strcasecmp(trim((string) $this->username), $finalApproverUsername) === 0;
    }

    public function isAdminRole(): bool
    {
        return $this->isFacilityAdministrator();
    }

    public function isAdmin(): bool
    {
        return $this->isFacilityAdministrator();
    }

    public function getStudentProgramLabelAttribute(): ?string
    {
        return $this->academicProgram?->name ?? $this->program ?? $this->course ?? null;
    }

    public function getStudentYearLevelLabelAttribute(): ?string
    {
        return $this->year_level ?? $this->yearLevel ?? null;
    }

    public function getProfileOrganizationLabelAttribute(): string
    {
        return $this->office_or_organization ?: 'Outsider';
    }

    /**
     * Determine custodian type based ONLY on role, not on resource assignment.
     * 
     * custodian-venue → 'venue' (Venue Custodian)
     * custodian-equipment → 'equipment' (Equipment Custodian)
     * custodian → null (generic/legacy; no specific type)
     * 
     * @return string|null 'venue', 'equipment', or null
     */
    public function custodianType(): ?string
    {
        if ($this->hasRole('custodian-venue')) {
            return 'venue';
        }

        if ($this->hasRole('custodian-equipment')) {
            return 'equipment';
        }

        // For generic 'custodian' role with no specific suffix, return null
        // Do NOT infer type from resource assignment
        return null;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return array_values(array_unique(array_filter(
            array_merge([$this->role], $this->additional_roles ?? []),
            static fn ($role): bool => is_string($role) && $role !== '',
        )));
    }

    public function getRoleLabelAttribute(): string
    {
        return match($this->role) {
            'requestor'           => 'Requestor',
            'student'             => 'Student',
            'faculty'             => 'Faculty',
            'outsider'            => 'Outsider',
            'custodian'           => 'Custodian',
            'custodian-venue'     => 'Facility Custodian',
            'custodian-equipment' => 'Equipment Custodian',
            'facility_admin',
            'admin',
            'supply_office'       => 'Supply Office',
            'igp'                 => 'IGP',
            default               => 'User',
        };
    }

    public function facilityRequests()
    {
        return $this->hasMany(FacilityRequest::class, 'requested_by_id');
    }

    public function organizationMemberships()
    {
        return $this->hasMany(StudentOrganizationMember::class);
    }

    /**
     * Organizations this user may submit reservations for. FIX-02-DEC: the representative
     * authorization must be active, unrevoked and unexpired; a plain membership or an
     * adviser link gives no reservation privilege.
     */
    public function studentOrganizations()
    {
        $relation = $this->belongsToMany(StudentOrganization::class, 'student_organization_members')
            ->wherePivot('is_active', true)
            ->wherePivot('can_submit_requests', true)
            ->where('student_organizations.is_active', true)
            ->withPivot('is_active', 'membership_role', 'can_submit_requests')
            ->withTimestamps();
        if (\App\Support\OrganizationAffiliation::authorizationColumns()) {
            $relation->whereNull('student_organization_members.revoked_at')
                ->where(fn ($query) => $query->whereNull('student_organization_members.authorized_until')
                    ->orWhereDate('student_organization_members.authorized_until', '>=', now()->toDateString()));
        }

        return $relation;
    }

    /** FIX-02-DEC: the institutionally designated organization authority. */
    public function canAuthorizeOrganizations(): bool
    {
        return \App\Support\OrganizationAffiliation::canAuthorize($this);
    }

    public function college()
    {
        return $this->belongsTo(College::class);
    }

    public function departmentRecord()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function academicProgram()
    {
        return $this->belongsTo(AcademicProgram::class);
    }

    public function venues()
    {
        return $this->hasMany(Venue::class, 'custodian_id');
    }

    public function equipmentItems()
    {
        return $this->hasMany(Equipment::class, 'custodian_id');
    }

    public function assignedCustodianResourceLabel(): string
    {
        if ($this->isCustodianVenue()) {
            $names = $this->venues->pluck('name')->filter()->unique();
            return $names->isEmpty() ? 'None' : $names->join(', ');
        }

        if ($this->isCustodianEquipment()) {
            $names = $this->equipmentItems->pluck('name')->filter()->unique();
            return $names->isEmpty() ? 'None' : $names->join(', ');
        }

        return '';
    }

    public function getDashboardRoute()
    {
        if ($this->isAdmin()) {
            return route('supply-office.index');
        }

        if ($this->isIgp()) {
            return route('igp.index');
        }

        if ($this->isCustodian()) {
            return route('custodian.index');
        }

        return route('requestor.index');
    }
}