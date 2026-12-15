<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AccountVerificationDocuments as Documents;
use App\Support\VerificationResubmission as Resubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Identity and Affiliation Verification (combined review). The Supply Office sees the ID
 * and the COR / proof of affiliation together and makes ONE decision:
 *   Approve Account                — identity and affiliation verified, category applied
 *   Request Another Document       — Additional Document Required; a secure single-use link
 *                                    lets the applicant upload a replacement (DEC15-005)
 *   Reject Application             — reason required
 * The files are deleted after approval or rejection; replaced files are kept as superseded.
 * The types, period, result, reviewer and time are kept in the account and the audit log.
 */
class AccountVerificationController extends Controller
{
    public const DECISION_ACTIONS = [
        'user_verified' => 'Approved',
        'user_verification_documents_requested' => 'Another document requested',
        'user_verification_rejected' => 'Rejected',
    ];

    public function index()
    {
        abort_unless(User::verificationEnabled(), 404);

        // DEC15-001: an account appears here only after its email address is verified.
        $pending = User::query()
            ->emailConfirmed()
            ->where('verification_status', 'pending')
            ->when(Resubmission::enabled(), fn ($query) => $query->with(['verificationDocuments' => fn ($documents) => $documents->latest('superseded_at')]))
            ->orderBy('verification_submitted_at')
            ->get();

        $awaitingRequestor = User::query()
            ->emailConfirmed()
            ->where('verification_status', 'documents_requested')
            ->latest('verified_at')
            ->limit(50)
            ->get();

        $history = AuditLog::query()
            ->with(['actor:id,name', 'targetUser:id,name,username'])
            ->whereIn('action', array_keys(self::DECISION_ACTIONS))
            ->latest('id')
            ->limit(30)
            ->get();

        // FIX-02-DEC: organization authorization is decided by the designated authority, not here.
        $organizationPendingCount = \App\Support\OrganizationAffiliation::enabled()
            ? User::query()->where('org_affiliation_status', 'pending')->count()
            : 0;

        return view('supply-office.verifications', compact('pending', 'awaitingRequestor', 'history', 'organizationPendingCount'));
    }

    /** Streams the private ID to the Supply Office; every view is logged. */
    public function file(User $user)
    {
        abort_if($user->isAwaitingEmailVerification(), 404);

        return $this->stream($user, 'verification_id_file', 'verification_id_viewed', 'Viewed the uploaded ID for account verification.');
    }

    /** Streams the private COR / proof of affiliation; every view is logged. */
    public function affiliationFile(User $user)
    {
        abort_unless(Documents::enabled(), 404);
        abort_if($user->isAwaitingEmailVerification(), 404);

        return $this->stream($user, 'verification_affiliation_file', 'verification_affiliation_viewed', 'Viewed the uploaded affiliation document for account verification.');
    }

    /** DEC15-005: an earlier (superseded) upload of the applicant; every view is logged. */
    public function previousFile(User $user, \App\Models\AccountVerificationDocument $document)
    {
        abort_unless(Resubmission::enabled() && $document->user_id === $user->id, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        AuditLog::create([
            'actor_id' => Auth::user()->id,
            'target_user_id' => $user->id,
            'action' => 'verification_superseded_document_viewed',
            'details' => 'Viewed a superseded ' . $document->kind . ' document for account verification.',
            'old_values' => [],
            'new_values' => [],
        ]);

        return Storage::disk('local')->response($document->file_path, null, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    private function stream(User $user, string $column, string $action, string $details)
    {
        abort_unless(User::verificationEnabled() && $user->{$column}, 404);
        abort_unless(Storage::disk('local')->exists($user->{$column}), 404);

        AuditLog::create([
            'actor_id' => Auth::user()->id,
            'target_user_id' => $user->id,
            'action' => $action,
            'details' => $details,
            'old_values' => [],
            'new_values' => [],
        ]);

        return Storage::disk('local')->response($user->{$column}, null, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function decide(Request $request, User $user)
    {
        abort_unless(User::verificationEnabled(), 404);
        // DEC15-001: no decision before the email address is verified.
        abort_if($user->isAwaitingEmailVerification(), 404);

        $data = $request->validate([
            'decision' => ['required', 'in:approve,request_documents,reject'],
            'requestor_type' => ['nullable', 'in:' . implode(',', User::CLAIMABLE_REQUESTOR_TYPES)],
            'reason' => ['required_unless:decision,approve', 'nullable', 'string', 'max:500'],
            'documents_checked' => ['accepted_if:decision,approve'],
        ], [
            'reason.required_unless' => 'Give the reason so the requestor knows what to send or fix.',
            'documents_checked.accepted_if' => 'Confirm that you checked the uploaded documents.',
        ]);

        $actor = Auth::user();
        $outcome = DB::transaction(function () use ($user, $data, $actor): array {
            $locked = User::query()->lockForUpdate()->find($user->id);
            if (! $locked || $locked->verification_status !== 'pending') {
                return ['state' => 'stale'];
            }

            $type = Documents::normalizeType($data['requestor_type'] ?? $locked->claimed_requestor_type ?? $locked->requestor_type);
            if ($data['decision'] === 'approve' && ($problem = $this->approvalProblem($locked, $type))) {
                return ['state' => 'blocked', 'message' => $problem];
            }

            // DEC15-005: after "Request Another Document" the files are kept until the applicant
            // replaces them (then marked superseded); approval and rejection still delete them.
            $keepFiles = $data['decision'] === 'request_documents' && Resubmission::enabled();
            $files = $keepFiles ? [] : [$locked->verification_id_file, Documents::enabled() ? $locked->verification_affiliation_file : null];
            $old = ['requestor_type' => $locked->requestor_type, 'verification_status' => $locked->verification_status];
            $reason = Str::limit(trim((string) ($data['reason'] ?? '')), 500, '');

            $locked->forceFill(match ($data['decision']) {
                'approve' => [
                    // Verified accounts get a position for their requests (sign-up does not ask for one).
                    'position' => trim((string) $locked->position) !== '' ? $locked->position : User::defaultPositionFor($type),
                    'requestor_type' => $type,
                    'verification_status' => 'verified',
                    'verification_note' => null,
                ],
                'request_documents' => ['verification_status' => 'documents_requested', 'verification_note' => $reason],
                default => ['verification_status' => 'rejected', 'verification_note' => $reason],
            });
            $locked->forceFill(['verified_at' => now(), 'verified_by_id' => $actor->id] + Resubmission::clearedColumns());
            if (! $keepFiles) {
                $locked->forceFill(['verification_id_file' => null]);
                if (Documents::enabled()) {
                    $locked->forceFill(['verification_affiliation_file' => null]);
                }
            }
            $locked->save();
            // DEC15-005: a secure single-use link lets the applicant send replacement documents
            // without signing in (unverified accounts cannot sign in).
            $resubmitUrl = $data['decision'] === 'approve' ? null : Resubmission::issue($locked);

            // FIX-07: a verified faculty adviser is linked to the organization they advise.
            // A student's organization POSITION is verified separately (decideOrganization);
            // without that, a chosen organization only records plain membership.
            if ($data['decision'] === 'approve' && \App\Support\OrganizationAffiliation::enabled() && $locked->claimed_student_organization_id) {
                if ($type === 'faculty' && $locked->claimed_faculty_adviser) {
                    \App\Models\StudentOrganizationMember::updateOrCreate(
                        ['user_id' => $locked->id, 'student_organization_id' => $locked->claimed_student_organization_id],
                        ['membership_role' => 'Adviser', 'can_submit_requests' => false, 'is_active' => true],
                    );
                } elseif ($type === 'student' && in_array($locked->org_affiliation_status, [null, 'not_applicable'], true) && $locked->org_affiliation_position === null) {
                    \App\Models\StudentOrganizationMember::firstOrCreate(
                        ['user_id' => $locked->id, 'student_organization_id' => $locked->claimed_student_organization_id],
                        ['membership_role' => 'Member', 'can_submit_requests' => false, 'is_active' => true],
                    );
                }
            }

            // FIX-02-DEC: approved in another category -> no organization representative request.
            if ($data['decision'] === 'approve' && \App\Support\OrganizationAffiliation::enabled() && $type !== 'student'
                && $locked->org_affiliation_status === 'pending') {
                if ($locked->org_affiliation_file) {
                    Storage::disk('local')->delete($locked->org_affiliation_file);
                }
                $locked->forceFill(\App\Support\OrganizationAffiliation::notApplicableColumns())->save();
            }

            $documents = trim(($locked->verificationIdTypeLabel() ?? 'ID')
                . ($locked->verificationAffiliationTypeLabel() ? ' + ' . $locked->verificationAffiliationTypeLabel() : '')
                . ($locked->verification_document_period ? ' (' . $locked->verification_document_period . ')' : ''));
            AuditLog::create([
                'actor_id' => $actor->id,
                'target_user_id' => $locked->id,
                'action' => match ($data['decision']) {
                    'approve' => 'user_verified',
                    'request_documents' => 'user_verification_documents_requested',
                    default => 'user_verification_rejected',
                },
                'details' => match ($data['decision']) {
                    'approve' => 'Identity and affiliation verified: ' . $documents . '; category ' . $locked->requestor_type . '. Documents deleted.',
                    'request_documents' => 'Another document requested: ' . $reason . ' (reviewed ' . $documents . '). ' . ($keepFiles ? 'Documents kept until replaced; secure resubmission link sent.' : 'Documents deleted.'),
                    default => 'Application rejected: ' . $reason . ' (reviewed ' . $documents . '). Documents deleted.',
                },
                'old_values' => $old,
                'new_values' => ['requestor_type' => $locked->requestor_type, 'verification_status' => $locked->verification_status],
            ]);

            return ['state' => 'done', 'files' => $files, 'resubmitUrl' => $resubmitUrl];
        });

        if ($outcome['state'] === 'stale') {
            return back()->with('info', 'This account was already reviewed.');
        }
        if ($outcome['state'] === 'blocked') {
            return back()->withErrors(['decision' => $outcome['message']]);
        }
        Documents::deleteFiles($outcome['files']);

        // DEC15-001 §2: the requestor gets the result by email (standard layout) and in the app.
        try {
            $fresh = $user->fresh();
            $fresh->notify(new \App\Notifications\AccountVerificationDecision(
                $data['decision'],
                trim((string) ($data['reason'] ?? '')) ?: null,
                $fresh->requestor_type,
                $outcome['resubmitUrl'] ?? null,
            ));
        } catch (\Throwable $exception) {
            report($exception);
        }

        return back()->with('success', match ($data['decision']) {
            'approve' => "{$user->name}'s account is approved. The documents were deleted.",
            'request_documents' => "Another document was requested from {$user->name}. The account is now Additional Document Required, and a secure upload link was emailed.",
            default => "{$user->name}'s application was rejected.",
        });
    }

    /**
     * Faculty and Staff need the matching ID and a proof of current affiliation; a PIT ID alone
     * is not enough. DEC15-001: students give their PIT Student ID only (no COR).
     */
    private function approvalProblem(User $account, string $type): ?string
    {
        if (! $account->verification_id_file) {
            return 'There is no ID to review. Request the documents again.';
        }
        if (! Documents::needsAffiliationDocument($type)) {
            return null;
        }
        if (! Documents::enabled() || ! $account->verification_affiliation_file) {
            return 'A PIT ID alone does not prove current affiliation. Request the proof of current affiliation.';
        }
        if ($account->verification_affiliation_type === 'cor') {
            return 'The affiliation document does not match a ' . ucfirst($type) . ' account. Choose the matching category or request the right document.';
        }

        return null;
    }

    /** Requestor uploads (or re-uploads) the documents from Account Settings. */
    public function submit(Request $request)
    {
        abort_unless(User::verificationEnabled(), 404);

        /** @var User $user */
        $user = Auth::user();
        abort_unless($user->role === 'requestor', 403);
        if (in_array($user->verification_status, ['verified', 'pending'], true)) {
            return back()->with('info', $user->verification_status === 'verified'
                ? 'Your account is already verified.'
                : 'Your documents are already waiting for review.');
        }

        $request->validate(['requestor_type' => ['required', 'in:' . implode(',', User::CLAIMABLE_REQUESTOR_TYPES)]]);
        $type = Documents::normalizeType($request->input('requestor_type'));
        $request->validate(Documents::rules($type), Documents::messages());

        $documents = Documents::storeFor($request, $type);
        try {
            $user->forceFill($documents['columns'])->save();
        } catch (\Throwable $exception) {
            Documents::deleteFiles($documents['files']);
            throw $exception;
        }

        AuditLog::create([
            'actor_id' => $user->id,
            'target_user_id' => $user->id,
            'action' => 'verification_documents_submitted',
            'details' => 'Submitted identity and affiliation documents for review (' . $type . ').',
            'old_values' => [],
            'new_values' => ['verification_status' => 'pending'],
        ]);

        return back()->with('success', 'Your documents were sent to the Supply Office for review.');
    }
}
