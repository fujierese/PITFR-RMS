<?php

namespace Tests\Feature;

use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use App\Support\AccountVerificationDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * FIX-07: category-specific account details at sign-up (same as Edit User Account), a
 * student organization position verified separately from identity, and the actual
 * Account Role shown and kept in Edit User Account.
 */
class AccountCategoryFieldsTest extends TestCase
{
    use RefreshDatabase;

    private StudentOrganization $org;
    private User $supply;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->org = StudentOrganization::create(['name' => 'Computer Society', 'is_active' => true]);
        $this->supply = User::factory()->create(['role' => 'supply_office']);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 100, 'application/pdf');
    }

    private function base(string $email, array $extra): array
    {
        return array_merge([
            'first_name' => 'Ana', 'surname' => 'Reyes', 'username' => $email,
            'password' => 'Password12345!', 'password_confirmation' => 'Password12345!',
            'contact_number' => '09171234567',
        ], $extra);
    }

    private function student(array $extra = []): array
    {
        return array_merge([
            'requestor_type' => 'student',
            'school_id_number' => '23-0098-635',
            'verification_id_type' => 'pit_student_id', 'verification_id' => $this->pdf('id.pdf'),
            'verification_affiliation_type' => 'cor', 'verification_affiliation' => $this->pdf('cor.pdf'),
            'cor_academic_year' => AccountVerificationDocuments::academicYears()[0], 'cor_semester' => '1st Semester',
        ], $extra);
    }

    private function approveIdentity(User $user, string $type): void
    {
        // DEC15-001: Account Verification only follows a verified email address.
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->supply)->post(route('supply-office.verifications.decide', $user), [
            'decision' => 'approve', 'requestor_type' => $type, 'documents_checked' => '1',
        ])->assertSessionHasNoErrors();
    }

    public function test_registration_shows_the_category_fields(): void
    {
        $this->get(route('register'))->assertOk()
            ->assertSee('PIT Affiliation Details')->assertSee('name="school_id_number"', false)->assertSee('name="faculty_id"', false)
            ->assertSee('name="staff_id"', false)->assertSee('Position or Title')->assertSee('Student Organization')
            ->assertSee('Advises a Student Organization?')->assertSee('Computer Society');
    }

    public function test_a_student_officer_needs_separate_proof_and_a_separate_decision(): void
    {
        $email = 'officer@example.com';
        $this->post(route('register.post'), $this->base($email, $this->student(['org_representative' => 'yes', 'student_organization_id' => $this->org->id, 'org_position' => 'President'])))
            ->assertSessionHasErrors('org_affiliation_document');

        $this->post(route('register.post'), $this->base($email, $this->student([
            'org_representative' => 'yes', 'student_organization_id' => $this->org->id, 'org_position' => 'President',
            'org_affiliation_document_type' => 'officer_roster', 'org_affiliation_document' => $this->pdf('roster.pdf'),
            'org_affiliation_academic_year' => AccountVerificationDocuments::academicYears()[0],
        ])))->assertSessionHasNoErrors();

        $user = User::where('username', $email)->firstOrFail();
        $this->assertSame('23-0098-635', $user->school_id_number);
        $this->assertSame('President', $user->org_affiliation_position);
        $this->assertSame($this->org->id, (int) $user->claimed_student_organization_id);
        $this->assertSame('pending', $user->org_affiliation_status);
        $orgFile = $user->org_affiliation_file;
        Storage::disk('local')->assertExists($orgFile);

        // Identity approval does not make the student an organization representative.
        $this->approveIdentity($user, 'student');
        $this->assertSame('verified', $user->fresh()->verification_status);
        $this->assertSame('pending', $user->fresh()->org_affiliation_status);
        $this->assertFalse(StudentOrganizationMember::where('user_id', $user->id)->where('can_submit_requests', true)->exists());

        // FIX-02-DEC: the Supply Office is not the organization authority.
        $this->actingAs($this->supply)->get(route('organization-authorizations.index'))->assertForbidden();
        $this->actingAs($this->supply)->post(route('organization-authorizations.decide', $user), ['decision' => 'authorize', 'valid_until' => now()->addMonths(6)->toDateString()])->assertForbidden();
        $this->actingAs($user->fresh())->get(route('organization-authorizations.document', $user))->assertForbidden();

        $authority = User::factory()->create(['role' => 'custodian']);
        $authority->forceFill(['org_authority' => true])->save();
        $this->actingAs($authority)->get(route('organization-authorizations.index'))->assertOk()
            ->assertSee('Computer Society')->assertSee('President');
        $this->actingAs($authority)->post(route('organization-authorizations.decide', $user), ['decision' => 'deny'])->assertSessionHasErrors('reason');
        $this->actingAs($authority)->post(route('organization-authorizations.decide', $user), ['decision' => 'authorize', 'valid_until' => now()->addMonths(6)->toDateString()])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame('authorized', $user->org_affiliation_status);
        $this->assertNull($user->org_affiliation_file);
        Storage::disk('local')->assertMissing($orgFile);
        $membership = StudentOrganizationMember::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('President', $membership->membership_role);
        $this->assertTrue($membership->can_submit_requests);
        $this->assertDatabaseHas('audit_logs', ['target_user_id' => $user->id, 'action' => 'org_authorization_granted']);
    }

    public function test_a_student_who_is_not_a_representative_gets_no_organization_link(): void
    {
        $this->post(route('register.post'), $this->base('member@example.com', $this->student([
            'org_representative' => 'no', 'student_organization_id' => $this->org->id, 'org_position' => 'President',
        ])))->assertSessionHasNoErrors();
        $user = User::where('username', 'member@example.com')->firstOrFail();
        $this->assertSame('not_applicable', $user->org_affiliation_status);
        $this->assertNull($user->claimed_student_organization_id);

        $this->approveIdentity($user, 'student');
        $this->assertFalse(StudentOrganizationMember::where('user_id', $user->id)->exists());
    }

    public function test_faculty_adviser_and_staff_details_are_saved(): void
    {
        $faculty = $this->base('prof@example.com', [
            'requestor_type' => 'faculty', 'faculty_id' => 'FAC-001', 'position' => 'Instructor I',
            'verification_id_type' => 'pit_faculty_id', 'verification_id' => $this->pdf('id.pdf'),
            'verification_affiliation_type' => 'coe', 'verification_affiliation' => $this->pdf('coe.pdf'),
            'affiliation_document_date' => now()->subMonth()->toDateString(),
            'faculty_adviser' => 'yes',
        ]);
        $this->post(route('register.post'), $faculty)->assertSessionHasErrors('adviser_organization_id');
        $this->post(route('register.post'), $faculty + ['adviser_organization_id' => $this->org->id])->assertSessionHasNoErrors();
        $prof = User::where('username', 'prof@example.com')->firstOrFail();
        $this->assertSame('FAC-001', $prof->faculty_id);
        $this->assertTrue((bool) $prof->claimed_faculty_adviser);
        $this->approveIdentity($prof, 'faculty');
        $this->assertSame('Adviser', StudentOrganizationMember::where('user_id', $prof->id)->value('membership_role'));

        // Edit User Account: "No" removes the old advising assignment.
        $sysAdmin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($sysAdmin)->put(route('admin.users.update', $prof), [
            'first_name' => 'Ana', 'surname' => 'Reyes', 'username' => $prof->username, 'role' => 'requestor', 'requestor_type' => 'faculty', 'faculty_id' => 'FAC-001', 'faculty_adviser' => 'no',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertFalse(StudentOrganizationMember::where('user_id', $prof->id)->where('is_active', true)->exists());

        \Illuminate\Support\Facades\Auth::logout(); // sign-up is for guests
        $this->post(route('register.post'), $this->base('staff@example.com', [
            'requestor_type' => 'staff', 'staff_id' => 'EMP-77', 'position' => 'Administrative Aide',
            'verification_id_type' => 'pit_staff_id', 'verification_id' => $this->pdf('id.pdf'),
            'verification_affiliation_type' => 'jo', 'verification_affiliation' => $this->pdf('jo.pdf'),
            'affiliation_document_date' => now()->subMonth()->toDateString(),
        ]))->assertSessionHasNoErrors();
        $staff = User::where('username', 'staff@example.com')->firstOrFail();
        $this->assertSame('EMP-77', $staff->staff_id);
        $this->assertNull($staff->school_id_number);
        $this->assertNull($staff->faculty_id);
    }

    public function test_outsiders_give_no_pit_details(): void
    {
        $this->post(route('register.post'), $this->base('guest@example.com', [
            'requestor_type' => 'outsider', 'office_or_organization' => 'Leyte Events Co.', 'organization_type' => 'Private Organization',
            'verification_id_type' => 'philsys', 'verification_id' => $this->pdf('id.pdf'),
            'school_id_number' => '99-9999-999', 'faculty_id' => 'X', 'staff_id' => 'Y',
        ]))->assertSessionHasNoErrors();
        $guest = User::where('username', 'guest@example.com')->firstOrFail();
        $this->assertNull($guest->faculty_id);
        $this->assertNull($guest->staff_id);
        $this->assertNull($guest->org_affiliation_status);
    }

    public function test_edit_user_shows_and_keeps_the_actual_account_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $igp = User::factory()->create(['role' => 'igp', 'name' => 'Iggy Coordinator']);

        $html = $this->actingAs($admin)->get(route('admin.users', ['edit_user' => $igp->id]))->assertOk()->getContent();
        $this->assertStringContainsString('Account Role', $html);
        $this->assertStringNotContainsString('System role', $html);
        $this->assertMatchesRegularExpression('/<option value="igp"\s+selected/', $html);

        // Saving other details keeps the IGP role (it used to fall back to Requestor).
        $this->actingAs($admin)->put(route('admin.users.update', $igp), [
            'first_name' => 'Iggy', 'surname' => 'Coordinator', 'username' => $igp->username, 'role' => 'igp', 'contact_number' => '09170000000',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame('igp', $igp->fresh()->role);
        $this->assertSame('09170000000', $igp->fresh()->contact_number);
        $this->assertNotNull($admin);
    }
}
