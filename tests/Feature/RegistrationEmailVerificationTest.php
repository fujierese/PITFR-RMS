<?php

namespace Tests\Feature;

use App\Mail\RegistrationOtp;
use App\Models\User;
use Database\Seeders\CollegeDepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DEC15-001 part 1: email verification is a separate step before Account Verification;
 * duplicate pending sign-ups reuse one account; field-level validation messages.
 */
class RegistrationEmailVerificationTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SubmitsVerificationDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CollegeDepartmentSeeder::class);
        Mail::fake();
        Storage::fake('local');
    }

    private function guest(array $overrides = []): array
    {
        return array_merge([
            'privacy_accepted' => '1',
            'first_name' => 'Maria',
            'surname' => 'Santos',
            'username' => 'maria@example.com',
            'password' => 'Password12345!',
            'password_confirmation' => 'Password12345!',
            'requestor_type' => 'outsider',
            'office_or_organization' => 'Barangay Council',
            'organization_type' => 'Private Organization',
            'contact_number' => '09171234567',
        ], $overrides);
    }

    private function lastCode(): string
    {
        $code = null;
        Mail::assertSent(RegistrationOtp::class, function (RegistrationOtp $mail) use (&$code) {
            $code = $mail->otp;

            return true;
        });

        return (string) $code;
    }

    public function test_unverified_email_accounts_are_hidden_until_the_code_is_entered(): void
    {
        $this->post(route('register.post'), $this->guest())->assertRedirect(route('register.verify'));
        $account = User::where('username', 'maria@example.com')->firstOrFail();
        $this->assertTrue($account->isAwaitingEmailVerification());
        $this->assertSame('pending', $account->verification_status);

        $supply = User::factory()->create(['role' => 'supply_office', 'name' => 'Supply Reviewer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()->assertDontSee('maria@example.com');
        $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertDontSee('maria@example.com');
        // No decision and no document access before the email address is verified.
        $this->actingAs($supply)->post(route('supply-office.verifications.decide', $account), ['decision' => 'approve', 'documents_checked' => '1'])->assertNotFound();
        $this->actingAs($supply)->get(route('supply-office.verifications.file', $account))->assertNotFound();

        auth()->logout();
        $this->withSession(['registration_user_id' => $account->id])
            ->post(route('register.verify.post'), ['otp' => $this->lastCode()])
            ->assertRedirect(route('login'));
        // DEC15-005: verifying the email does not sign in an unverified account.
        $this->assertGuest();

        $account->refresh();
        $this->assertNotNull($account->email_verified_at);
        // Email verification does not verify the account itself.
        $this->assertSame('pending', $account->verification_status);
        $this->assertSame('outsider', $account->requestor_type);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $account->id, 'action' => 'email_verified']);

        $this->actingAs($supply)->get(route('supply-office.verifications'))->assertOk()->assertSee('maria@example.com');
        $this->actingAs($admin)->get(route('admin.users'))->assertOk()->assertSee('maria@example.com');
    }

    public function test_an_unverified_account_cannot_log_in_or_use_protected_pages(): void
    {
        $this->post(route('register.post'), $this->guest());
        $account = User::where('username', 'maria@example.com')->firstOrFail();

        $this->post('/login', ['email' => 'maria@example.com', 'password' => 'Password12345!'])
            ->assertRedirect(route('register.verify'));
        $this->assertGuest();

        // Even with a session, every protected page sends the account back to the code page.
        $this->actingAs($account)->get(route('requestor.index'))->assertRedirect(route('register.verify'));
        $this->assertGuest();
    }

    public function test_registering_again_before_verifying_reuses_the_same_account(): void
    {
        $this->post(route('register.post'), $this->guest());
        $first = User::where('username', 'maria@example.com')->firstOrFail();
        $oldFile = $first->verification_id_file;
        Storage::disk('local')->assertExists($oldFile);

        $this->travel(2)->minutes();
        $this->post(route('register.post'), $this->guest(['first_name' => 'Mariana', 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('register.verify'));

        $this->assertSame(1, User::where('username', 'maria@example.com')->count());
        $again = User::where('username', 'maria@example.com')->firstOrFail();
        $this->assertSame($first->id, $again->id);
        $this->assertStringContainsString('Mariana', $again->name);
        Storage::disk('local')->assertMissing($oldFile);
        Storage::disk('local')->assertExists($again->verification_id_file);
        Mail::assertSent(RegistrationOtp::class, 2);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $first->id, 'action' => 'user_registration_resubmitted']);
    }

    public function test_a_verified_email_address_is_reported_as_already_registered(): void
    {
        User::factory()->create(['username' => 'maria@example.com', 'role' => 'requestor', 'email_verified_at' => now()]);

        $this->from(route('register'))->post(route('register.post'), $this->guest())
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors(['username' => 'This email address is already registered.']);
        $this->assertSame(1, User::where('username', 'maria@example.com')->count());
    }

    public function test_wrong_codes_are_limited_and_the_code_stops_working(): void
    {
        $this->post(route('register.post'), $this->guest());
        $account = User::where('username', 'maria@example.com')->firstOrFail();
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('register.verify.post'), ['otp' => $wrong])
                ->assertSessionHasErrors(['otp' => 'The verification code is incorrect. ' . (5 - $i) . ' ' . (5 - $i === 1 ? 'attempt' : 'attempts') . ' left.']);
        }
        $this->post(route('register.verify.post'), ['otp' => $wrong])->assertSessionHasErrors(['otp' => 'Too many incorrect attempts. Request a new code.']);
        $this->assertNull($account->fresh()->otp_hash);

        // The correct code no longer works either; a new one must be requested.
        $this->post(route('register.verify.post'), ['otp' => $code])->assertSessionHasErrors('otp');
        $this->assertNull($account->fresh()->email_verified_at);
    }

    public function test_an_expired_code_is_refused_and_a_new_code_replaces_it(): void
    {
        $this->post(route('register.post'), $this->guest());
        $account = User::where('username', 'maria@example.com')->firstOrFail();
        $oldCode = $this->lastCode();

        $this->travel(11)->minutes();
        $this->post(route('register.verify.post'), ['otp' => $oldCode])->assertSessionHasErrors(['otp' => 'This code has expired. Request a new code.']);
        $this->get(route('register.verify'))->assertOk()->assertSee('Your code has expired');

        $this->post(route('register.verify.resend'))->assertSessionHas('status', 'A new verification code was sent. Earlier codes no longer work.');
        $newCode = $this->lastCode();
        if ($newCode !== $oldCode) {
            $this->post(route('register.verify.post'), ['otp' => $oldCode])->assertSessionHasErrors('otp');
        }
        $this->post(route('register.verify.post'), ['otp' => $newCode])->assertRedirect(route('login'));
        $this->assertNotNull($account->fresh()->email_verified_at);
    }

    public function test_the_code_page_shows_expiry_attempts_and_resend_cooldown(): void
    {
        $this->post(route('register.post'), $this->guest());

        $this->get(route('register.verify'))->assertOk()
            ->assertSee('maria@example.com')
            ->assertSee('The code is valid for 10 minutes')
            ->assertSee('5 attempts left')
            ->assertSee('data-wait="60"', false)
            ->assertSee('Never share this code');
    }

    public function test_each_invalid_field_gets_its_own_message(): void
    {
        $this->from(route('register'))->post(route('register.post'), $this->guest([
            'username' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
            'contact_number' => '',
            'first_name' => '',
        ]))->assertRedirect(route('register'))
            ->assertSessionHasErrors([
                'username' => 'Please enter a valid email address.',
                'password' => 'Your password does not meet the required criteria.',
                'password_confirmation' => 'Password confirmation does not match.',
                'contact_number' => 'Contact Number is required.',
                'first_name' => 'This field is required.',
            ]);

        // Valid inputs are kept (passwords are not).
        $this->get(route('register'))->assertOk()
            ->assertSee('value="Santos"', false)
            ->assertSee('Please correct the fields below.')
            ->assertSee('data-register-errors', false)
            ->assertDontSee('Unable to complete registration with the provided details.');
    }

    public function test_a_student_organization_officer_must_choose_the_organization(): void
    {
        $department = \App\Models\Department::query()->orderBy('id')->firstOrFail();
        $this->post(route('register.post'), $this->guest([
            'requestor_type' => 'student', 'college_id' => $department->college_id, 'department_id' => $department->id,
            'school_id_number' => '23-0098-635', 'org_representative' => 'yes',
        ]))->assertSessionHasErrors(['student_organization_id' => 'Please select your Student Organization.']);
    }
}
