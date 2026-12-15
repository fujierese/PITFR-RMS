<?php

namespace Tests\Feature;

use App\Models\StudentOrganization;
use App\Models\StudentOrganizationMember;
use App\Models\User;
use App\Support\OrganizationAffiliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DEC16-01: Organization Authorizations is removed from the Supply Office (Staff, Facility
 * Administrator and PIT Supply Office Admin): no sidebar link and no access by URL. The module,
 * its records and the designated organization authority accounts are unaffected.
 */
class OrganizationAuthorizationSupplyOfficeAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private StudentOrganization $org;

    protected function setUp(): void
    {
        parent::setUp();
        if (! OrganizationAffiliation::enabled()) {
            $this->markTestSkipped('Organization affiliation is not enabled.');
        }

        $this->org = StudentOrganization::create(['name' => 'Computer Society', 'is_active' => true]);
        $this->student = User::factory()->create([
            'role' => 'requestor', 'requestor_type' => 'student', 'email_verified_at' => now(),
        ]);
        $this->student->forceFill([
            'org_affiliation_status' => 'pending',
            'claimed_student_organization_id' => $this->org->id,
            'org_affiliation_position' => 'President',
        ])->save();
    }

    /** @return array<string, array{0: string}> */
    public static function supplyOfficeRoles(): array
    {
        return [
            'Supply Office Staff' => ['supply_office'],
            'PIT Supply Office Admin' => ['admin'],
            'Facility Administrator' => ['facility_admin'],
        ];
    }

    /** @dataProvider supplyOfficeRoles */
    public function test_supply_office_accounts_have_no_access_even_when_flagged(string $role): void
    {
        $account = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
        $account->forceFill(['org_authority' => true])->save();
        $membership = StudentOrganizationMember::create([
            'user_id' => $this->student->id, 'student_organization_id' => $this->org->id,
            'membership_role' => 'Member', 'can_submit_requests' => false, 'is_active' => true,
        ]);

        $this->assertFalse($account->fresh()->canAuthorizeOrganizations());

        // No sidebar link.
        $dashboard = $this->actingAs($account)->get(route('supply-office.index'));
        $dashboard->assertOk();
        $this->assertStringNotContainsString(route('organization-authorizations.index'), $dashboard->getContent());
        $this->assertStringNotContainsString('Organization Authorizations', $dashboard->getContent());

        // No access by URL.
        $this->actingAs($account)->get(route('organization-authorizations.index'))->assertForbidden();
        $this->actingAs($account)->get(route('organization-authorizations.document', $this->student))->assertForbidden();
        $this->actingAs($account)->post(route('organization-authorizations.decide', $this->student), [
            'decision' => 'authorize', 'valid_until' => now()->addMonth()->toDateString(),
        ])->assertForbidden();
        $this->actingAs($account)->post(route('organization-authorizations.revoke', $membership), ['reason' => 'Test'])->assertForbidden();

        // Records are untouched.
        $this->assertSame('pending', $this->student->fresh()->org_affiliation_status);
        $this->assertTrue($membership->fresh()->is_active);
    }

    public function test_the_designated_organization_authority_keeps_access(): void
    {
        $authority = User::factory()->create(['role' => 'custodian', 'email_verified_at' => now()]);
        $authority->forceFill(['org_authority' => true])->save();

        $this->assertTrue($authority->fresh()->canAuthorizeOrganizations());
        $this->actingAs($authority)->get(route('organization-authorizations.index'))->assertOk()
            ->assertSee('Computer Society');
    }

    public function test_the_admin_still_assigns_the_authority_flag_to_other_accounts_only(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $custodian = User::factory()->create(['role' => 'custodian', 'email_verified_at' => now()]);
        $staff = User::factory()->create(['role' => 'supply_office', 'email_verified_at' => now()]);

        $this->actingAs($admin)->get(route('admin.users', ['edit_user' => $custodian->id]))->assertOk()
            ->assertSee('Organization Authorization Authority');
        $html = $this->actingAs($admin)->get(route('admin.users', ['edit_user' => $staff->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="org_authority"', $html);
    }
}
