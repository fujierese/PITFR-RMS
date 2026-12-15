<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Organization Authorization (FIX-07, finalized in FIX-02-DEC), kept separate from
 * Account Verification:
 *   Account Verification       - Supply Office: PIT identity and affiliation.
 *   Organization Authorization - the institutionally designated authority: whether the
 *                                student may act for a student organization.
 * Statuses: Not Applicable, Pending Verification, Authorized, Not Authorized, Expired.
 * Only an authorized, unexpired, unrevoked membership lets a verified student submit
 * reservations for that organization (enforced in User::studentOrganizations()).
 */
class OrganizationAffiliation
{
    public const DOCUMENT_TYPES = [
        'officer_roster' => 'Official officer roster authenticated by the PIT office',
        'adviser_certification' => 'Student Organization Adviser certification or endorsement',
        'appointment_certification' => 'Official appointment or election certification',
    ];

    public const POSITIONS = [
        'President', 'Vice President', 'Secretary', 'Treasurer', 'Auditor',
        'Public Information Officer', 'Business Manager', 'Authorized Representative',
    ];

    public const STATUS_LABELS = [
        'not_applicable' => 'Not Applicable',
        'pending' => 'Pending Verification',
        'authorized' => 'Authorized',
        'not_authorized' => 'Not Authorized',
        'expired' => 'Expired',
    ];

    public const STATUS_TONES = [
        'not_applicable' => 'bg-slate-100 text-slate-700 ring-slate-200',
        'pending' => 'bg-amber-100 text-amber-900 ring-amber-200',
        'authorized' => 'bg-emerald-100 text-emerald-800 ring-emerald-200',
        'not_authorized' => 'bg-rose-100 text-rose-800 ring-rose-200',
        'expired' => 'bg-slate-200 text-slate-800 ring-slate-300',
    ];

    public const NO_AFFILIATION_MESSAGE = 'You can still create your PITFR-RMS account. However, submitting reservations on behalf of a student organization requires verified organization authorization. You may request organization affiliation later through your account profile.';

    public const YES_AFFILIATION_MESSAGE = 'Submitting organization details does not automatically grant reservation privileges. The designated organization authority must first authorize you as a representative of the organization.';

    public static function enabled(): bool
    {
        $key = 'pitfr.org_affiliation_columns';
        if (! app()->bound($key)) {
            app()->instance($key, Schema::hasColumn('users', 'org_affiliation_status'));
        }

        return app($key);
    }

    /** Validity / revocation columns on memberships (FIX-02-DEC migration). */
    public static function authorizationColumns(): bool
    {
        $key = 'pitfr.org_authorization_columns';
        if (! app()->bound($key)) {
            app()->instance($key, Schema::hasColumn('student_organization_members', 'authorized_until'));
        }

        return app($key);
    }

    /** Institution policy: is proof of the position required with the request? */
    public static function evidenceRequired(): bool
    {
        return (bool) config('pitfr.org_authorization_evidence_required', true);
    }

    /** The designated authority: an account flagged by the System Administrator (never the Supply Office). */
    public static function canAuthorize(?User $actor): bool
    {
        if (! $actor || $actor->is_active === false) {
            return false;
        }

        // DEC16-01: the Supply Office (Staff, Facility Administrator and the PIT Supply Office
        // Admin) has no access to Organization Authorizations, even when flagged. Only the
        // designated organization authority accounts keep it; the records stay untouched.
        if ($actor->isSupplyOffice()) {
            return false;
        }

        return (bool) ($actor->org_authority ?? false);
    }

    /** Rules for the organization and position (and evidence per policy). */
    public static function rules(): array
    {
        $evidence = self::evidenceRequired() ? 'required' : 'nullable';

        return [
            'student_organization_id' => ['required', 'integer', Rule::exists('student_organizations', 'id')->where('is_active', true)],
            'org_position' => ['required', 'string', Rule::in(self::POSITIONS)],
            'org_affiliation_document' => [$evidence, 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'org_affiliation_document_type' => [Rule::requiredIf(fn (): bool => self::evidenceRequired() || request()->hasFile('org_affiliation_document')), 'nullable', Rule::in(array_keys(self::DOCUMENT_TYPES))],
            'org_affiliation_academic_year' => [Rule::requiredIf(fn (): bool => self::evidenceRequired() || request()->hasFile('org_affiliation_document')), 'nullable', Rule::in(AccountVerificationDocuments::academicYears())],
        ];
    }

    public static function messages(): array
    {
        return [
            'student_organization_id.required' => 'Please select your Student Organization.',
            'student_organization_id.exists' => 'Choose one of the listed student organizations.',
            'org_position.required' => 'Choose your position in the organization.',
            'org_position.in' => 'Choose one of the listed positions.',
            'org_affiliation_document_type.required' => 'Choose the document that proves your organization position.',
            'org_affiliation_document.required' => 'Upload proof of your organization position. Your COR does not show it.',
            'org_affiliation_document.mimes' => 'The organization document must be a JPG, PNG or PDF file.',
            'org_affiliation_document.max' => 'The organization document must be 5 MB or smaller.',
            'org_affiliation_academic_year.required' => 'Choose the academic year on the document.',
            'org_affiliation_academic_year.in' => 'The document must be for the current academic year.',
        ];
    }

    /** @return array<string, mixed> user columns for a submitted authorization request (file stored privately). */
    public static function storeClaim(Request $request): array
    {
        $file = $request->file('org_affiliation_document');

        return [
            'org_affiliation_status' => 'pending',
            'claimed_student_organization_id' => (int) $request->input('student_organization_id'),
            'org_affiliation_position' => (string) $request->input('org_position'),
            'org_affiliation_document_type' => $file ? $request->input('org_affiliation_document_type') : null,
            'org_affiliation_file' => $file
                ? $file->storeAs('verification-ids', Str::uuid() . '.' . strtolower($file->getClientOriginalExtension() ?: $file->extension()), 'local')
                : null,
            'org_affiliation_academic_year' => $file ? $request->input('org_affiliation_academic_year') : null,
            'org_affiliation_note' => null,
            'org_affiliation_reviewed_by_id' => null,
            'org_affiliation_reviewed_at' => null,
        ];
    }

    /** @return array<string, mixed> user columns when the student is not a representative. */
    public static function notApplicableColumns(): array
    {
        return [
            'org_affiliation_status' => 'not_applicable',
            'claimed_student_organization_id' => null,
            'org_affiliation_position' => null,
            'org_affiliation_document_type' => null,
            'org_affiliation_file' => null,
            'org_affiliation_academic_year' => null,
        ];
    }

    public static function organizationName(User $user): ?string
    {
        return $user->claimed_student_organization_id
            ? StudentOrganization::query()->whereKey($user->claimed_student_organization_id)->value('name')
            : null;
    }

    /** A membership's authorization: authorized | expired | not_authorized (revoked) | not_applicable (plain member). */
    public static function membershipStatus(StudentOrganizationMember $membership, ?Carbon $today = null): string
    {
        if (self::authorizationColumns() && $membership->revoked_at) {
            return 'not_authorized';
        }
        if (! $membership->is_active || ! $membership->can_submit_requests) {
            return 'not_applicable';
        }
        if (self::authorizationColumns() && $membership->authorized_until
            && Carbon::parse($membership->authorized_until)->endOfDay()->lt($today ?? now())) {
            return 'expired';
        }

        return 'authorized';
    }

    /** The student's overall Organization Authorization status. */
    public static function status(User $user): string
    {
        $stored = $user->org_affiliation_status ?? null;
        if ($stored === 'pending') {
            return 'pending';
        }
        $memberships = $user->organizationMemberships()->get();
        $statuses = $memberships->map(fn (StudentOrganizationMember $m) => self::membershipStatus($m));
        if ($statuses->contains('authorized')) {
            return 'authorized';
        }
        if ($statuses->contains('expired')) {
            return 'expired';
        }
        if (in_array($stored, ['not_authorized', 'rejected'], true) || $statuses->contains('not_authorized')) {
            return 'not_authorized';
        }

        return 'not_applicable';
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    /** Default end of an authorization: the end of the academic year on the evidence (July 31), else one year. */
    public static function defaultValidUntil(?string $academicYear, ?Carbon $today = null): Carbon
    {
        $today ??= now();
        if ($academicYear && preg_match('/^(\d{4})-(\d{4})$/', $academicYear, $m)) {
            return Carbon::create((int) $m[2], 7, 31, 0, 0, 0, config('app.timezone'));
        }
        $start = $today->month >= 8 ? $today->year : $today->year - 1;

        return Carbon::create($start + 1, 7, 31, 0, 0, 0, config('app.timezone'));
    }

    /** May this person ask for organization authorization (a student, verified or awaiting verification as a student)? */
    public static function isStudentApplicant(User $user): bool
    {
        return $user->role === 'requestor'
            && ($user->isStudent() || ($user->claimed_requestor_type ?? null) === 'student');
    }

    /** The designated authority's decision on a pending request. */
    public static function decide(User $user, User $authority, bool $approve, ?string $reason, ?Carbon $validUntil = null): void
    {
        if (! self::canAuthorize($authority)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only the designated organization authority can decide organization authorizations.');
        }
        if ((int) $authority->id === (int) $user->id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('You cannot decide your own organization authorization.');
        }
        $file = DB::transaction(function () use ($user, $authority, $approve, $reason, $validUntil): ?string {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->org_affiliation_status !== 'pending') {
                throw ValidationException::withMessages(['organization' => 'This organization authorization was already decided.']);
            }
            if (! self::isStudentApplicant($locked) || ! $locked->claimed_student_organization_id) {
                throw ValidationException::withMessages(['organization' => 'Only student accounts can be authorized to represent a student organization.']);
            }
            $file = $locked->org_affiliation_file;
            $organization = self::organizationName($locked) ?? 'the organization';
            $position = $locked->org_affiliation_position ?: ($locked->position ?: 'Authorized Representative');
            $until = $approve ? ($validUntil ?? self::defaultValidUntil($locked->org_affiliation_academic_year)) : null;
            $locked->forceFill([
                'org_affiliation_status' => $approve ? 'authorized' : 'not_authorized',
                'org_affiliation_note' => $approve ? null : Str::limit(trim((string) $reason), 500, ''),
                'org_affiliation_file' => null,
                'org_affiliation_reviewed_by_id' => $authority->id,
                'org_affiliation_reviewed_at' => now(),
            ] + ($approve ? ['position' => $position] : []))->save();
            if ($approve) {
                // A new authorization replaces an outdated one for the same organization.
                $membership = StudentOrganizationMember::firstOrNew(['user_id' => $locked->id, 'student_organization_id' => $locked->claimed_student_organization_id]);
                $membership->forceFill([
                    'membership_role' => $position,
                    'can_submit_requests' => true,
                    'is_active' => true,
                ] + (self::authorizationColumns() ? [
                    'authorized_until' => $until->toDateString(),
                    'authorized_by_id' => $authority->id,
                    'authorized_at' => now(),
                    'revoked_at' => null,
                    'revoked_by_id' => null,
                    'revocation_reason' => null,
                ] : []))->save();
            }
            AuditLog::create([
                'actor_id' => $authority->id,
                'target_user_id' => $locked->id,
                'action' => $approve ? 'org_authorization_granted' : 'org_authorization_denied',
                'details' => ($approve ? 'Authorized as ' : 'Did not authorize as ') . $position . ' of ' . $organization
                    . ($approve ? ' until ' . $until->format('M j, Y') . '.' : ': ' . $locked->org_affiliation_note)
                    . ($file ? ' Evidence deleted.' : ''),
                'old_values' => ['org_affiliation_status' => 'pending'],
                'new_values' => ['org_affiliation_status' => $locked->org_affiliation_status],
            ]);

            return $file;
        });
        if ($file) {
            Storage::disk('local')->delete($file);
        }
    }

    /** The designated authority revokes a representative authorization. */
    public static function revoke(StudentOrganizationMember $membership, User $authority, string $reason): void
    {
        if (! self::canAuthorize($authority)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Only the designated organization authority can revoke organization authorizations.');
        }
        if ((int) $authority->id === (int) $membership->user_id) {
            throw new \Illuminate\Auth\Access\AuthorizationException('You cannot change your own organization authorization.');
        }
        DB::transaction(function () use ($membership, $authority, $reason): void {
            $locked = StudentOrganizationMember::query()->lockForUpdate()->findOrFail($membership->id);
            $locked->forceFill(['can_submit_requests' => false] + (self::authorizationColumns() ? [
                'revoked_at' => now(),
                'revoked_by_id' => $authority->id,
                'revocation_reason' => Str::limit(trim($reason), 500, ''),
            ] : []))->save();
            $student = User::query()->lockForUpdate()->find($locked->user_id);
            if ($student && $student->org_affiliation_status !== 'pending') {
                $student->forceFill(['org_affiliation_status' => 'not_authorized', 'org_affiliation_note' => 'Revoked: ' . Str::limit(trim($reason), 480, '')])->save();
            }
            AuditLog::create([
                'actor_id' => $authority->id,
                'target_user_id' => $locked->user_id,
                'action' => 'org_authorization_revoked',
                'details' => 'Revoked the authorization to represent ' . (StudentOrganization::query()->whereKey($locked->student_organization_id)->value('name') ?? 'the organization') . ': ' . trim($reason),
                'old_values' => ['can_submit_requests' => true],
                'new_values' => ['can_submit_requests' => false],
            ]);
        });
    }
}
