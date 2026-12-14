<?php

namespace Tests\Feature;

use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use App\Notifications\NewFacilityRequestNotification;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\ReservationReminderNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\RequestStatusChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function createOverrideScenario(): array
    {
        $requester = User::factory()->create(['role' => 'requestor', 'requestor_type' => 'student']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        Venue::create([
            'name' => 'Conference Hall & Interaction Center (CHIC)',
            'custodian_id' => $venueCustodian->id,
        ]);

        $conflictingRequest = FacilityRequest::create([
            'control_number' => 'FER-2026-050',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Existing Seminar',
            'expected_participants' => 50,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
        ]);
        $conflictingRequest->syncRelationalItems();

        $urgentRequest = FacilityRequest::create([
            'control_number' => 'FER-2026-051',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Urgent Seminar',
            'expected_participants' => 50,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'venue' => ['Conference Hall & Interaction Center (CHIC)'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'institutional',
        ]);
        $urgentRequest->syncRelationalItems();

        return [$requester, $conflictingRequest, $urgentRequest];
    }

    public function test_override_notification_contains_override_reason_and_request_number(): void
    {
        [$requester, $conflictingRequest, $urgentRequest] = $this->createOverrideScenario();
        $adminUser = User::factory()->create(['role' => 'admin']);

        $this->actingAs($adminUser)
            ->post(route('supply-office.priority-override.submit'), [
                'urgent_request_id' => $urgentRequest->id,
                'conflicting_request_id' => $conflictingRequest->id,
                'override_reason' => 'Institutional urgency',
            ]);

        Notification::assertSentTo(
            $requester,
            RequestStatusChanged::class,
            function (RequestStatusChanged $notification, array $channels) use ($requester, $conflictingRequest): bool {
                $data = $notification->toArray($requester);

                return $data['status'] === 'needs_reschedule'
                    && str_contains($notification->toArray($requester)['notes'], 'Institutional urgency')
                    && $data['control_number'] === $conflictingRequest->control_number;
            }
        );
    }

    public function test_notification_failure_does_not_rollback_transaction(): void
    {
        [$requester, $conflictingRequest, $urgentRequest] = $this->createOverrideScenario();
        $adminUser = User::factory()->create(['role' => 'admin']);

        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('Notification failure'));

        $response = $this->actingAs($adminUser)
            ->post(route('supply-office.priority-override.submit'), [
                'urgent_request_id' => $urgentRequest->id,
                'conflicting_request_id' => $conflictingRequest->id,
                'override_reason' => 'Institutional urgency',
            ]);

        $response->assertRedirect(route('supply-office.index'));
        $this->assertSame('needs_reschedule', $conflictingRequest->fresh()->status);
        $this->assertSame('approved', $urgentRequest->fresh()->status);
    }

    public function test_approval_notification_uses_role_specific_wording(): void
    {
        $requester = User::factory()->create(['role' => 'requestor']);
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue']);
        $equipmentCustodian = User::factory()->create(['role' => 'custodian-equipment']);

        $request = FacilityRequest::create([
            'control_number' => 'FER-2026-099',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Approval Wording Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Main Hall'],
            'equipment' => ['Projector'],
            'equipment_quantities' => ['Projector' => 1],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
        ]);
        $request->syncRelationalItems();

        $requestorMessage = (new \App\Notifications\RequestStatusChanged($request, 'approved', '', $venueCustodian->name, $venueCustodian->name, [$equipmentCustodian->name], 'Supply Office'))->toArray($requester)['message'];
        $venueMessage = (new \App\Notifications\RequestStatusChanged($request, 'approved', '', $venueCustodian->name, $venueCustodian->name, [$equipmentCustodian->name], 'Supply Office'))->toArray($venueCustodian)['message'];
        $equipmentMessage = (new \App\Notifications\RequestStatusChanged($request, 'approved', '', $venueCustodian->name, $venueCustodian->name, [$equipmentCustodian->name], 'Supply Office'))->toArray($equipmentCustodian)['message'];

        $this->assertStringContainsString('Your request has been approved', $requestorMessage);
        $this->assertStringContainsString('facility portion', strtolower($venueMessage));
        $this->assertStringContainsString('equipment portion', strtolower($equipmentMessage));
    }

    public function test_return_notification_distinguishes_partial_and_fulfilled_status(): void
    {
        $requester = User::factory()->create(['role' => 'requestor']);
        $request = FacilityRequest::create([
            'control_number' => 'FER-2026-100',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Return Status Test',
            'expected_participants' => 20,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Main Hall'],
            'equipment' => ['Projector'],
            'equipment_quantities' => ['Projector' => 3],
            'requested_by_id' => $requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
            'equipment_returned_status' => 'partial',
            'equipment_return_damaged_quantity' => 2,
            'equipment_return_missing_quantity' => 1,
            'equipment_return_damage_remarks' => 'Screen damaged',
            'equipment_return_missing_remarks' => 'Cable missing',
        ]);
        $request->syncRelationalItems();

        $partialMessage = (new \App\Notifications\RequestStatusChanged($request, 'equipment_returned'))->toArray($requester)['message'];

        $request->update([
            'equipment_returned_status' => 'fulfilled',
            'equipment_return_damaged_quantity' => 0,
            'equipment_return_missing_quantity' => 0,
            'equipment_return_damage_remarks' => null,
            'equipment_return_missing_remarks' => null,
        ]);

        $fulfilledMessage = (new \App\Notifications\RequestStatusChanged($request, 'equipment_returned'))->toArray($requester)['message'];

        $this->assertStringContainsString('partial equipment return', strtolower($partialMessage));
        $this->assertStringContainsString('damaged', strtolower($partialMessage));
        $this->assertStringContainsString('missing', strtolower($partialMessage));
        $this->assertStringContainsString('all equipment has been accounted for', strtolower($fulfilledMessage));
    }

    public function test_notification_status_labels_are_human_readable_in_ui_messages(): void
    {
        $requester = User::factory()->create(['role' => 'requestor']);
        $request = FacilityRequest::create([
            'control_number' => 'FER-2026-104',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Readable Status Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Main Hall'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
        ]);
        $request->syncRelationalItems();

        $needsRevisionMessage = (new \App\Notifications\RequestStatusChanged($request, 'needs_revision', 'Needs revision before final approval.'))->toArray($requester)['message'];
        $venueApprovedMessage = (new \App\Notifications\RequestStatusChanged($request, 'venue_approved', ''))->toArray($requester)['message'];

        $this->assertStringContainsString('Needs revision', $needsRevisionMessage);
        $this->assertStringNotContainsString('Needs_revision', $needsRevisionMessage);
        $this->assertStringContainsString('Facility approved', $venueApprovedMessage);
        $this->assertStringNotContainsString('Venue_approved', $venueApprovedMessage);
    }

    public function test_notifications_page_formats_legacy_status_messages_and_titles(): void
    {
        $requestor = User::factory()->create(['role' => 'requestor', 'name' => 'Nick Requestor']);

        $requestor->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => RequestStatusChanged::class,
            'data' => [
                'status' => 'needs_revision',
                'activity' => "Mad Dog's Party Homie",
                'requestor_name' => 'Nick Requestor',
                'body' => 'Your request status has been updated to Needs_revision. Control No: FER-2026-695',
            ],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requestor->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => RequestStatusChanged::class,
            'data' => [
                'status' => 'venue_approved',
                'activity' => "Mad Dog's Party Homie",
                'requestor_name' => 'Nick Requestor',
                'body' => 'Your request status has been updated to Venue_approved. Control No: FER-2026-695',
            ],
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $requestor->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => RequestStatusChanged::class,
            'data' => [
                'status' => 'final_approved',
                'body' => 'Your request has been approved.',
            ],
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);

        $response = $this->actingAs($requestor)->get(route('notifications.index'));

        $response->assertOk()
            ->assertSee('Request Needs Revision')
            ->assertSee('Your request status has been updated to Needs Revision. Control No: FER-2026-695')
            ->assertSee('Request Facility Approved')
            ->assertSee('Your request status has been updated to Facility Approved. Control No: FER-2026-695')
            ->assertSee('Request Final Approved')
            ->assertSee('data-notification-icon="reschedule"', false)
            ->assertSee('data-notification-icon="venue"', false)
            ->assertSee('data-notification-icon="final-approval"', false)
            ->assertDontSee('Needs_revision')
            ->assertDontSee('Venue_approved');
    }

    public function test_request_and_security_notification_preferences_control_delivery_channels(): void
    {
        $user = User::factory()->create([
            'role' => 'requestor',
            'username' => 'requestor@example.test',
            'notification_preferences' => [
                'request_updates' => false,
                'security_alerts' => true,
            ],
        ]);
        $request = FacilityRequest::factory()->create(['requested_by_id' => $user->id]);

        $this->assertSame(['database', 'broadcast', 'mail'], (new RequestStatusChanged($request, 'approved'))->via($user));
        $this->assertSame(['database', 'mail'], (new NewFacilityRequestNotification($request))->via($user));
        $this->assertSame(['database', 'mail'], (new PasswordChangedNotification())->via($user));
        $this->assertSame([], (new ReservationReminderNotification($request, 'one_day_before', now()))->via($user));

        $user->notification_preferences = [
            'request_updates' => true,
            'security_alerts' => false,
        ];

        $this->assertSame(['database', 'broadcast', 'mail'], (new RequestStatusChanged($request, 'approved'))->via($user));
        $this->assertSame([], (new PasswordChangedNotification())->via($user));
        $this->assertSame(['mail'], (new ResetPasswordNotification('token'))->via($user));
    }

    public function test_new_request_notification_has_email_content_and_essential_updates_ignore_reminder_preference(): void
    {
        [$requester, , $request] = $this->createOverrideScenario();
        $custodian = User::factory()->create([
            'role' => 'custodian-venue',
            'username' => 'custodian@example.test',
            'notification_preferences' => ['request_updates' => false],
        ]);
        $notification = new NewFacilityRequestNotification($request);
        $mail = $notification->toMail($custodian);

        $this->assertSame(['database', 'mail'], $notification->via($custodian));
        $this->assertSame('New facility request: ' . $request->control_number, $mail->subject);
        $this->assertSame('Review request', $mail->actionText);
        $this->assertSame($requester->name, $notification->toArray($custodian)['requestor_name']);
    }

    public function test_reschedule_proposal_notifications_are_immediate_and_database_first(): void
    {
        $requester = User::factory()->create([
            'role' => 'requestor',
            'username' => 'requestor@example.test',
        ]);
        $request = FacilityRequest::factory()->create(['requested_by_id' => $requester->id]);
        $revision = $request->revisionHistories()->create([
            'revised_by_id' => User::factory()->create(['role' => 'admin'])->id,
            'old_start_date' => now()->addDay()->toDateString(),
            'old_end_date' => now()->addDay()->toDateString(),
            'old_start_time' => '09:00',
            'old_end_time' => '11:00',
            'old_venue' => ['Main Hall'],
            'new_start_date' => now()->addDays(2)->toDateString(),
            'new_end_date' => now()->addDays(2)->toDateString(),
            'new_start_time' => '10:00',
            'new_end_time' => '12:00',
            'new_venue' => ['Main Hall'],
            'revision_reason' => 'Schedule adjustment requested.',
            'status' => 'pending',
            'affected_user_ids' => [$requester->id],
            'responses' => [(string) $requester->id => 'pending'],
        ]);
        $notification = new \App\Notifications\ReservationRescheduleProposed($revision);

        $this->assertSame(['database', 'mail'], $notification->via($requester));
        // NTF-02: the in-app notice is delivered immediately; only the email is queued, after commit.
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldQueueAfterCommit::class, $notification);
        $this->assertSame('sync', $notification->viaConnections()['database']);
    }

    public function test_workflow_mail_is_skipped_for_invalid_addresses_without_suppressing_in_app_notice(): void
    {
        $user = User::factory()->create([
            'role' => 'requestor',
            'username' => 'invalid-address',
        ]);
        $request = FacilityRequest::factory()->create(['requested_by_id' => $user->id]);

        $this->assertSame(['database', 'broadcast'], (new RequestStatusChanged($request, 'approved'))->via($user));
    }

    public function test_notification_channel_failures_are_logged_with_recipient_and_channel_context(): void
    {
        $user = User::factory()->create(['role' => 'requestor', 'username' => 'requestor@example.test']);
        $request = FacilityRequest::factory()->create(['requested_by_id' => $user->id]);
        $notification = new RequestStatusChanged($request, 'approved');
        $exception = new \RuntimeException('SMTP unavailable');
        Log::spy();

        Event::dispatch(new NotificationFailed($user, $notification, 'mail', ['exception' => $exception]));

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $message === 'Notification delivery failed.'
                && $context['notification'] === RequestStatusChanged::class
                && $context['channel'] === 'mail'
                && $context['notifiable_id'] === $user->id
                && $context['exception'] === $exception);
    }

    public function test_password_change_security_alert_renders_without_request_metadata(): void
    {
        $user = User::factory()->create(['role' => 'requestor']);
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => PasswordChangedNotification::class,
            'data' => (new PasswordChangedNotification())->toArray($user),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('notifications.index'));

        $response->assertOk()
            ->assertSee('Password Changed')
            ->assertSee('Your PITFR-RMS account password was changed.')
            ->assertSee('data-notification-icon="security"', false)
            ->assertDontSee('Requestor:');
    }

    public function test_password_security_emails_use_flow_appropriate_copy_and_actions(): void
    {
        $user = User::factory()->create([
            'name' => 'PITFR Email Test',
            'username' => 'password-email-' . uniqid() . '@test.com',
            'password' => Hash::make('ExistingPassword123!'),
        ]);
        $resetMail = (new ResetPasswordNotification('reset-token'))->toMail($user);
        $passwordChangedMail = (new PasswordChangedNotification())->toMail($user);

        $this->assertSame('Reset Your PITFR-RMS Password', $resetMail->subject);
        $this->assertSame('Reset Password', $resetMail->actionText);
        $this->assertSame(route('password.reset', [
            'token' => 'reset-token',
            'email' => $user->username,
        ]), $resetMail->actionUrl);
        $this->assertContains(
            'You are receiving this email because we received a request to reset your PITFR-RMS account password.',
            $resetMail->introLines,
        );

        $this->assertSame('Request Password Reset', $passwordChangedMail->actionText);
        $this->assertSame(route('password.request'), $passwordChangedMail->actionUrl);
        $this->assertContains(
            'If you did not make this change, use the button below to request a password reset immediately.',
            $passwordChangedMail->introLines,
        );

        $newUser = User::factory()->create([
            'name' => 'New PITFR User',
            'username' => 'password-setup-' . uniqid() . '@test.com',
            'password' => null,
        ]);
        $setupMail = (new ResetPasswordNotification('setup-token'))->toMail($newUser);

        $this->assertSame('Set Up Your PITFR-RMS Password', $setupMail->subject);
        $this->assertSame('Set Password', $setupMail->actionText);
        $this->assertSame(route('password.reset', [
            'token' => 'setup-token',
            'email' => $newUser->username,
        ]), $setupMail->actionUrl);
        $this->assertContains(
            'A PITFR-RMS account has been created for you. Use the button below to set your password.',
            $setupMail->introLines,
        );
    }

    public function test_legacy_new_request_notification_shows_details_from_linked_request(): void
    {
        [$requester, $request] = $this->createOverrideScenario();
        $custodian = User::factory()->create(['role' => 'custodian-venue']);

        $custodian->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => NewFacilityRequestNotification::class,
            'data' => [
                'request_id' => $request->id,
                'status' => 'new_request',
                'title' => 'New Request Submitted',
                'body' => 'A new request is waiting for your verification.',
            ],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($custodian)->get(route('notifications.index'));

        $response->assertOk()
            ->assertSee('New Request Submitted')
            ->assertSee('data-notification-icon="new-request"', false)
            ->assertSee('A new request from ' . $requester->name . ' for "' . $request->name_of_activity . '" is waiting for your verification.')
            ->assertSee('Requestor: <strong>' . e($requester->name) . '</strong>', false)
            ->assertSee('Activity: <strong>' . e($request->name_of_activity) . '</strong>', false)
            ->assertSee('Control No: <strong>' . e($request->control_number) . '</strong>', false);
    }

    public function test_new_request_notification_shows_requestor_and_activity_without_resource_list(): void
    {
        [$requester, , $request] = $this->createOverrideScenario();
        $custodian = User::factory()->create(['role' => 'custodian-venue']);

        $data = (new NewFacilityRequestNotification($request))->toArray($custodian);

        $this->assertSame($requester->name, $data['requestor_name']);
        $this->assertSame($request->name_of_activity, $data['activity']);
        $this->assertStringContainsString($requester->name, $data['body']);
        $this->assertStringContainsString($request->name_of_activity, $data['body']);
        $this->assertArrayNotHasKey('resource', $data);
    }

    public function test_revision_notification_lists_old_and_new_schedule(): void
    {
        $requester = User::factory()->create(['role' => 'requestor']);
        $request = FacilityRequest::create([
            'control_number' => 'FER-2026-101',
            'date_requested' => now()->toDateString(),
            'department' => 'IT Department',
            'name_of_activity' => 'Reschedule Test',
            'expected_participants' => 20,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'venue' => ['Main Hall'],
            'equipment' => [],
            'equipment_quantities' => [],
            'requested_by_id' => $requester->id,
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'priority' => 'regular',
        ]);
        $request->syncRelationalItems();

        $message = (new \App\Notifications\ReservationRevised(
            $request,
            ['start_date' => now()->addDay()->toDateString(), 'start_time' => '09:00', 'end_time' => '11:00', 'venue' => ['Main Hall']],
            ['start_date' => now()->addDays(2)->toDateString(), 'start_time' => '10:00', 'end_time' => '12:00', 'venue' => ['Main Hall']],
            'Venue conflict',
            'Supply Office',
            true,
            false,
            'Room already occupied'
        ))->toDatabase($requester)['message'];

        $this->assertStringContainsString('Previous schedule', $message);
        $this->assertStringContainsString('New schedule', $message);
        $this->assertStringContainsString('09:00', $message);
        $this->assertStringContainsString('10:00', $message);
    }

    public function test_notifications_index_does_not_auto_mark_everything_as_read(): void
    {
        $user = User::factory()->create(['role' => 'requestor']);

        DB::table('notifications')->insert([
            [
                'id' => (string) Str::uuid(),
                'type' => \App\Notifications\RequestStatusChanged::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => json_encode([
                    'request_id' => 1,
                    'control_number' => 'FER-2026-102',
                    'activity' => 'Unread Test',
                    'status' => 'approved',
                    'message' => 'Your request has been approved',
                ]),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => (string) Str::uuid(),
                'type' => \App\Notifications\RequestStatusChanged::class,
                'notifiable_type' => User::class,
                'notifiable_id' => $user->id,
                'data' => json_encode([
                    'request_id' => 2,
                    'control_number' => 'FER-2026-103',
                    'activity' => 'Unread Test 2',
                    'status' => 'rejected',
                    'message' => 'Your request has been rejected',
                ]),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->actingAs($user)->get(route('notifications.index'));

        $response->assertOk();
        $this->assertSame(2, $user->fresh()->unreadNotifications()->count());
    }
}
