<?php

namespace Tests\Feature;

use App\Models\AccountVerificationDocument;
use App\Models\User;
use App\Notifications\AccountVerificationDecision;
use App\Notifications\AccountVerificationResubmitted;
use App\Support\VerificationResubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DEC15-005: Secure Document Resubmission for unverified accounts, and the login restriction.
 */
class VerificationResubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        ));
    }

    private function applicant(string $status = 'pending', array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => 'requestor', 'requestor_type' => 'outsider', 'name' => 'Ana Reyes',
            'username' => 'ana.reyes@example.com', 'email_verified_at' => now(),
        ], $attributes));
        $user->forceFill([
            'claimed_requestor_type' => 'outsider',
            'verification_status' => $status,
            'verification_method' => 'document_review',
            'verification_id_type' => 'philsys',
            'verification_id_file' => $this->png('id.png')->store('verification-ids', 'local'),
            'verification_submitted_at' => now()->subDay(),
        ])->save();

        return $user->fresh();
    }

    private function supply(): User
    {
        return User::factory()->create(['role' => 'supply_office', 'email_verified_at' => now()]);
    }

    /** Supply Office requests another document; returns the secure link from the email. */
    private function requestAnotherDocument(User $applicant, string $reason = 'The ID photo is blurry. Upload a clearer photo.'): string
    {
        $this->actingAs($this->supply())->post(route('supply-office.verifications.decide', $applicant), [
            'decision' => 'request_documents', 'reason' => $reason,
        ])->assertSessionHas('success');
        auth()->logout();

        $url = null;
        Notification::assertSentTo($applicant, AccountVerificationDecision::class, function (AccountVerificationDecision $n) use (&$url) {
            $url = $n->resubmitUrl;

            return $n->decision === 'request_documents';
        });
        $this->assertNotNull($url);

        return $url;
    }

    private function upload(): array
    {
        return ['requestor_type' => 'outsider', 'verification_id_type' => 'passport', 'verification_id' => $this->png('passport.png')];
    }

    public function test_request_another_document_uses_a_confirmation_modal_with_a_required_reason(): void
    {
        $applicant = $this->applicant();

        $html = $this->actingAs($this->supply())->get(route('supply-office.verifications'))->assertOk()->getContent();
        $this->assertStringContainsString('data-request-document-open="request-document-' . $applicant->id . '"', $html);
        $this->assertStringContainsString('<dialog id="request-document-' . $applicant->id . '"', $html);
        $this->assertStringContainsString('Confirm and Send Request', $html);
        $this->assertMatchesRegularExpression('/<textarea id="more_' . $applicant->id . '" name="reason" required/', $html);

        $this->post(route('supply-office.verifications.decide', $applicant), ['decision' => 'request_documents'])
            ->assertSessionHasErrors('reason');
        $this->assertSame('pending', $applicant->fresh()->verification_status);
    }

    public function test_the_request_saves_the_reason_changes_the_status_and_emails_a_secure_link(): void
    {
        $applicant = $this->applicant();
        $file = $applicant->verification_id_file;
        $url = $this->requestAnotherDocument($applicant);

        $applicant->refresh();
        $this->assertSame('documents_requested', $applicant->verification_status);
        $this->assertSame('Additional Document Required', $applicant->verificationStatusLabel());
        $this->assertSame('The ID photo is blurry. Upload a clearer photo.', $applicant->verification_note);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $applicant->id, 'action' => 'user_verification_documents_requested']);
        Storage::disk('local')->assertExists($file);

        // Only a hash of the token is stored.
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $applicant->verification_resubmit_token);
        $this->assertTrue($applicant->verification_resubmit_expires_at->isFuture());

        Notification::assertSentTo($applicant, AccountVerificationDecision::class, function (AccountVerificationDecision $n, array $channels) use ($applicant, $url) {
            $mail = $n->toMail($applicant);
            $text = implode(' ', array_merge($mail->introLines, $mail->outroLines));

            return in_array('mail', $channels, true)
                && $mail->greeting === 'Hello Ana Reyes!'
                && str_contains($text, 'The ID photo is blurry. Upload a clearer photo.')
                && str_contains($text, 'To submit a replacement document')
                && $mail->actionUrl === $url
                && str_contains($text, 'still pending verification')
                && str_contains($text, 'cannot sign in')
                // The in-app copy never stores the secure link.
                && ! str_contains(json_encode($n->toArray($applicant)), '/resubmit/');
        });
    }

    public function test_the_applicant_resubmits_through_the_link_without_signing_in(): void
    {
        $applicant = $this->applicant();
        $oldFile = $applicant->verification_id_file;
        $url = $this->requestAnotherDocument($applicant);

        $this->get($url)->assertOk()
            ->assertHeader('Cache-Control')
            ->assertSee('Submit a replacement document')
            ->assertSee('The ID photo is blurry. Upload a clearer photo.')
            ->assertSee('still pending verification');
        $this->assertGuest();

        $this->post($url, $this->upload())->assertOk()->assertSee('Document submitted')->assertSee('Pending Verification');
        $this->assertGuest();

        $applicant->refresh();
        $this->assertSame('pending', $applicant->verification_status);
        $this->assertFalse($applicant->isVerified(), 'Resubmission never verifies the account.');
        $this->assertSame('passport', $applicant->verification_id_type);
        $this->assertNotSame($oldFile, $applicant->verification_id_file);
        Storage::disk('local')->assertExists($applicant->verification_id_file);
        $this->assertNull($applicant->verification_resubmit_token);

        // The earlier document is kept and marked superseded.
        Storage::disk('local')->assertExists($oldFile);
        $this->assertDatabaseHas('account_verification_documents', [
            'user_id' => $applicant->id, 'kind' => 'identity', 'document_type' => 'philsys', 'file_path' => $oldFile, 'status' => 'superseded',
        ]);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $applicant->id, 'action' => 'verification_documents_resubmitted']);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $applicant->id, 'action' => 'user_verification_documents_requested']);

        Notification::assertSentTo($applicant, AccountVerificationResubmitted::class, function (AccountVerificationResubmitted $n, array $channels) use ($applicant) {
            $mail = $n->toMail($applicant);

            return in_array('mail', $channels, true)
                && str_contains(implode(' ', $mail->introLines), 'submitted successfully and is awaiting review');
        });

        // The Supply Office sees the new document, and the superseded one (logged when opened).
        $supply = $this->supply();
        $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()
            ->assertSee('Replacement document')->assertSee('Previous documents (superseded)')->assertSee('Passport');
        $previous = AccountVerificationDocument::firstOrFail();
        $this->actingAs($supply)->get(route('supply-office.verifications.previous-file', [$applicant, $previous]))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $applicant->id, 'action' => 'verification_superseded_document_viewed']);
        $this->actingAs($supply)->get(route('supply-office.verifications.file', $applicant))->assertOk();
    }

    public function test_the_link_is_single_use(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);

        $this->post($url, $this->upload())->assertOk();
        $this->get($url)->assertStatus(410)->assertSee('This link is no longer available')->assertDontSee('Ana Reyes');
        $this->post($url, $this->upload())->assertStatus(410);
        $this->assertSame(1, AccountVerificationDocument::count());
    }

    public function test_an_expired_link_is_refused(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $applicant->forceFill(['verification_resubmit_expires_at' => now()->subMinute()])->save();

        $this->get($url)->assertStatus(410);
        $this->post($url, $this->upload())->assertStatus(410);
        $this->assertSame('documents_requested', $applicant->fresh()->verification_status);
    }

    public function test_unknown_or_replaced_links_reveal_nothing(): void
    {
        $applicant = $this->applicant();
        $first = $this->requestAnotherDocument($applicant);
        // A newer link replaces the earlier one.
        $second = VerificationResubmission::issue($applicant->fresh());

        $this->get($first)->assertStatus(410);
        $this->get($second)->assertOk();
        $this->get(route('verification.resubmit', str_repeat('a', 64)))->assertStatus(410)->assertDontSee('Ana Reyes');
        $this->get(route('verification.resubmit', 'short'))->assertStatus(410);
    }

    public function test_invalid_files_are_refused_and_the_link_stays_valid(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $this->get($url);

        $this->post($url, ['requestor_type' => 'outsider', 'verification_id_type' => 'passport', 'verification_id' => UploadedFile::fake()->create('id.txt', 10, 'text/plain')])
            ->assertRedirect($url)->assertSessionHasErrors('verification_id');
        $this->post($url, ['requestor_type' => 'outsider', 'verification_id_type' => 'passport', 'verification_id' => UploadedFile::fake()->create('id.pdf', 6000, 'application/pdf')])
            ->assertSessionHasErrors('verification_id');

        $this->assertSame('documents_requested', $applicant->fresh()->verification_status);
        $this->get($url)->assertOk();
    }

    public function test_the_link_stops_working_once_the_supply_office_decides(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $applicant->forceFill(['verification_status' => 'verified'])->save();

        $this->get($url)->assertStatus(410);
    }

    public function test_unverified_applicants_cannot_sign_in(): void
    {
        foreach (['pending', 'documents_requested', 'rejected'] as $i => $status) {
            $applicant = $this->applicant($status, ['username' => "applicant{$i}@example.com"]);
            $this->post(route('login'), ['email' => $applicant->username, 'password' => 'password'])
                ->assertRedirect(route('login'))->assertSessionHasErrors('email');
            $this->assertGuest();
        }

        // A verified account signs in as before.
        $verified = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider', 'username' => 'verified@example.com', 'email_verified_at' => now()]);
        $this->post(route('login'), ['email' => 'verified@example.com', 'password' => 'password']);
        $this->assertAuthenticatedAs($verified);
    }

    public function test_signing_in_while_a_document_is_required_emails_a_new_link(): void
    {
        $applicant = $this->applicant('documents_requested');
        $applicant->forceFill(['verification_note' => 'Upload the back of your ID.'])->save();

        $this->post(route('login'), ['email' => $applicant->username, 'password' => 'password'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Your account is not verified yet, so you cannot sign in. The Supply Office needs another document; we emailed you a secure link to upload it.']);
        $this->assertGuest();

        Notification::assertSentToTimes($applicant, AccountVerificationDecision::class, 1);
        // A second attempt right away does not send another email.
        $this->post(route('login'), ['email' => $applicant->username, 'password' => 'password']);
        Notification::assertSentToTimes($applicant, AccountVerificationDecision::class, 1);

        // A wrong password never sends a link.
        $other = $this->applicant('documents_requested', ['username' => 'other@example.com']);
        $this->post(route('login'), ['email' => 'other@example.com', 'password' => 'wrong-password']);
        Notification::assertNotSentTo($other, AccountVerificationDecision::class);
    }

    public function test_an_existing_session_of_an_unverified_applicant_is_ended(): void
    {
        $applicant = $this->applicant('documents_requested');

        $this->actingAs($applicant)->get(route('requestor.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_resubmission_page_grants_no_system_access(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $this->post($url, $this->upload())->assertOk();

        $this->get(route('requestor.index'))->assertRedirect(route('login'));
        $this->get(route('requestor.settings'))->assertRedirect(route('login'));
        $this->get(route('supply-office.verifications.file', $applicant))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_only_the_supply_office_approval_allows_sign_in(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $this->post($url, $this->upload())->assertOk();

        $this->post(route('login'), ['email' => $applicant->username, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($this->supply())->post(route('supply-office.verifications.decide', $applicant), [
            'decision' => 'approve', 'requestor_type' => 'outsider', 'documents_checked' => '1',
        ])->assertSessionHas('success');
        auth()->logout();
        $this->assertSame('verified', $applicant->fresh()->verification_status);

        $this->post(route('login'), ['email' => $applicant->username, 'password' => 'password']);
        $this->assertAuthenticatedAs($applicant->fresh());
    }

    public function test_other_users_cannot_open_superseded_documents(): void
    {
        $applicant = $this->applicant();
        $url = $this->requestAnotherDocument($applicant);
        $this->post($url, $this->upload())->assertOk();
        $previous = AccountVerificationDocument::firstOrFail();

        $requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider', 'email_verified_at' => now()]);
        $this->actingAs($requestor)->get(route('supply-office.verifications.previous-file', [$applicant, $previous]))->assertForbidden();

        $someoneElse = $this->applicant('pending', ['username' => 'someone@example.com']);
        $this->actingAs($this->supply())->get(route('supply-office.verifications.previous-file', [$someoneElse, $previous]))->assertNotFound();
    }
}
