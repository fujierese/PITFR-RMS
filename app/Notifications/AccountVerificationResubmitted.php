<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** DEC15-005: confirms to the applicant that the replacement document was received. */
class AccountVerificationResubmitted extends Notification implements \Illuminate\Contracts\Queue\ShouldQueueAfterCommit
{
    use Queueable, \App\Notifications\Concerns\QueuesMailAfterCommit;

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function title(): string
    {
        return 'Replacement Document Received';
    }

    public function body(): string
    {
        return 'Your replacement document was submitted successfully and is awaiting review by the Supply Office. Your account is back to Pending Verification.';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('PITFR Account Verification: ' . $this->title())
            ->greeting('Hello ' . ($notifiable->name ?? 'there') . '!')
            ->line($this->body())
            ->line('Your account is still pending verification, so you cannot sign in yet. We will email you once the Supply Office has reviewed your document.')
            ->line('If you did not submit this document, contact the PIT Supply Office.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'category' => 'account_verification',
            'decision' => 'resubmitted',
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => route('login'),
        ];
    }
}
