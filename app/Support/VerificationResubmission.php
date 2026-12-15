<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * DEC15-005: the secure, single-use, expiring link an unverified applicant uses to send
 * replacement documents without signing in. Only a SHA-256 hash of the token is stored;
 * issuing a new link replaces the old one, and a successful upload clears it.
 */
class VerificationResubmission
{
    public const LIFETIME_HOURS = 72;

    /** Statuses whose applicant may upload replacement documents through the link. */
    public const OPEN_STATUSES = ['documents_requested', 'rejected', 'unverified'];

    public static function enabled(): bool
    {
        return app()->bound('pitfr.resubmission_columns')
            ? app('pitfr.resubmission_columns')
            : tap(User::verificationEnabled() && Schema::hasColumn('users', 'verification_resubmit_token') && Schema::hasTable('account_verification_documents'),
                fn (bool $on) => app()->instance('pitfr.resubmission_columns', $on));
    }

    /** Creates a new link for the applicant (replacing any earlier one) and returns its URL. */
    public static function issue(User $user): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $token = Str::random(64);
        $user->forceFill([
            'verification_resubmit_token' => self::hash($token),
            'verification_resubmit_expires_at' => now()->addHours(self::LIFETIME_HOURS),
        ])->save();

        return route('verification.resubmit', $token);
    }

    /** The applicant the token belongs to, only while the link is valid and unused. */
    public static function find(?string $token, bool $lock = false): ?User
    {
        if (! self::enabled() || ! is_string($token) || strlen($token) !== 64 || ! ctype_alnum($token)) {
            return null;
        }

        $query = User::query()->where('verification_resubmit_token', self::hash($token));
        if ($lock) {
            $query->lockForUpdate();
        }
        $user = $query->first();

        if (! $user
            || $user->role !== 'requestor'
            || $user->is_active === false
            || ! in_array($user->verification_status, self::OPEN_STATUSES, true)
            || ! $user->verification_resubmit_expires_at
            || $user->verification_resubmit_expires_at->isPast()
            || ! hash_equals((string) $user->verification_resubmit_token, self::hash($token))) {
            return null;
        }

        return $user;
    }

    /** The columns that invalidate the link (used once). */
    public static function clearedColumns(): array
    {
        return self::enabled()
            ? ['verification_resubmit_token' => null, 'verification_resubmit_expires_at' => null]
            : [];
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
