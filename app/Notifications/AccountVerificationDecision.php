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
            'request_documents' => 'Additional Documents Needed',
            default => 'Account Verification Not Approved',
        };
    }

    public function body(): string
    {
        $category = self::CATEGORY_LABELS[$this->category ?? ''] ?? null;

        return match ($this->decision) {
            'approve' => 'Your PITFR account has been verified' . ($category ? ' as ' . $category : '') . '. The privileges for your account type now apply to your requests.',
            'request_documents' => 'The Supply Office needs more documents to verify your account: ' . ($this->reason ?: 'see your account settings.') . ' Upload them from Account Settings to continue.',
            default => 'The Supply Office could not verify your account. Reason: ' . ($this->reason ?: 'not given.') . ' Outsider rules apply to your requests.',
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('PITFR Account Verification: ' . $this->title())
            ->greeting('Hello ' . ($notifiable->name ?? 'there') . '!')
            ->line($this->body());

        return match ($this->decision) {
            'request_documents' => $mail->action('Upload Documents', route('requestor.settings')),
            'approve' => $mail->action('Open PITFR', route('requestor.index')),
            default => $mail->line('If you believe this is a mistake, contact the PIT Supply Office.')
                ->action('Open Account Settings', route('requestor.settings')),
        };
    }

    public function toArray(object $notifiable): array
    {
        return [
            'category' => 'account_verification',
            'decision' => $this->decision,
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->decision === 'approve' ? route('requestor.index') : route('requestor.settings'),
        ];
    }
}
