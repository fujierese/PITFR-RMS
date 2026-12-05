<?php

return [
    'final_approver_username' => env('PITFR_FINAL_APPROVER_USERNAME', 'asala@gmail.com'),
    // FIX-02-DEC: institution policy - proof of the organization position is required with an
    // organization authorization request.
    'org_authorization_evidence_required' => (bool) env('PITFR_ORG_AUTHORIZATION_EVIDENCE_REQUIRED', true),
    // D4: email domains that verify a student, faculty or staff account automatically.
    // FIX-06: one definition of a whole-day reservation's hours (8:00 AM - 5:00 PM).
    'whole_day_start' => '08:00',
    'whole_day_end' => '17:00',

    // FIX-05: an identical notification to the same recipient within this many seconds is skipped (0 = off).
    'notification_dedupe_seconds' => (int) env('PITFR_NOTIFICATION_DEDUPE_SECONDS', 120),

    'institutional_email_domains' => env('PITFR_INSTITUTIONAL_EMAIL_DOMAINS', 'pit.edu.ph'),
    // APR-14: review service levels for pending requests (hours a stage may wait).
    'review_sla' => [
        'reminder_after_hours' => (int) env('PITFR_REVIEW_REMINDER_HOURS', 48),
        'escalate_after_hours' => (int) env('PITFR_REVIEW_ESCALATE_HOURS', 96),
        'expire_when_start_passes' => (bool) env('PITFR_EXPIRE_UNAPPROVED_REQUESTS', true),
    ],
    // Additional Part 2: Activity Proposal deadlines and reminders (working days; weekends and
    // dates in the Holidays calendar are skipped). The 3-working-day default is a proposed standard, not fixed.
    'activity_proposal' => [
        'default_working_days_before' => (int) env('PITFR_PROPOSAL_DEADLINE_WORKING_DAYS', 3),
        'reminder_working_days_before' => [3, 1],
        'overdue_repeat_working_days' => (int) env('PITFR_PROPOSAL_OVERDUE_REPEAT_DAYS', 3),
    ],
    // Follow-up fixes: how many of each item a venue provides ("Provided with venue").
    'venue_provided_equipment_quantities' => [
        'Balay Alumni' => ['Chairs' => 50],
    ],
    // How notification emails are delivered: after_response (default, within seconds) or queue.
    'mail_delivery' => env('MAIL_DELIVERY', 'after_response'),
    'contact' => [
        'office' => 'Supply Office (Near PIT School Clinic)',
        'email' => 'pitsupplyoffice@gmail.com',
        'phone' => 'No contact number available',
        'address' => 'Evangelista St. Guiwan II, Palompon, Leyte, Philippines 6538',
    ],
];