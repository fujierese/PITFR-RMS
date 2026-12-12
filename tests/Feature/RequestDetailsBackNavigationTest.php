<?php

namespace Tests\Feature;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Support\BackNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PITFR-FIX-001-DEC11: the Request Details Back button returns to the listing page (and
 * its tab, search, filters and page) the user came from, safely and per role.
 */
class RequestDetailsBackNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $venueCustodian;

    private User $supply;

    private FacilityRequest $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        $this->supply = User::factory()->create(['role' => 'supply_office']);
        Venue::create(['name' => 'Gymnasium', 'custodian_id' => $this->venueCustodian->id, 'is_active' => true]);
        $this->request = FacilityRequest::create([
            'control_number' => 'BACK-0001', 'date_requested' => now()->toDateString(), 'department' => 'CS',
            'name_of_activity' => 'Back Navigation Event', 'expected_participants' => 10,
            'start_date' => now()->addDays(10)->toDateString(), 'end_date' => now()->addDays(10)->toDateString(),
            'start_time' => '09:00', 'end_time' => '11:00', 'venue' => ['Gymnasium'], 'equipment' => [], 'equipment_quantities' => [],
            'requested_by_id' => $this->student->id, 'status' => 'pending', 'venue_status' => 'pending',
        ]);
    }

    private function backHref(string $html): string
    {
        $this->assertMatchesRegularExpression('/<a href="([^"]+)" data-back-link/', $html);
        preg_match('/<a href="([^"]+)" data-back-link/', $html, $m);

        return html_entity_decode($m[1]);
    }

    private function details(User $user, array $query = [], array $headers = []): string
    {
        return $this->actingAs($user)->withHeaders($headers)
            ->get(route('request.show', ['id' => $this->request->id] + $query))
            ->assertOk()->getContent();
    }

    public function test_listing_links_carry_their_page_context(): void
    {
        $this->assertSame(route('request.show', ['id' => 7]), BackNavigation::detailsUrl(7), 'Outside a listing page the plain details URL is used.');
        $past = FacilityRequest::create([
            'control_number' => 'BACK-PAST', 'date_requested' => now()->subDays(6)->toDateString(), 'department' => 'CS',
            'name_of_activity' => 'Past Back Event', 'expected_participants' => 10,
            'start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->subDays(2)->toDateString(),
            'start_time' => '09:00', 'end_time' => '11:00', 'venue' => ['Gymnasium'], 'equipment' => [], 'equipment_quantities' => [],
            'requested_by_id' => $this->student->id, 'status' => 'approved',
        ]);
        $html = $this->actingAs($this->student)
            ->get(route('history.index', ['search' => 'Past', 'sort' => 'oldest']))->assertOk()->getContent();
        $expected = e(route('request.show', ['id' => $past->id, 'from' => '/history?search=Past&sort=oldest']));
        $this->assertStringContainsString($expected, $html);

    }

    public function test_back_returns_to_the_originating_listing_with_its_tab_search_filters_and_page(): void
    {
        // Supply Office: Pending Requests, with search and page.
        $from = '/supply-office/requests/pending?search=Back&priority=urgent&page=2';
        $html = $this->details($this->supply, ['from' => $from]);
        $this->assertSame(url($from), $this->backHref($html));
        $this->assertStringContainsString('Back to Pending Requests', $html);

        // Venue Custodian: the dashboard listing they opened it from.
        $html = $this->details($this->venueCustodian, ['from' => '/custodian/dashboard?filter=pending&search=Gym']);
        $this->assertSame(url('/custodian/dashboard?filter=pending&search=Gym'), $this->backHref($html));

        // Requestor: My Requests tab with its filters.
        $html = $this->details($this->student, ['from' => '/requestor/dashboard?tab=requests&status=pending&page=3']);
        $this->assertSame(url('/requestor/dashboard?tab=requests&status=pending&page=3'), $this->backHref($html));
        $this->assertStringContainsString('Back to My Requests', $html);
    }

    public function test_refresh_and_redirects_keep_the_origin_and_a_same_site_referer_works(): void
    {
        $from = '/supply-office/requests/pending?search=Back';
        $this->details($this->supply, ['from' => $from]);
        // Refresh / redirect after an action: no "from", the referer is the details page itself.
        $html = $this->details($this->supply, [], ['referer' => route('request.show', $this->request->id)]);
        $this->assertSame(url($from), $this->backHref($html));

        // Calendar pop-up or notification: same-site referer of a listing page.
        $html = $this->details($this->supply, [], ['referer' => url('/history?year=2026')]);
        $this->assertSame(url('/history?year=2026'), $this->backHref($html));
    }

    public function test_direct_access_uses_a_role_appropriate_fallback(): void
    {
        $this->assertSame(route('requestor.index', ['tab' => 'requests']), $this->backHref($this->details($this->student)));
        $this->assertSame(route('custodian.index'), $this->backHref($this->details($this->venueCustodian)));
        $this->assertSame(route('supply-office.index'), $this->backHref($this->details($this->supply)));

        $igp = User::factory()->create(['role' => 'igp']);
        $outsider = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'outsider']);
        $this->request->forceFill(['requested_by_id' => $outsider->id, 'outsider_stage' => 'custodian_review'])->save();
        $this->assertSame(route('igp.index'), $this->backHref($this->details($igp)));
    }

    public function test_unsafe_or_unauthorized_origins_are_ignored(): void
    {
        $fallback = route('requestor.index', ['tab' => 'requests']);
        foreach ([
            'https://evil.example.com/requestor/dashboard',
            '//evil.example.com/requestor/dashboard',
            '/\\evil.example.com',
            'javascript:alert(1)',
            '/logout',                              // not a listing page
            '/supply-office/requests/pending',      // the student may not open it
            '/request/' . $this->request->id,       // the details page itself
            '/no-such-page',
        ] as $candidate) {
            $html = $this->details($this->student, ['from' => $candidate], ['referer' => 'https://evil.example.com/x']);
            $this->assertSame($fallback, $this->backHref($html), $candidate);
        }

        // A custodian cannot be sent to Supply Office pages either.
        $this->assertNull(BackNavigation::validate('/supply-office/dashboard', request(), $this->venueCustodian));
        $this->assertNotNull(BackNavigation::validate('/supply-office/dashboard', request(), $this->supply));
    }

    public function test_authorization_is_unchanged(): void
    {
        $other = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $this->actingAs($other)->get(route('request.show', ['id' => $this->request->id, 'from' => '/requestor/dashboard?tab=requests']))->assertForbidden();
        $this->actingAs($this->student)->get(route('supply-office.requests.pending'))->assertForbidden();
    }
}
