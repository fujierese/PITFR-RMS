<?php

namespace App\Http\Controllers;

use App\Models\AccountVerificationDocument;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountVerificationResubmitted;
use App\Support\AccountVerificationDocuments as Documents;
use App\Support\VerificationResubmission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * DEC15-005: Secure Document Resubmission. Reached only through the emailed single-use link;
 * it never signs the applicant in and shows nothing but the applicant's own request.
 */
class VerificationResubmissionController extends Controller
{
    public function show(string $token)
    {
        $user = VerificationResubmission::find($token);
        if (! $user) {
            return $this->unavailable();
        }

        return $this->secure(response()->view('auth.verification-resubmit', [
            'token' => $token,
            'applicantName' => $user->name,
            'reason' => $user->verification_note,
            'status' => $user->verification_status,
            'claimedType' => Documents::normalizeType($user->claimed_requestor_type ?? $user->requestor_type),
            'expiresAt' => $user->verification_resubmit_expires_at,
        ]));
    }

    public function store(Request $request, string $token)
    {
        if (! VerificationResubmission::find($token)) {
            return $this->unavailable();
        }

        $request->validate(['requestor_type' => ['required', 'in:' . implode(',', User::CLAIMABLE_REQUESTOR_TYPES)]]);
        $type = Documents::normalizeType($request->input('requestor_type'));
        $request->validate(Documents::rules($type), Documents::messages());

        $documents = Documents::storeFor($request, $type);
        try {
            $user = DB::transaction(function () use ($token, $documents, $type): ?User {
                // Locked and checked again: a link works once, even for two uploads at the same moment.
                $locked = VerificationResubmission::find($token, true);
                if (! $locked) {
                    return null;
                }

                $previousStatus = $locked->verification_status;
                $superseded = 0;
                foreach ([
                    'identity' => [$locked->verification_id_file, $locked->verification_id_type, null],
                    'affiliation' => Documents::enabled()
                        ? [$locked->verification_affiliation_file, $locked->verification_affiliation_type, $locked->verification_document_period]
                        : [null, null, null],
                ] as $kind => [$path, $documentType, $period]) {
                    if (! $path) {
                        continue;
                    }
                    // The earlier upload is kept (not deleted) and marked as superseded.
                    AccountVerificationDocument::create([
                        'user_id' => $locked->id,
                        'kind' => $kind,
                        'document_type' => $documentType,
                        'file_path' => $path,
                        'document_period' => $period,
                        'status' => 'superseded',
                        'submitted_at' => $locked->verification_submitted_at,
                        'superseded_at' => now(),
                    ]);
                    $superseded++;
                }

                $reason = $locked->verification_note;
                // Back to Pending Verification; only the Supply Office can verify the account.
                $locked->forceFill($documents['columns'] + VerificationResubmission::clearedColumns())->save();

                AuditLog::create([
                    'actor_id' => $locked->id,
                    'target_user_id' => $locked->id,
                    'action' => 'verification_documents_resubmitted',
                    'details' => 'Submitted replacement documents through the secure resubmission link (' . $type . ').'
                        . ($reason ? ' Requested: ' . $reason : '')
                        . ($superseded ? ' ' . $superseded . ' earlier ' . ($superseded === 1 ? 'document' : 'documents') . ' kept as superseded.' : ''),
                    'old_values' => ['verification_status' => $previousStatus],
                    'new_values' => ['verification_status' => 'pending'],
                ]);

                return $locked;
            });
        } catch (\Throwable $exception) {
            Documents::deleteFiles($documents['files']);
            throw $exception;
        }

        if (! $user) {
            Documents::deleteFiles($documents['files']);

            return $this->unavailable();
        }

        try {
            $user->notify(new AccountVerificationResubmitted());
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $this->secure(response()->view('auth.verification-resubmit-done', ['applicantName' => $user->name]));
    }

    /** Expired, used, replaced or unknown link: the same answer, so nothing is revealed. */
    private function unavailable(): Response
    {
        return $this->secure(response()->view('auth.verification-resubmit-unavailable', [], 410));
    }

    private function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
