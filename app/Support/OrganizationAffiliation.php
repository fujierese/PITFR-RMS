<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * FIX-07: student organization position / representative verification, separate from
 * identity and enrolment verification. A student who claims an officer position must
 * submit proof naming the student, the organization, the position and the academic year.
 * Only an approved affiliation creates the organization membership that lets the student
 * submit requests for the organization.
 */
class OrganizationAffiliation
{
    public const DOCUMENT_TYPES = [
        'officer_roster' => 'Official officer roster authenticated by the PIT office',
        'adviser_certification' => 'Student Organization Adviser certification or endorsement',
        'appointment_certification' => 'Official appointment or election certification',
    ];

    public const STATUS_LABELS = [
        'pending' => 'Waiting for Supply Office review',
        'verified' => 'Organization position verified',
        'rejected' => 'Organization position not verified',
    ];

    public static function enabled(): bool
    {
        $key = 'pitfr.org_affiliation_columns';
        if (! app()->bound($key)) {
            app()->instance($key, Schema::hasColumn('users', 'org_affiliation_status'));
        }

        return app($key);
    }

    /** A student claims an officer/representative position: organization + a position other than "Member". */
    public static function claimsPosition(?string $organizationId, ?string $position): bool
    {
        $position = trim((string) $position);

        return (int) $organizationId > 0 && $position !== '' && ! in_array(mb_strtolower($position), ['member', 'student', 'none', 'n/a'], true);
    }

    public static function rules(): array
    {
        return [
            'org_affiliation_document_type' => ['required', Rule::in(array_keys(self::DOCUMENT_TYPES))],
            'org_affiliation_document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'org_affiliation_academic_year' => ['required', Rule::in(AccountVerificationDocuments::academicYears())],
        ];
    }

    public static function messages(): array
    {
        return [
            'org_affiliation_document_type.required' => 'Choose the document that proves your organization position.',
            'org_affiliation_document.required' => 'Upload proof of your organization position. Your COR does not show it.',
            'org_affiliation_document.mimes' => 'The organization document must be a JPG, PNG or PDF file.',
            'org_affiliation_document.max' => 'The organization document must be 5 MB or smaller.',
            'org_affiliation_academic_year.required' => 'Choose the academic year on the document.',
            'org_affiliation_academic_year.in' => 'The document must be for the current academic year.',
        ];
    }

    /** @return array<string, mixed> user columns for a submitted claim (file stored privately). */
    public static function storeClaim(Request $request): array
    {
        $file = $request->file('org_affiliation_document');

        return [
            'org_affiliation_status' => 'pending',
            'org_affiliation_document_type' => $request->input('org_affiliation_document_type'),
            'org_affiliation_file' => $file->storeAs('verification-ids', Str::uuid() . '.' . strtolower($file->getClientOriginalExtension() ?: $file->extension()), 'local'),
            'org_affiliation_academic_year' => $request->input('org_affiliation_academic_year'),
            'org_affiliation_note' => null,
            'org_affiliation_reviewed_by_id' => null,
            'org_affiliation_reviewed_at' => null,
        ];
    }

    public static function organizationName(User $user): ?string
    {
        return $user->claimed_student_organization_id
            ? StudentOrganization::query()->whereKey($user->claimed_student_organization_id)->value('name')
            : null;
    }

    /** Supply Office decision on the organization position (separate from the identity decision). */
    public static function decide(User $user, User $reviewer, bool $approve, ?string $reason): void
    {
        $file = DB::transaction(function () use ($user, $reviewer, $approve, $reason): ?string {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->org_affiliation_status !== 'pending') {
                throw ValidationException::withMessages(['organization' => 'This organization position was already reviewed.']);
            }
            $file = $locked->org_affiliation_file;
            $organization = self::organizationName($locked) ?? 'the organization';
            $locked->forceFill([
                'org_affiliation_status' => $approve ? 'verified' : 'rejected',
                'org_affiliation_note' => $approve ? null : Str::limit(trim((string) $reason), 500, ''),
                'org_affiliation_file' => null,
                'org_affiliation_reviewed_by_id' => $reviewer->id,
                'org_affiliation_reviewed_at' => now(),
            ])->save();
            if ($approve && $locked->claimed_student_organization_id) {
                StudentOrganizationMember::updateOrCreate(
                    ['user_id' => $locked->id, 'student_organization_id' => $locked->claimed_student_organization_id],
                    ['membership_role' => trim((string) $locked->position) ?: 'Officer', 'can_submit_requests' => true, 'is_active' => true],
                );
            }
            AuditLog::create([
                'actor_id' => $reviewer->id,
                'target_user_id' => $locked->id,
                'action' => $approve ? 'org_affiliation_verified' : 'org_affiliation_rejected',
                'details' => ($approve ? 'Verified ' : 'Did not verify ') . ($locked->position ?: 'officer') . ' of ' . $organization
                    . ' (' . (self::DOCUMENT_TYPES[$locked->org_affiliation_document_type] ?? 'document') . ', AY ' . $locked->org_affiliation_academic_year . ')'
                    . ($approve ? '.' : ': ' . $locked->org_affiliation_note) . ' Document deleted.',
                'old_values' => ['org_affiliation_status' => 'pending'],
                'new_values' => ['org_affiliation_status' => $locked->org_affiliation_status],
            ]);

            return $file;
        });
        if ($file) {
            Storage::disk('local')->delete($file);
        }
    }
}
