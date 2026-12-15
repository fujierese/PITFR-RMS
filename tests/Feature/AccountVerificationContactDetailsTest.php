<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DEC15-004: Account Verification shows the applicant's registered email address and
 * contact number (read-only, from the account) to Supply Office reviewers.
 */
class AccountVerificationContactDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function applicant(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => 'requestor',
            'requestor_type' => 'outsider',
            'username' => 'ana.reyes@example.com',
            'contact_number' => '0917 123 4567',
        ], $attributes));
        $user->forceFill([
            'claimed_requestor_type' => 'outsider',
            'verification_status' => 'pending',
            'verification_method' => 'document_review',
            'verification_id_type' => 'philsys',
            'verification_id_file' => UploadedFile::fake()->createWithContent('id.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))->store('verification-ids', 'local'),
            'verification_submitted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    public function test_reviewer_sees_the_applicants_email_and_contact_number_read_only(): void
    {
        $applicant = $this->applicant();
        $supply = User::factory()->create(['role' => 'supply_office']);

        $html = $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()
            ->assertSee('Email address')
            ->assertSee('Contact number')
            ->assertSee('ana.reyes@example.com')
            ->assertSee('0917 123 4567')
            ->getContent();

        $this->assertStringContainsString('href="mailto:ana.reyes@example.com"', $html);
        $this->assertStringContainsString('href="tel:09171234567"', $html);
        // Read-only: no input carries the contact details, and the decision forms are unchanged.
        $this->assertStringNotContainsString('name="contact_number"', $html);
        $this->assertStringNotContainsString('name="username"', $html);
        $this->assertStringContainsString('Approve Account', $html);
        $this->assertSame('0917 123 4567', $applicant->fresh()->contact_number);
    }

    public function test_a_missing_contact_number_is_shown_as_not_provided(): void
    {
        $this->applicant(['contact_number' => null]);
        $supply = User::factory()->create(['role' => 'supply_office']);

        $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()
            ->assertSee('Contact number')
            ->assertSee('Not provided');
    }

    public function test_accounts_waiting_for_documents_also_show_contact_details(): void
    {
        $applicant = $this->applicant();
        $applicant->forceFill(['verification_status' => 'documents_requested', 'verified_at' => now()])->save();
        $supply = User::factory()->create(['role' => 'supply_office']);

        $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()
            ->assertSee('Waiting for additional documents')
            ->assertSee('Email: ana.reyes@example.com', false)
            ->assertSee('Contact number: 0917 123 4567', false);
    }

    public function test_requestors_cannot_open_account_verification(): void
    {
        $this->applicant();
        $requestor = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);

        $response = $this->actingAs($requestor)->get(route('supply-office.verifications'));
        $this->assertTrue(in_array($response->getStatusCode(), [302, 403], true));
        $this->assertStringNotContainsString('0917 123 4567', (string) $response->getContent());
    }
}
