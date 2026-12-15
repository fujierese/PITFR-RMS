<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * DEC15-001 §2: the requestor is told the Account Verification result by email (standard
 * PITFR mail layout) and in the app. Sent after the Supply Office decision is saved.
 */
class AccountVerificationDecision extends Notification implements \Illuminate\Contracts\Queue\ShouldQueueAfterCommit
{
    use Queueable, \App\Notifications\Concerns\QueuesMailAfterCommit;

    private const CATEGORY_LABELS = [
        'student' => 'PIT Student',
        'faculty' => 'PIT Faculty',
        'staff' => 'PIT Staff',
        'outsider' => 'Outsider',
    ];

    /** @param string $decision approve | request_documents | reject */
    public function __construct(
        public string $decision,
        public ?string $reason = null,
        public ?string $category = null,
        // DEC15-005: the secure single-use link for a replacement document (request_documents / reject).
        public ?string $resubmitUrl = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        // An account decision is always sent; it is not an optional update.
        return ['database', 'mail'];
    }

    public function title(): string
    {
        return match ($this->decision) {
            'approve' => 'Account Verified',
            'request_documents' => 'Additional Document Required',
            default => 'Account Verification Not Approved',
        };
    }

    public function body(): string
    {
        $category = self::CATEGORY_LABELS[$this->category ?? ''] ?? null;

        return match ($this->decision) {
            'approve' => 'Your PITFR account has been verified' . ($category ? ' as ' . $category : '') . '. You can now sign in, and the privileges for your account type apply to your requests.',
            'request_documents' => 'The Supply Office needs another document to verify your account. Reason: ' . ($this->reason ?: 'not given.'),
            default => 'The Supply Office could not verify your account. Reason: ' . ($this->reason ?: 'not given.'),
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('PITFR Account Verification: ' . $this->title())
            ->greeting('Hello ' . ($notifiable->name ?? 'there') . '!')
            ->line($this->body());

        $hours = \App\Support\VerificationResubmission::LIFETIME_HOURS;
        $linkNote = 'This secure link is for you only, works once and expires in ' . $hours . ' hours. If it expires, sign in with your email and password and we will email you a new link.';
        $pendingNote = 'Your account is still pending verification. You cannot sign in to PITFR-RMS until the Supply Office approves your account.';

        return match ($this->decision) {
            'request_documents' => $this->resubmitUrl
                ? $mail->line('To submit a replacement document:')
                    ->line('1. Open the secure link with the button below (no sign-in needed).')
                    ->line('2. Choose your account type and the document, then upload a clear photo or scan (JPG, PNG or PDF, up to 5 MB).')
                    ->line('3. Submit. We will email you a confirmation, and the Supply Office will review the document.')
                    ->action('Submit Replacement Document', $this->resubmitUrl)
                    ->line($linkNote)
                    ->line($pendingNote)
                : $mail->line('Sign in with your email and password and we will email you a secure link to submit the document.')
                    ->line($pendingNote),
            'approve' => $mail->action('Sign in to PITFR', route('login')),
            default => $this->resubmitUrl
                ? $mail->line('To apply again, submit new documents through the secure link below (no sign-in needed).')
                    ->action('Submit New Documents', $this->resubmitUrl)
                    ->line($linkNote)
                    ->line('Your account is not verified, so you cannot sign in to PITFR-RMS. If you believe this is a mistake, contact the PIT Supply Office.')
                : $mail->line('Your account is not verified, so you cannot sign in to PITFR-RMS. If you believe this is a mistake, contact the PIT Supply Office.'),
        };
    }

    public function toArray(object $notifiable): array
    {
        return [
            'category' => 'account_verification',
            'decision' => $this->decision,
            'title' => $this->title(),
            'body' => $this->body(),
            // The secure link is sent by email only; it is not stored with the in-app notification.
            'url' => $this->decision === 'approve' ? route('requestor.index') : route('login'),
        ];
    }
}
