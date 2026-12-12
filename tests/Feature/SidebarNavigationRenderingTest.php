<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIX-002-DEC11: every sidebar item renders exactly one decorative icon and one readable label,
 * Reservation History is listed once, and Logout shows its icon and label, for every role.
 */
class SidebarNavigationRenderingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, string> the sidebar's markup */
    private function sidebar(User $user, string $url): string
    {
        $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
        $start = strpos($html, 'id="dashboard-sidebar"');
        $this->assertNotFalse($start, 'Sidebar not rendered');
        $end = strpos($html, '</aside>', $start);

        return substr($html, $start, $end - $start);
    }

    /** @return array<int, array{label: string, icons: int, hidden: int}> */
    private function items(string $sidebar): array
    {
        preg_match('/<nav\b.*<\/nav>/s', $sidebar, $nav);
        preg_match_all('/<(a|button)\b[^>]*data-sidebar-close="true"[^>]*>(.*?)<\/\1>/s', $nav[0] ?? '', $matches);

        return array_map(static function (string $inner) {
            return [
                'label' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('/<span class="ml-auto[^"]*"[^>]*>.*?<\/span>/s', '', $inner))))),
                'icons' => substr_count($inner, '<svg'),
                'hidden' => preg_match_all('/<svg aria-hidden="true" focusable="false"/', $inner),
            ];
        }, $matches[2]);
    }

    private function assertWellFormed(array $items, array $expected): void
    {
        $labels = array_column($items, 'label');
        $this->assertSame($expected, $labels);
        foreach ($items as $item) {
            $this->assertSame(1, $item['icons'], "{$item['label']} must have exactly one icon");
            $this->assertSame(1, $item['hidden'], "{$item['label']} icon must be decorative (aria-hidden)");
            $this->assertStringNotContainsStringIgnoringCase('svg', $item['label']);
        }
        $this->assertSame(1, count(array_keys($labels, 'Reservation History', true)), 'Reservation History must appear once');
        $this->assertSame(count($labels), count(array_unique($labels)), 'No duplicate menu items');
    }

    public function test_igp_coordinator_sidebar_has_one_icon_and_label_per_item_and_no_duplicates(): void
    {
        $sidebar = $this->sidebar(User::factory()->create(['role' => 'igp']), route('igp.index'));

        $this->assertWellFormed($this->items($sidebar), [
            'New Inquiries', 'Approved Requests', 'Ongoing Coordination', 'Completed / Closed',
            'Calendar', 'Reservation History', 'Notifications', 'Account Settings', 'Logout',
        ]);
        foreach (['Reservation Management', 'Other', 'Notifications', 'Account'] as $section) {
            $this->assertStringContainsString('>' . $section . '</p>', $sidebar);
        }
        $this->assertStringContainsString('action="' . route('logout') . '"', $sidebar);
        $this->assertStringContainsString('data-sidebar-logout', $sidebar);
        $this->assertStringNotContainsString('Reservation Historysvg', strip_tags($sidebar));
    }

    public function test_active_state_is_kept(): void
    {
        $igp = User::factory()->create(['role' => 'igp']);
        $sidebar = $this->sidebar($igp, route('igp.index', ['section' => 'ongoing']));
        $this->assertMatchesRegularExpression('/<a href="[^"]*section=ongoing"[^>]*aria-current="page"/', $sidebar);

        $sidebar = $this->sidebar($igp, route('history.index'));
        $this->assertSame(1, preg_match_all('/aria-current="page"/', $sidebar));
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(route('history.index'), '/') . '"[^>]*aria-current="page"/', $sidebar);
    }

    public function test_other_roles_sidebars_stay_well_formed(): void
    {
        $cases = [
            [User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']), route('requestor.index')],
            [User::factory()->create(['role' => 'requestor', 'requestor_type' => 'faculty']), route('requestor.index')],
            [User::factory()->create(['role' => 'custodian-venue']), route('custodian.index')],
            [User::factory()->create(['role' => 'custodian-equipment']), route('custodian.index')],
            [User::factory()->create(['role' => 'supply_office']), route('supply-office.index')],
        ];

        foreach ($cases as [$user, $url]) {
            $items = $this->items($this->sidebar($user, $url));
            $labels = array_column($items, 'label');
            $this->assertContains('Reservation History', $labels, $user->role);
            $this->assertSame('Logout', end($labels), $user->role);
            $this->assertSame(1, count(array_keys($labels, 'Reservation History', true)), $user->role);
            foreach ($items as $item) {
                $this->assertSame(1, $item['icons'], "{$user->role}: {$item['label']}");
                $this->assertSame(1, $item['hidden'], "{$user->role}: {$item['label']}");
                $this->assertNotSame('', $item['label']);
            }
        }
    }
}
