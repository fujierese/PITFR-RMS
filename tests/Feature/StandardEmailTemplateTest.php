<?php

namespace Tests\Feature;

use App\Mail\RegistrationOtp;
use App\Models\User;
use App\Notifications\AccountVerificationDecision;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * DEC15-001 §2: every system email uses the one PITFR layout (logo, header, footer);
 * only the content changes.
 */
class StandardEmailTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function assertStandardLayout(string $html): void
    {
        $this->assertStringContainsString('images/PIT-LOGO.png', $html);
        $this->assertStringContainsString('PIT Facility &amp; Equipment Request System', $html);
        $this->assertStringContainsString('It was sent automatically, so please do not reply.', $html);
    }

    private function renderNotification(MailMessage $message): string
    {
        return (string) $message->render();
    }

    public function test_the_verification_code_email_uses_the_standard_layout(): void
    {
        config(['mail.default' => 'array']);
        $html = (new RegistrationOtp('482913', 10, 'Maria Santos'))->render();

        $this->assertStandardLayout($html);
        $this->assertStringContainsString('Verify your email address', $html);
        $this->assertStringContainsString('482913', $html);
        $this->assertStringContainsString('10 minutes', $html);
        $this->assertStringContainsString('Never share this code', $html);
        $this->assertSame('PITFR Email Verification Code', (new RegistrationOtp('482913'))->envelope()->subject);
    }

    public function test_notification_emails_share_the_same_layout(): void
    {
        $user = User::factory()->create(['name' => 'Maria Santos']);

        $this->assertStandardLayout($this->renderNotification((new PasswordChangedNotification())->toMail($user)));
        $this->assertStandardLayout($this->renderNotification((new AccountVerificationDecision('approve', null, 'student'))->toMail($user)));
    }

    public function test_account_verification_decisions_are_emailed_to_the_requestor(): void
    {
        Notification::fake();
        $supply = User::factory()->create(['role' => 'supply_office']);
        $requestor = User::factory()->create([
            'role' => 'requestor', 'requestor_type' => 'outsider', 'email_verified_at' => now(),
            'verification_status' => 'pending', 'claimed_requestor_type' => 'outsider',
            'verification_id_type' => 'philsys', 'verification_id_file' => 'verification-ids/test.pdf',
        ]);

        $this->actingAs($supply)->post(route('supply-office.verifications.decide', $requestor), [
            'decision' => 'request_documents', 'reason' => 'Upload a clearer photo of your ID.',
        ])->assertSessionHas('success');

        Notification::assertSentTo($requestor, AccountVerificationDecision::class, function (AccountVerificationDecision $n, array $channels) use ($requestor) {
            $mail = $n->toMail($requestor);

            return $n->decision === 'request_documents'
                && in_array('mail', $channels, true)
                && str_contains($mail->subject, 'Additional Document Required')
                && str_contains(implode(' ', $mail->introLines), 'Upload a clearer photo of your ID.')
                && str_contains((string) $mail->actionUrl, '/account-verification/resubmit/');
        });
    }
}
