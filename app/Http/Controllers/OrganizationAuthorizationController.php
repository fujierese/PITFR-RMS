<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use App\Support\OrganizationAffiliation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * FIX-02-DEC: Organization Authorization.
 *  - Students request authorization to represent an organization (at sign-up or later from
 *    their profile) and can withdraw a pending request.
 *  - The institutionally designated authority (not the Supply Office by default) authorizes,
 *    denies and revokes. Nobody decides their own authorization.
 */
class OrganizationAuthorizationController extends Controller
{
    private function authority(): User
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless(OrganizationAffiliation::enabled() && OrganizationAffiliation::canAuthorize($user), 403);

        return $user;
    }

    public function index()
    {
        $this->authority();

        $pending = User::query()->where('org_affiliation_status', 'pending')->orderBy('updated_at')->get();
        $memberships = StudentOrganizationMember::query()
            ->with(['user:id,name,username,requestor_type,verification_status', 'organization:id,name'])
            ->where('can_submit_requests', true)
            ->where('is_active', true)
            ->orderBy('student_organization_id')
            ->get()
            ->filter(fn (StudentOrganizationMember $m) => $m->user && $m->user->role !== null);
        $history = AuditLog::query()
            ->with(['actor:id,name', 'targetUser:id,name'])
            ->whereIn('action', ['org_authorization_granted', 'org_authorization_denied', 'org_authorization_revoked', 'org_authorization_requested', 'org_authorization_withdrawn'])
            ->latest('id')->limit(30)->get();

        return view('organization-authorizations.index', compact('pending', 'memberships', 'history'));
    }

    /** The evidence, streamed privately to the authority; every view is logged. */
    public function document(User $user)
    {
        $authority = $this->authority();
        abort_unless($user->org_affiliation_file && Storage::disk('local')->exists($user->org_affiliation_file), 404);
        AuditLog::create([
            'actor_id' => $authority->id,
            'target_user_id' => $user->id,
            'action' => 'org_affiliation_document_viewed',
            'details' => 'Viewed the organization authorization evidence.',
            'old_values' => [],
            'new_values' => [],
        ]);

        return Storage::disk('local')->response($user->org_affiliation_file, null, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function decide(Request $request, User $user)
    {
        $authority = $this->authority();
        $data = $request->validate([
            'decision' => ['required', 'in:authorize,deny'],
            'valid_until' => ['required_if:decision,authorize', 'nullable', 'date', 'after_or_equal:today', 'before:' . now()->addYears(2)->toDateString()],
            'reason' => ['required_if:decision,deny', 'nullable', 'string', 'max:500'],
        ], [
            'reason.required_if' => 'Give the reason so the student knows what to fix.',
            'valid_until.required_if' => 'Set until when the authorization is valid.',
            'valid_until.after_or_equal' => 'The authorization must be valid until today or later.',
            'valid_until.before' => 'An authorization can be valid for at most two years.',
        ]);
        OrganizationAffiliation::decide(
            $user,
            $authority,
            $data['decision'] === 'authorize',
            $data['reason'] ?? null,
            $data['decision'] === 'authorize' ? Carbon::parse($data['valid_until'], config('app.timezone')) : null,
        );

        return back()->with('success', $data['decision'] === 'authorize'
            ? "{$user->name} is authorized to represent the organization."
            : "{$user->name}'s organization authorization was not approved.");
    }

    public function revoke(Request $request, StudentOrganizationMember $membership)
    {
        $authority = $this->authority();
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], [
            'reason.required' => 'Give the reason for revoking the authorization.',
        ]);
        OrganizationAffiliation::revoke($membership, $authority, $data['reason']);

        return back()->with('success', 'The organization authorization was revoked.');
    }

    /** A student requests authorization later, from their profile (no new account). */
    public function requestAffiliation(Request $request)
    {
        abort_unless(OrganizationAffiliation::enabled(), 404);
        /** @var User $user */
        $user = Auth::user();
        abort_unless(OrganizationAffiliation::isStudentApplicant($user), 403);
        if ($user->org_affiliation_status === 'pending') {
            return back()->with('info', 'Your organization authorization request is already waiting for review.');
        }
        $request->validate(OrganizationAffiliation::rules(), OrganizationAffiliation::messages());
        $organizationId = (int) $request->input('student_organization_id');
        if ($user->studentOrganizations()->where('student_organizations.id', $organizationId)->exists()) {
            return back()->withErrors(['student_organization_id' => 'You are already authorized to represent this organization.'])->withInput();
        }

        $columns = OrganizationAffiliation::storeClaim($request);
        try {
            DB::transaction(function () use ($user, $columns): void {
                $old = $user->org_affiliation_file;
                $user->forceFill($columns)->save();
                if ($old) {
                    Storage::disk('local')->delete($old);
                }
                AuditLog::create([
                    'actor_id' => $user->id,
                    'target_user_id' => $user->id,
                    'action' => 'org_authorization_requested',
                    'details' => 'Requested authorization as ' . $columns['org_affiliation_position'] . ' of '
                        . (StudentOrganization::query()->whereKey($columns['claimed_student_organization_id'])->value('name') ?? 'an organization') . '.',
                    'old_values' => [],
                    'new_values' => ['org_affiliation_status' => 'pending'],
                ]);
            });
        } catch (\Throwable $exception) {
            if ($columns['org_affiliation_file']) {
                Storage::disk('local')->delete($columns['org_affiliation_file']);
            }
            throw $exception;
        }

        return back()->with('success', 'Your organization authorization request was sent. You can submit organization reservations once it is authorized.');
    }

    public function withdraw()
    {
        abort_unless(OrganizationAffiliation::enabled(), 404);
        /** @var User $user */
        $user = Auth::user();
        if ($user->org_affiliation_status !== 'pending') {
            return back();
        }
        $file = $user->org_affiliation_file;
        $user->forceFill(OrganizationAffiliation::notApplicableColumns() + ['org_affiliation_note' => null])->save();
        if ($file) {
            Storage::disk('local')->delete($file);
        }
        AuditLog::create([
            'actor_id' => $user->id,
            'target_user_id' => $user->id,
            'action' => 'org_authorization_withdrawn',
            'details' => 'Withdrew the organization authorization request.',
            'old_values' => ['org_affiliation_status' => 'pending'],
            'new_values' => ['org_affiliation_status' => 'not_applicable'],
        ]);

        return back()->with('success', 'Your organization authorization request was withdrawn.');
    }
}
