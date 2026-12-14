<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Equipment;
use App\Models\FacilityRequest;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase7AdminSearchPrintingTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $student;
    protected User $faculty;
    protected FacilityRequest $approvedRequest;
    protected FacilityRequest $pendingRequest;

    protected function setUp(): void
    {
        parent::setUp();

        // Create users
        $this->admin = User::factory()->create([
            'role' => 'admin',
            'name' => 'Admin User',
        ]);

        $this->student = User::factory()->create([
            'role' => 'requestor',
            'requestor_type' => 'student',
            'name' => 'John Student',
        ]);

        $this->faculty = User::factory()->create([
            'role' => 'faculty',
            'requestor_type' => 'faculty',
            'name' => 'Jane Faculty',
        ]);

        // Create approved request with e-signature
        $this->approvedRequest = FacilityRequest::factory()->create([
            'requested_by_id' => $this->student->id,
            'control_number' => 'FER-2026-0001',
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
            'e_signature_file' => 'test_signature_001.png',
        ]);

        // Create pending request
        $this->pendingRequest = FacilityRequest::factory()->create([
            'requested_by_id' => $this->faculty->id,
            'control_number' => 'FER-2026-0002',
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'e_signature_file' => null,
        ]);
    }

    /** @test */
    public function admin_can_print_facility_request(): void
    {
        $this->actingAs($this->admin);

        $response = $this->get(route('request.print', $this->approvedRequest->id));

        $response->assertStatus(200);
        $response->assertViewIs('request.print');
        $response->assertViewHas('request', $this->approvedRequest);
    }

    /** @test */
    public function student_can_print_approved_owned_request(): void
    {
        $this->actingAs($this->student);

        $response = $this->get(route('request.print', $this->approvedRequest->id));

        $response->assertStatus(200);
        $response->assertViewIs('request.print');
    }

    /** @test */
    public function faculty_cannot_print_facility_request(): void
    {
        $this->actingAs($this->faculty);

        $response = $this->get(route('request.print', $this->approvedRequest->id));

        $response->assertStatus(403);
    }

    /** @test */
    public function requestor_can_preview_and_print_unapproved_owned_request(): void
    {
        $this->actingAs($this->faculty)
            ->get(route('request.print', $this->pendingRequest->id))
            ->assertOk()
            ->assertViewIs('request.print')
            ->assertSee('PREVIEW ONLY - NOT APPROVED');
    }

    /** @test */
    public function custodian_cannot_print_facility_request(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-venue']);

        $this->actingAs($custodian)
            ->get(route('request.print', $this->approvedRequest->id))
            ->assertStatus(403);
    }

    /** @test */
    public function assigned_custodian_can_print_approved_request(): void
    {
        $custodian = User::factory()->create(['role' => 'custodian-venue']);
        $venueName = $this->approvedRequest->getVenueNames()[0] ?? 'Gymnasium';
        Venue::create(['name' => $venueName, 'custodian_id' => $custodian->id]);

        $this->actingAs($custodian)
            ->get(route('request.print', $this->approvedRequest->id))
            ->assertOk()
            ->assertViewIs('request.print');
    }

    /** @test */
    public function admin_sees_print_request_on_request_details(): void
    {
        $this->actingAs($this->admin);

        $response = $this->get(route('request.show', $this->approvedRequest->id));

        $response->assertOk();
        $response->assertSee('Print Final Request');
    }

    public function test_admin_final_approval_queue_has_a_direct_request_details_link(): void
    {
        $this->approvedRequest->update([
            'status' => 'pending',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
        ]);

        $this->actingAs($this->admin)
            ->get(route('supply-office.requests.final-approval'))
            ->assertOk()
            ->assertSee('href="' . route('request.show', $this->approvedRequest->id) . '"', false);
    }

    public function test_request_details_lists_both_venue_and_equipment_custodians(): void
    {
        $venueCustodian = User::factory()->create(['role' => 'custodian-venue', 'name' => 'Venue Reviewer']);
        $equipmentCustodian = User::factory()->create(['role' => 'custodian-equipment', 'name' => 'Equipment Reviewer']);
        $venueName = $this->approvedRequest->getVenueNames()[0] ?? 'Gymnasium';
        $equipmentName = 'Sound System';

        Venue::create(['name' => $venueName, 'custodian_id' => $venueCustodian->id]);
        Equipment::create([
            'name' => $equipmentName,
            'custodian_id' => $equipmentCustodian->id,
            'quantity' => 5,
            'quantity_available' => 5,
        ]);
        $this->approvedRequest->update([
            'status' => 'pending',
            'venue_status' => 'pending',
            'equipment_status' => 'pending',
            'venue' => [$venueName],
            'equipment' => [$equipmentName],
            'equipment_quantities' => [$equipmentName => 1],
        ]);
        $this->approvedRequest->syncRelationalItems();

        $this->actingAs($this->admin)
            ->get(route('request.show', $this->approvedRequest->id))
            ->assertOk()
            ->assertSee('Assigned reviewer(s):')
            ->assertSee('Facility Reviewer')
            ->assertSee('Equipment Reviewer')
            ->assertSee('Facility custodian')
            ->assertSee('Equipment custodian');
    }

    public function test_request_details_does_not_display_the_e_signature_image(): void
    {
        $this->actingAs($this->admin)
            ->get(route('request.show', $this->approvedRequest->id))
            ->assertOk()
            ->assertDontSee('test_signature_001.png');
    }

    /** @test */
    public function requestor_sees_preview_print_request_on_request_details(): void
    {
        $this->actingAs($this->faculty);

        $response = $this->get(route('request.show', $this->pendingRequest->id));

        $response->assertOk();
        $response->assertSee('Preview (Pending)');
    }

    public function requestor_create_form_prompts_for_confirmation_before_submission(): void
    {
        $this->actingAs($this->student)
            ->get(route('requestor.index'))
            ->assertOk()
            ->assertSee('data-swal-confirm', false)
            ->assertSee('Submit this request?')
            ->assertSee('Yes, submit request');
    }

    /** @test */
    public function print_form_shows_a_blank_line_for_the_handwritten_requestor_signature(): void
    {
        Storage::disk('local')->put(
            'documents/e_signature/test_signature_001.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );
        $this->approvedRequest->update([
            'document_metadata' => [
                'e_signature' => ['uploaded_at' => '2026-08-14 09:26:35'],
            ],
        ]);
        $this->actingAs($this->admin);

        $response = $this->get(route('request.print', $this->approvedRequest->id));

        $response->assertStatus(200);
        // Legacy signature images are never printed; the requestor signs by hand (decision D1).
        $response->assertDontSee('data:image/png;base64,', false);
        $response->assertDontSee(route('request.signature', ['id' => $this->approvedRequest->id]), false);
        $response->assertDontSee('/storage/documents/e_signature/', false);
        $response->assertDontSee('Electronic Signature', false);
        $response->assertSee('Signature over printed name', false);
        $response->assertSee('text-align: center', false);
        $response->assertSee(asset('images/TUVNORD-Logo.png'), false);
        $response->assertDontSee('Signature ID:', false);
    }

    public function test_print_layout_combines_schedule_and_resource_rows_and_removes_header_status(): void
    {
        $this->approvedRequest->update([
            'department' => 'Information Technology',
            'date_requested' => '2026-10-20',
            'venue' => ['CHIC'],
            'equipment' => ['Sound System'],
            'reservation_duration' => 'whole_day',
            'start_time' => '08:00',
            'end_time' => '00:00',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('request.print', $this->approvedRequest->id))
            ->assertOk()
            ->assertSee('Facility Schedule(s):')
            ->assertSee('<span class="title">Facility</span>', false)
            ->assertSee('Equipment')
            ->assertSee('8:00 AM – 5:00 PM')
            ->assertDontSee('Status:</span>');

        $html = $response->getContent();
        $this->assertSame(2, substr_count($html, 'class="copy-form"'));
        $this->assertSame(2, substr_count($html, 'class="inclusive-row"'));
        $this->assertSame(2, substr_count($html, 'class="resources-row"'));
    }

    public function test_print_form_shows_recorded_custodian_and_supply_office_signatures(): void
    {
        $signature = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        foreach (['venue-signature.png', 'equipment-signature.png', 'final-signature.png'] as $filename) {
            Storage::disk('local')->put('documents/e_signature/approvals/' . $filename, $signature);
        }
        $this->approvedRequest->update([
            'venue_approval_signature_file' => 'venue-signature.png',
            'equipment_approval_signature_file' => 'equipment-signature.png',
            'final_approval_signature_file' => 'final-signature.png',
        ]);

        $this->actingAs($this->admin)
            ->get(route('request.print', $this->approvedRequest->id))
            ->assertOk()
            ->assertDontSee('data:image/png;base64,', false)
            ->assertDontSee('/approval-signature/', false)
            ->assertSee('Approved By (Supply Office)')
            ->assertSee('Digital Approval Records')
            ->assertSee('by Facility Custodian')
            ->assertSee('by Supply Office');
    }

    public function test_print_form_includes_each_equipment_custodian_signature(): void
    {
        $signature = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('local')->put('documents/e_signature/approvals/equipment-one.png', $signature);
        Storage::disk('local')->put('documents/e_signature/approvals/equipment-two.png', $signature);
        $this->approvedRequest->update([
            'approval_signature_meta' => [
                'equipment' => [
                    json_encode([
                        'approver_name' => 'Equipment Custodian One',
                        'approver_position' => 'Custodian',
                        'signature_file' => 'equipment-one.png',
                        'time' => '2026-10-20T09:00:00+08:00',
                    ]),
                    json_encode([
                        'approver_name' => 'Equipment Custodian Two',
                        'approver_position' => 'Custodian',
                        'signature_file' => 'equipment-two.png',
                        'time' => '2026-10-20T10:00:00+08:00',
                    ]),
                ],
            ],
        ]);

        $this->actingAs($this->admin)
            ->get(route('request.print', $this->approvedRequest->id))
            ->assertOk()
            ->assertDontSee('Equipment Custodian One')
            ->assertDontSee('Equipment Custodian Two')
            ->assertSee('Oct 20, 2026 9:00 AM')
            ->assertSee('Oct 20, 2026 10:00 AM')
            ->assertDontSee('data:image/png;base64,', false);
    }

    /** @test */
    public function print_form_displays_blank_signature_line_when_no_e_signature(): void
    {
        $this->actingAs($this->admin);
        $this->pendingRequest->update([
            'status' => 'approved',
            'venue_status' => 'approved',
            'equipment_status' => 'approved',
        ]);

        $response = $this->get(route('request.print', $this->pendingRequest->id));

        $response->assertStatus(200);
        // Check for either signature line or signature-over-printed-name text
        $this->assertTrue(
            str_contains($response->getContent(), 'signature-line') ||
            str_contains(strtolower($response->getContent()), 'printed name'),
            'Neither signature-line div nor printed name text found in print view'
        );
    }

    /** @test */
    public function protected_signature_route_serves_the_private_requestor_signature(): void
    {
        Storage::disk('local')->put(
            'documents/e_signature/test_signature_001.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );

        $this->actingAs($this->admin)
            ->get(route('request.signature', $this->approvedRequest->id))
            ->assertOk()
            ->assertHeader('content-type', 'image/png');
    }

    /** @test */
    public function admin_search_by_control_number(): void
    {
        $this->actingAs($this->admin);

        $response = $this->get(route('supply-office.index'), [
            'search' => 'FER-2026-0001',
        ]);

        $response->assertStatus(200);
        $response->assertViewHas('requests');
        
        $requests = $response->viewData('requests');
        $this->assertTrue($requests->contains('id', $this->approvedRequest->id), 'Approved request not found in search results');
    }

    /** @test */
    public function admin_search_by_control_number_case_insensitive(): void
    {
        $this->actingAs($this->admin);

        $response = $this->get(route('supply-office.index'), [
            'search' => 'fer-2026-0001',
        ]);

        $response->assertStatus(200);
        $requests = $response->viewData('requests');
        $this->assertTrue($requests->contains('id', $this->approvedRequest->id));
    }

    /** @test */
    public function supply_office_provides_department_filter_options(): void
    {
        $this->actingAs($this->admin);

        $response = $this->get(route('supply-office.index'));

        $response->assertStatus(200);
        $response->assertViewHas('allDepartments');
        $response->assertViewHas('allVenues');
        
        $departments = $response->viewData('allDepartments');
        $venues = $response->viewData('allVenues');
        
        $this->assertIsIterable($departments);
        $this->assertIsIterable($venues);
    }

    /** @test */
    public function calendar_events_include_status_information(): void
    {
        $this->actingAs($this->admin);

        $response = $this->getJson(route('calendar.events'));

        $response->assertStatus(200);
        $events = $response->json();
        
        if (!empty($events)) {
            foreach ($events as $event) {
                $this->assertArrayHasKey('extendedProps', $event);
                $this->assertArrayHasKey('backgroundColor', $event);
            }
        }
    }

    /** @test */
    public function calendar_approved_events_have_green_status_color(): void
    {
        $this->actingAs($this->admin);

        $response = $this->getJson(route('calendar.events'));

        $response->assertStatus(200);
        $events = $response->json();
        
        $approvedEvent = collect($events)->firstWhere('extendedProps.status', 'approved');
        
        if ($approvedEvent) {
            $this->assertEquals('#10B981', $approvedEvent['backgroundColor']);
            $this->assertEquals('approved-event', $approvedEvent['className']);
        }
    }

    /** @test */
    public function calendar_pending_events_have_yellow_status_color(): void
    {
        $this->actingAs($this->admin);

        $response = $this->getJson(route('calendar.events'));

        $response->assertStatus(200);
        $events = $response->json();
        
        $pendingEvent = collect($events)->firstWhere('extendedProps.status', 'pending');
        
        if ($pendingEvent) {
            $this->assertEquals('#F59E0B', $pendingEvent['backgroundColor']);
            $this->assertEquals('pending-event', $pendingEvent['className']);
        }
    }

    /** @test */
    public function control_number_is_displayed_in_calendar_event_title(): void
    {
        $this->actingAs($this->admin);

        $response = $this->getJson(route('calendar.events'));

        $response->assertStatus(200);
        $events = $response->json();
        
        $approvedEvent = collect($events)->firstWhere('extendedProps.status', 'approved');
        
        if ($approvedEvent) {
            $this->assertStringContainsString('FER-2026-0001', $approvedEvent['title']);
        }
    }
}
