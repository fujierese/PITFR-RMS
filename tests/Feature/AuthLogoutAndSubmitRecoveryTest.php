<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * FIX-04: login, logout and reservation submission keep working on the first attempt,
 * including when the web host's security check reloads a POST as a GET; security
 * (POST + CSRF logout, role dashboards, no cached pages after logout) is unchanged.
 */
class AuthLogoutAndSubmitRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes): User
    {
        return User::factory()->create($attributes + [
            'username' => 'u' . uniqid() . '@test.com',
            'password' => Hash::make('Password12345!'),
            'email_verified_at' => now(),
        ]);
    }

    public function test_each_role_logs_in_on_the_first_attempt_and_reaches_its_dashboard(): void
    {
        $roles = [
            ['role' => 'requestor', 'requestor_type' => 'student'],
            ['role' => 'custodian-venue'],
            ['role' => 'custodian-equipment'],
            ['role' => 'supply_office'],
            ['role' => 'admin', 'username' => config('pitfr.final_approver_username')],
            ['role' => 'igp'],
        ];
        foreach ($roles as $attributes) {
            $user = $this->user($attributes);
            $response = $this->post(route('login'), ['email' => $user->username, 'password' => 'Password12345!']);
            $response->assertRedirect($user->getDashboardRoute());
            $this->assertAuthenticatedAs($user);
            $this->get($user->getDashboardRoute())->assertOk();

            $this->post(route('logout'))->assertRedirect(route('login'));
            $this->assertGuest();
        }

        // Wrong credentials still show the login error.
        $user = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->post(route('login'), ['email' => $user->username, 'password' => 'wrong'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_a_logout_reloaded_as_get_signs_out_through_post_and_csrf(): void
    {
        $user = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);

        $page = $this->actingAs($user)->get('/logout');
        $page->assertOk()->assertSee('Signing you out')->assertSee('action="' . route('logout') . '"', false)->assertSee('name="_token"', false);
        $this->assertAuthenticatedAs($user, 'web'); // a GET never logs out by itself

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get('/logout')->assertRedirect(route('login'));

        // Pages seen while signed in are not kept for the Back button.
        $other = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->assertStringContainsString('no-store', (string) $this->actingAs($other)->get(route('requestor.index'))->headers->get('Cache-Control'));
        $this->post(route('logout'));
        $this->get(route('requestor.index'))->assertRedirect(route('login'));
    }

    public function test_a_reservation_submission_reloaded_as_get_returns_to_the_form(): void
    {
        $user = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);

        $this->actingAs($user)->get('/requestor/store')
            ->assertRedirect(route('requestor.index', ['tab' => 'create']))
            ->assertSessionHas('warning');
        $this->assertDatabaseCount('facility_requests', 0);
    }

    public function test_other_post_only_pages_show_a_friendly_page_instead_of_oops(): void
    {
        $user = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);

        $this->actingAs($user)->get('/notifications/read-all')
            ->assertStatus(405)
            ->assertSee('This action needs to be sent again')
            ->assertDontSee('Oops! An Error Occurred');
    }

    public function test_the_loading_screen_is_ours_and_only_on_marked_forms(): void
    {
        $login = $this->get(route('login'))->assertOk()->getContent();
        $this->assertStringContainsString('Preparing your experience', $login);
        $this->assertStringContainsString('id="loginForm"', $login);
        $this->assertMatchesRegularExpression('/id="loginForm"\s+data-page-loader/', $login);
        $this->assertStringNotContainsString('being verified', $login);

        $user = $this->user(['role' => 'requestor', 'requestor_type' => 'student']);
        $page = $this->actingAs($user)->get(route('requestor.index', ['tab' => 'create']))->assertOk()->getContent();
        $this->assertStringContainsString('id="pitfr-page-loader"', $page);
        $this->assertMatchesRegularExpression('/id="request-form"[^>]*data-page-loader/', $page);
        $this->assertMatchesRegularExpression('/action="' . preg_quote(route('logout'), '/') . '"[^>]*data-page-loader/', $page);
    }
}
