<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use App\Support\AccountVerificationDocuments;
use App\Support\OrganizationAffiliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * PITFR-FIX-02-DEC: registration and Organization Authorization (acceptance scenarios).
 */
class OrganizationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private StudentOrganization $org;

    private StudentOrganization $otherOrg;

    private User $authority;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Mail::fake();
        $this->org = StudentOrganization::create(['name' => 'Computer Society', 'is_active' => true]);
        $this->otherOrg = StudentOrganization::create(['name' => 'Math Circle', 'is_active' => true]);
        $this->authority = User::factory()->create(['role' => 'custodian', 'name' => 'OSA Director']);
        $this->authority->forceFill(['org_authority' => true])->save();
        Equipment::factory()->create(['name' => 'Sound System', 'custodian_id' => User::factory()->create(['role' => 'admin'])->id]);
    }

    private function pdf(string $name = 'doc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 100, 'application/pdf');
    }

    private function registration(string $type, array $extra = []): array
    {
        $documents = match ($type) {
            'student' => [
                'school_id_number' => '23-0098-635',
                'verification_id_type' => 'pit_student_id', 'verification_id' => $this->pdf('id.pdf'),
                'verification_affiliation_type' => 'cor', 'verification_affiliation' => $this->pdf('cor.pdf'),
                'cor_academic_year' => AccountVerificationDocuments::academicYears()[0], 'cor_semester' => '1st Semester',
            ],
            'faculty', 'staff' => [
                'faculty_id' => $type === 'faculty' ? 'FAC-' . uniqid() : null,
                'verification_id_type' => 'pit_' . $type . '_id', 'verification_id' => $this->pdf('id.pdf'),
                'verification_affiliation_type' => 'coe', 'verification_affiliation' => $this->pdf('coe.pdf'),
                'affiliation_document_date' => now()->subMonth()->toDateString(),
            ],
            default => [
                'verification_id_type' => 'philsys', 'verification_id' => $this->pdf('id.pdf'),
                'office_or_organization' => 'Leyte Events Co.', 'organization_type' => 'Private Organization',
            ],
        };

        return array_merge([
            'privacy_accepted' => '1', 'first_name' => 'Ana', 'surname' => 'Reyes', 'username' => $type . uniqid() . '@example.com',
            'password' => 'Password12345!', 'password_confirmation' => 'Password12345!',
            'contact_number' => '+63 917 123 4567', 'requestor_type' => $type,
        ], $documents, $extra);
    }

    private function evidence(): array
    {
        return [
            'org_affiliation_document_type' => 'officer_roster', 'org_affiliation_document' => $this->pdf('roster.pdf'),
            'org_affiliation_academic_year' => AccountVerificationDocuments::academicYears()[0],
        ];
    }

    private function verifiedStudent(): User
    {
        return User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
    }

    private function reservation(User $student, StudentOrganization $organization)
    {
        return $this->actingAs($student)->post(route('requestor.store'), [
            'department' => 'Computer Science', 'name_of_activity' => 'Org assembly', 'purpose' => 'Assembly',
            'expected_participants' => 20, 'start_date' => now()->addDays(3)->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:00', 'end_time' => '12:00', 'venue' => 'Covered Court', 'equipment' => [], 'equipment_quantities' => [],
            'e_signature_file' => UploadedFile::fake()->create('signature.png', 100),
            'request_context' => 'student_organization', 'student_organization_id' => $organization->id,
            'activity_proposal_file' => $this->pdf('proposal.pdf'), 'proposal_submission_type' => 'final',
        ]);
    }

    private function authorize(User $student, StudentOrganization $organization, ?string $until = null): StudentOrganizationMember
    {
        $student->forceFill([
            'org_affiliation_status' => 'pending', 'claimed_student_organization_id' => $organization->id, 'org_affiliation_position' => 'President',
        ])->save();
        $this->actingAs($this->authority)->post(route('organization-authorizations.decide', $student), [
            'decision' => 'authorize', 'valid_until' => $until ?? now()->addMonths(6)->toDateString(),
        ])->assertSessionHasNoErrors();

        return StudentOrganizationMember::where('user_id', $student->id)->where('student_organization_id', $organization->id)->firstOrFail();
    }

    public function test_student_who_answers_no_creates_an_account_without_organization_details(): void
    {
        $this->get(route('register'))->assertOk()
            ->assertSee('Are you registering as a representative of a student organization?')
            ->assertSee(OrganizationAffiliation::NO_AFFILIATION_MESSAGE)
            ->assertSee('Registration Type')->assertSee('PIT Affiliation Details')->assertSee('Organization Affiliation');

        $data = $this->registration('student', ['org_representative' => 'no', 'student_organization_id' => $this->org->id, 'org_position' => 'President']);
        $this->post(route('register.post'), $data)->assertSessionHasNoErrors()->assertRedirect(route('register.verify'));

        $user = User::where('username', $data['username'])->firstOrFail();
        $this->assertSame('not_applicable', $user->org_affiliation_status);
        $this->assertNull($user->claimed_student_organization_id);
        $this->assertNull($user->position);
        $this->assertSame('09171234567', $user->contact_number);
        $this->assertSame('not_applicable', OrganizationAffiliation::status($user));
    }

    public function test_student_who_answers_yes_submits_organization_details_for_verification(): void
    {
        $missing = $this->registration('student', ['org_representative' => 'yes']);
        $this->post(route('register.post'), $missing)->assertSessionHasErrors(['student_organization_id', 'org_position']);
        $this->post(route('register.post'), $this->registration('student'))->assertSessionHasErrors('org_representative');

        $data = $this->registration('student', ['org_representative' => 'yes', 'student_organization_id' => $this->org->id, 'org_position' => 'Treasurer'] + $this->evidence());
        $this->post(route('register.post'), $data)->assertSessionHasNoErrors();

        $user = User::where('username', $data['username'])->firstOrFail();
        $this->assertSame('pending', $user->org_affiliation_status);
        $this->assertSame('Treasurer', $user->org_affiliation_position);
        $this->assertSame($this->org->id, (int) $user->claimed_student_organization_id);
        $this->assertSame('outsider', $user->requestor_type, 'No privileges before Account Verification.');
        $this->assertFalse(StudentOrganizationMember::where('user_id', $user->id)->exists());
    }

    public function test_verified_student_without_authorization_cannot_submit_an_organization_reservation(): void
    {
        $student = $this->verifiedStudent();
        $this->reservation($student, $this->org)->assertSessionHasErrors('student_organization_id');

        // A plain membership (no reservation rights) is not an authorization either.
        StudentOrganizationMember::create(['user_id' => $student->id, 'student_organization_id' => $this->org->id, 'membership_role' => 'Member', 'can_submit_requests' => false, 'is_active' => true]);
        $this->reservation($student, $this->org)->assertSessionHasErrors('student_organization_id');
        $this->assertDatabaseCount('facility_requests', 0);
    }

    public function test_pending_authorization_cannot_submit_an_organization_reservation(): void
    {
        $student = $this->verifiedStudent();
        $student->forceFill(['org_affiliation_status' => 'pending', 'claimed_student_organization_id' => $this->org->id, 'org_affiliation_position' => 'President'])->save();

        $this->reservation($student, $this->org)->assertSessionHasErrors('student_organization_id');
        $this->assertSame('pending', OrganizationAffiliation::status($student));
    }

    public function test_authorized_representative_submits_for_their_organization_only(): void
    {
        $student = $this->verifiedStudent();
        $this->authorize($student, $this->org);
        $this->assertSame('authorized', OrganizationAffiliation::status($student->fresh()));

        $this->reservation($student, $this->otherOrg)->assertSessionHasErrors('student_organization_id');
        $this->assertDatabaseCount('facility_requests', 0);

        $this->reservation($student, $this->org)->assertSessionHasNoErrors()->assertRedirect();
        $request = FacilityRequest::where('requested_by_id', $student->id)->firstOrFail();
        $this->assertSame($this->org->id, (int) $request->student_organization_id);
        $this->assertSame('pending', $request->status, 'The reservation approval workflow is unchanged.');
    }

    public function test_student_can_request_organization_affiliation_later_from_the_profile(): void
    {
        $student = $this->verifiedStudent();
        $this->actingAs($student)->get(route('requestor.settings'))->assertOk()
            ->assertSee('Organization Affiliation')->assertSee('Organization Authorization: Not Applicable')->assertSee('Request Authorization');

        $this->actingAs($student)->post(route('requestor.settings.organization-affiliation'), ['student_organization_id' => $this->org->id, 'org_position' => 'President'])
            ->assertSessionHasErrors('org_affiliation_document');
        $this->actingAs($student)->post(route('requestor.settings.organization-affiliation'), ['student_organization_id' => $this->org->id, 'org_position' => 'President'] + $this->evidence())
            ->assertSessionHasNoErrors();

        $student->refresh();
        $this->assertSame('pending', $student->org_affiliation_status);
        $this->assertSame($this->org->id, (int) $student->claimed_student_organization_id);
        $this->assertSame(1, User::where('username', $student->username)->count(), 'No second account.');
        $this->actingAs($student)->get(route('requestor.settings'))->assertSee('Organization Authorization: Pending Verification')->assertSee('Withdraw request');

        // The authority sees it and authorizes it.
        $this->actingAs($this->authority)->get(route('organization-authorizations.index'))->assertOk()->assertSee($student->name)->assertSee('Computer Society');
        $this->actingAs($this->authority)->post(route('organization-authorizations.decide', $student), ['decision' => 'authorize', 'valid_until' => now()->addMonths(3)->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertTrue($student->fresh()->studentOrganizations()->where('student_organizations.id', $this->org->id)->exists());
    }

    public function test_revoked_or_expired_representatives_lose_organization_reservation_privileges(): void
    {
        $revoked = $this->verifiedStudent();
        $membership = $this->authorize($revoked, $this->org);
        $this->actingAs($this->authority)->post(route('organization-authorizations.revoke', $membership), ['reason' => 'Term ended early.'])->assertSessionHasNoErrors();
        $this->assertSame('not_authorized', OrganizationAffiliation::status($revoked->fresh()));
        $this->reservation($revoked, $this->org)->assertSessionHasErrors('student_organization_id');

        $expired = $this->verifiedStudent();
        $expiring = $this->authorize($expired, $this->org);
        $expiring->forceFill(['authorized_until' => now()->subDay()->toDateString()])->save();
        $this->assertSame('expired', OrganizationAffiliation::status($expired->fresh()));
        $this->reservation($expired, $this->org)->assertSessionHasErrors('student_organization_id');
        $this->assertDatabaseCount('facility_requests', 0);

        // Saving the account in Edit User does not quietly restore the revoked authorization.
        $this->assertFalse($membership->fresh()->can_submit_requests);
    }

    public function test_authorization_rules_are_enforced_on_the_server(): void
    {
        $student = $this->verifiedStudent();
        $student->forceFill(['org_affiliation_status' => 'pending', 'claimed_student_organization_id' => $this->org->id, 'org_affiliation_position' => 'President'])->save();

        // The Supply Office is not the organization authority by default.
        $supply = User::factory()->create(['role' => 'supply_office']);
        $this->actingAs($supply)->post(route('organization-authorizations.decide', $student), ['decision' => 'authorize', 'valid_until' => now()->addMonth()->toDateString()])->assertForbidden();
        // No self-approval, even by an authority account.
        $student->forceFill(['org_authority' => true])->save();
        $this->actingAs($student)->post(route('organization-authorizations.decide', $student), ['decision' => 'authorize', 'valid_until' => now()->addMonth()->toDateString()])->assertForbidden();
        $student->forceFill(['org_authority' => false])->save();
        $this->assertSame('pending', $student->fresh()->org_affiliation_status);

        // The Supply Office's organization tools cannot grant reservation rights.
        $this->actingAs($supply)->post(route('supply-office.organizations.memberships.store', $this->otherOrg), [
            'user_id' => $student->id, 'membership_role' => 'President', 'can_submit_requests' => '1',
        ]);
        $this->assertFalse((bool) StudentOrganizationMember::where('user_id', $student->id)->where('student_organization_id', $this->otherOrg->id)->value('can_submit_requests'));

        // Faculty advisers do not become representatives.
        \Illuminate\Support\Facades\Auth::logout();
        $faculty = $this->registration('faculty', ['faculty_adviser' => 'yes', 'adviser_organization_id' => $this->org->id, 'org_representative' => 'yes', 'student_organization_id' => $this->org->id, 'org_position' => 'President']);
        $this->post(route('register.post'), $faculty)->assertSessionHasNoErrors();
        $facultyUser = User::where('username', $faculty['username'])->firstOrFail();
        $this->assertNull($facultyUser->org_affiliation_status, 'Organization details are ignored outside the Student category.');
    }

    public function test_faculty_staff_and_outsider_registration_still_work_with_a_required_mobile_number(): void
    {
        foreach (['faculty', 'staff', 'outsider'] as $type) {
            $data = $this->registration($type, ['contact_number' => '0917-123-4567']);
            $this->post(route('register.post'), $data)->assertSessionHasNoErrors();
            $user = User::where('username', $data['username'])->firstOrFail();
            $this->assertSame('09171234567', $user->contact_number, $type);
            \Illuminate\Support\Facades\Auth::logout();
        }

        $this->post(route('register.post'), $this->registration('outsider', ['contact_number' => '']))->assertSessionHasErrors('contact_number');
        $this->post(route('register.post'), $this->registration('outsider', ['contact_number' => '12345']))->assertSessionHasErrors('contact_number');
        $this->assertSame('09171234567', \App\Support\PhilippineMobile::normalize('639171234567'));
        $this->assertNull(\App\Support\PhilippineMobile::normalize('0817 123 4567'));
    }
}
