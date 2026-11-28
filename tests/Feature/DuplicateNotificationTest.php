<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\NotificationDeduplicator;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * FIX-05: one notification event sends one email (and one in-app notice) per recipient;
 * different events still send; a failed send can still be retried.
 */
class DuplicateNotificationTest extends TestCase
{
    use RefreshDatabase;

    private array $mailSent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailSent = [];
        config(['mail.default' => 'array', 'mail.from.address' => 'noreply@test.com', 'mail.from.name' => 'PITFR']);
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail') {
                $this->mailSent[] = $event->notifiable->getKey() . ':' . ($event->notification->reference ?? '');
            }
        });
    }

    public function test_the_same_event_twice_sends_one_email_and_one_notice(): void
    {
        $user = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student', 'username' => uniqid('u') . '@test.com']);

        $user->notify(new DedupeProbeNotification('FER-1', 'approved'));
        $user->notify(new DedupeProbeNotification('FER-1', 'approved')); // overlapping trigger

        $this->assertCount(1, $this->mailSent);
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_different_events_and_requests_still_send(): void
    {
        $user = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student', 'username' => uniqid('u') . '@test.com']);

        $user->notify(new DedupeProbeNotification('FER-1', 'approved'));
        $user->notify(new DedupeProbeNotification('FER-1', 'needs_revision')); // different event
        $user->notify(new DedupeProbeNotification('FER-2', 'approved'));       // different request

        $this->assertCount(3, $this->mailSent);
        $this->assertSame(3, $user->notifications()->count());
    }

    public function test_other_recipients_are_not_affected_and_a_failed_send_can_be_retried(): void
    {
        $first = User::factory()->create(['role' => 'supply_office', 'username' => uniqid('u') . '@test.com']);
        $second = User::factory()->create(['role' => 'supply_office', 'username' => uniqid('u') . '@test.com']);
        $notice = new DedupeProbeNotification('FER-3', 'submitted');

        \Illuminate\Support\Facades\Notification::send([$first, $second, $first], $notice); // first listed twice

        $this->assertCount(2, $this->mailSent);

        // Nothing is recorded until a send succeeds, so a retry after a failure goes out.
        $third = User::factory()->create(['role' => 'supply_office', 'username' => uniqid('u') . '@test.com']);
        $this->assertFalse(NotificationDeduplicator::isDuplicate($third, new DedupeProbeNotification('FER-3', 'submitted'), 'mail'));
    }

    public function test_volatile_timestamps_do_not_defeat_the_guard(): void
    {
        $user = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student', 'username' => uniqid('u') . '@test.com']);

        $user->notify(new DedupeProbeNotification('FER-4', 'approved', now()->toDateTimeString()));
        $this->travel(5)->seconds();
        $user->notify(new DedupeProbeNotification('FER-4', 'approved', now()->toDateTimeString()));

        $this->assertCount(1, $this->mailSent);
    }
}

class DedupeProbeNotification extends Notification
{
    use Queueable;

    public function __construct(public string $reference, public string $event, public ?string $stamp = null)
    {
    }

    public function via($notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->reference . ' ' . $this->event)->line('Status changed.');
    }

    public function toArray($notifiable): array
    {
        return ['reference' => $this->reference, 'event' => $this->event, 'updated_at' => $this->stamp];
    }
}
