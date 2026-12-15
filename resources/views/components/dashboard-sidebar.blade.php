@props(['user' => Auth::user()])

@php
    $currentRoute = request()->route()?->getName();
    $activeTab = request()->query('tab');
    $dashboardRoute = $user?->getDashboardRoute() ?? route('home');
    $calendarRoute = route('calendar.index');
    $calendarRouteName = 'calendar.index';
    $notificationCount = $user ? $user->unreadNotifications()->count() : 0;
    $meaningfulValue = static function ($value): ?string {
        $value = trim((string) ($value ?? ''));

        return $value === '' || in_array(strtolower($value), ['n/a', 'na', 'null', 'undefined', 'none'], true)
            ? null
            : $value;
    };
    $displaySuffix = $meaningfulValue($user?->suffix);
    $displayNameParts = array_values(array_filter([
        $meaningfulValue($user?->first_name),
        $meaningfulValue($user?->middle_name),
        $meaningfulValue($user?->surname),
    ]));
    $displayName = $displayNameParts !== []
        ? implode(' ', $displayNameParts) . ($displaySuffix ? ' ' . $displaySuffix : '')
        : trim((string) preg_replace('/\s+(?:n\/a|na|null|undefined|none)$/i', '', (string) ($user?->name ?? 'Guest')));
    $displayPosition = $meaningfulValue($user?->position);
    $displayContext = $user?->role_label ?? 'Requestor';
    $isStudentRepresentative = $user?->role === 'requestor' && $user?->requestor_type === 'student';
    $isStaffAccount = $user?->role === 'requestor' && $user?->requestor_type === 'staff';

    if ($isStudentRepresentative) {
        $displayContext = $meaningfulValue($user->studentOrganizations()->first()?->name) ?? 'Student Organization';
        if ($displayPosition === null || strcasecmp($displayPosition, 'Student Organization') === 0) {
            $displayPosition = 'Student Representative';
        }
    } elseif ($isStaffAccount) {
        $displayContext = 'Staff';
        if ($displayPosition !== null && strcasecmp($displayPosition, 'Staff') === 0) {
            $displayPosition = null;
        }
    } elseif ($user && ($user->isStudentOrganization() || $user->studentOrganizations()->exists())) {
        $displayContext = $meaningfulValue($user->studentOrganizations()->first()?->name) ?? $meaningfulValue($user->office_or_organization) ?? $displayContext;
    } elseif ($user && ($user->isFaculty() || $user->role === 'faculty')) {
        $displayContext = $meaningfulValue($user->departmentRecord?->name) ?? $meaningfulValue($user->department) ?? $displayContext;
    }
    if ($user && $user->isCustodian()) {
        $assignedResource = $meaningfulValue($user->assignedCustodianResourceLabel());
        $displayIdentity = ($assignedResource ?? 'No assigned resource') . ' — ' . ($user->role_label ?? 'Custodian');
    } elseif ($user && $user->role === 'requestor' && in_array($user->requestor_type, ['student', 'student_organization', 'faculty', 'staff', 'outsider'], true)) {
        // A.1: "[Organization (student orgs, outsiders) / Department or office (faculty, staff)] — [Role type]".
        $departmentName = $meaningfulValue($user->departmentRecord?->name) ?? $meaningfulValue($user->department);
        $organizationName = $meaningfulValue($user->studentOrganizations()->first()?->name) ?? $meaningfulValue($user->office_or_organization);
        [$identityPlace, $defaultRole] = match ($user->requestor_type) {
            'student', 'student_organization' => [$organizationName ?? $departmentName, $organizationName ? 'Student Representative' : 'Student'],
            'faculty' => [$departmentName, 'Faculty'],
            'staff' => [$meaningfulValue($user->office_or_organization) ?? $departmentName, 'Staff'],
            'outsider' => [$meaningfulValue($user->office_or_organization), 'Outsider'],
        };
        // The person's own position (e.g. President, Department Chair) is the role type;
        // generic category words fall back to the default for the account type.
        $genericPositions = ['student', 'student organization', 'faculty', 'staff', 'external partner', 'outsider', 'other'];
        $identityRole = $displayPosition !== null && ! in_array(strtolower($displayPosition), $genericPositions, true)
            ? $displayPosition
            : $defaultRole;
        $displayIdentity = $identityPlace ? $identityPlace . ' — ' . $identityRole : $identityRole;
    } else {
        $displayIdentity = $displayContext . ($displayPosition ? ' — ' . $displayPosition : '');
    }

    if ($user?->isAdmin()) {
        $calendarRoute = route('supply-office.calendar');
        $calendarRouteName = 'supply-office.calendar';
    }

    $navigation = [];
    $activeKey = null;

    if ($user) {
        if ($user->isAdmin()) {
            $navigation[] = [
                'section' => 'Overview',
                'type' => 'section-header',
            ];

            // Dashboard (Unified Admin/Supply Office)
            $navigation[] = [
                'key' => 'dashboard',
                'label' => 'Dashboard',
                'route' => $dashboardRoute,
                'route_name' => 'supply-office.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l9-9 9 9v9a2 2 0 01-2 2H5a2 2 0 01-2-2v-9z"/></svg>',
            ];

            $queueIcons = [
                'all' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>',
                'pending' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
                'rescheduling' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
                'revision' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>',
                'confirmed' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>',
                'final_approval' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>',
                'approved' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
            ];
            $queueCounts = \App\Support\ReservationQueues::counts($user);
            // FIX-02: one Reservation Management group; Rejected Requests is no longer listed.
            $navigation[] = [
                'section' => 'Reservation Management',
                'type' => 'section-header',
            ];
            $supplyRoutes = [
                'pending' => ['pending-requests', 'supply-office.requests.pending'],
                'rescheduling' => ['for-rescheduling', 'supply-office.requests.needs-reschedule'],
                'revision' => ['for-revision', 'supply-office.requests.revision'],
                'confirmed' => ['confirmed-requests', 'supply-office.requests.confirmed'],
                'final_approval' => ['final-approval', 'supply-office.requests.final-approval'],
                'approved' => ['final-approved-activities', 'supply-office.requests.approved'],
            ];
            foreach (\App\Support\ReservationQueues::listsFor($user) as $queue) {
                $navigation[] = [
                    'key' => $supplyRoutes[$queue][0],
                    'label' => \App\Support\ReservationQueues::LABELS[$queue],
                    'route' => route($supplyRoutes[$queue][1]),
                    'route_name' => $supplyRoutes[$queue][1],
                    'icon' => $queueIcons[$queue],
                    'badge' => ($queueCounts[$queue] ?? 0) > 0 ? $queueCounts[$queue] : null,
                ];
            }

            // Calendar
            $navigation[] = [
                'section' => 'Scheduling',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'calendar',
                'label' => 'Calendar',
                'route' => route('supply-office.calendar'),
                'route_name' => 'supply-office.calendar',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
            ];

            // Management

                // System administration is restricted to system admins.
                if ($user->isSystemAdmin()) {
                    $navigation[] = [
                        'section' => 'Management',
                        'type' => 'section-header',
                    ];
                    $navigation[] = [
                        'key' => 'users',
                        'label' => 'Users',
                        'route' => route('supply-office.users'),
                        'route_name' => 'supply-office.users',
                        'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4a4 4 0 100 8 4 4 0 000-8zm-7 16a7 7 0 0114 0"/></svg>',
                    ];
                    $navigation[] = [
                        'key' => 'venue-management',
                        'label' => 'Facility Management',
                        'route' => route('supply-office.venues.index'),
                        'route_name' => 'supply-office.venues.index',
                        'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21h18M5 21V7l8-4v18m6 0V11l-6-4M9 9v.01M9 12v.01M9 15v.01M9 18v.01"/></svg>',
                    ];
                    $navigation[] = [
                        'key' => 'equipment-management',
                        'label' => 'Equipment Management',
                        'route' => route('supply-office.equipment.index'),
                        'route_name' => 'supply-office.equipment.index',
                        'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2m-1 0V3m0 2h-2"/></svg>',
                    ];
                }
            // Additional Part 2: Activity Proposal monitoring.
            if (\App\Services\ActivityProposals::enabled() && \Illuminate\Support\Facades\Route::has('supply-office.activity-proposals')) {
                $navigation[] = [
                    'key' => 'activity-proposals',
                    'label' => 'Activity Proposals',
                    'route' => route('supply-office.activity-proposals'),
                    'route_name' => 'supply-office.activity-proposals',
                    'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>',
                ];
            }
            // D4: Supply Office reviews uploaded IDs.
            if (\App\Models\User::verificationEnabled()) {
                $pendingVerifications = \App\Models\User::query()->emailConfirmed()->where('verification_status', 'pending')->count();
                $navigation[] = [
                    'key' => 'verifications',
                    'label' => 'Account Verification',
                    'route' => route('supply-office.verifications'),
                    'route_name' => 'supply-office.verifications',
                    'badge' => $pendingVerifications > 0 ? $pendingVerifications : null,
                    'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V8a2 2 0 00-2-2h-5m-4 0V5a2 2 0 114 0v1m-4 0a2 2 0 104 0m-5 8a2 2 0 100-4 2 2 0 000 4zm0 0c1.306 0 2.417.835 2.830 2M9 14a3.001 3.001 0 00-2.83 2M15 11h3m-3 4h2"/></svg>',
                ];
            }
            $navigation[] = [
                'section' => 'Reports',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'reports',
                'label' => 'Reports',
                'route' => route('supply-office.usage-reports'),
                'route_name' => 'supply-office.usage-reports',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 19h16M7 16V8m5 8V5m5 11v-6"/></svg>',
            ];

            $navigation[] = [
                'section' => 'Account',
                'type' => 'section-header',
            ];
            if ($user->isSystemAdmin()) {
                $navigation[] = [
                    'key' => 'audit-logs',
                    'label' => 'Audit Logs',
                    'route' => route('supply-office.audit-logs'),
                    'route_name' => 'supply-office.audit-logs',
                    'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6M5 21h14a2 2 0 00-2-2V7l-5-5H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
                ];
            }
            $navigation[] = [
                'key' => 'settings',
                'label' => 'Settings',
                'route' => route('supply-office.settings'),
                'route_name' => 'supply-office.settings',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>',
            ];
        }

        if ($user->isCustodian()) {
            // Overview section
            $navigation[] = [
                'section' => 'Overview',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'dashboard',
                'label' => 'Dashboard',
                'route' => $dashboardRoute,
                'route_name' => 'custodian.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l9-9 9 9v9a2 2 0 01-2 2H5a2 2 0 01-2-2v-9z"/></svg>',
            ];

            $queueIcons = [
                'all' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>',
                'pending' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
                'rescheduling' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
                'revision' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>',
                'confirmed' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>',
                'final_approval' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>',
                'approved' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
            ];
            $queueCounts = \App\Support\ReservationQueues::counts($user);
            // FIX-02: Reservation Management for custodians (only requests with their resources).
            $navigation[] = [
                'section' => 'Reservation Management',
                'type' => 'section-header',
            ];
            foreach (\App\Support\ReservationQueues::listsFor($user) as $queue) {
                $navigation[] = [
                    'key' => 'reservations-' . $queue,
                    'label' => \App\Support\ReservationQueues::LABELS[$queue],
                    'route' => route('custodian.index', ['filter' => $queue]),
                    'route_name' => 'custodian.index',
                    'icon' => $queueIcons[$queue],
                    'badge' => ($queueCounts[$queue] ?? 0) > 0 ? $queueCounts[$queue] : null,
                ];
            }

            // Resources section - show resource-specific link based on custodian type
            // CRITICAL: Never show both Venue and Equipment for a single custodian (Spec §9)
            // For role-specific custodians (custodian-venue/custodian-equipment): show only their type
            // For generic custodians: prioritize Equipment if assigned, else Venue if assigned, else show neither
            $custodianType = $user->custodianType();
            
            $navigation[] = [
                'section' => 'Resources',
                'type' => 'section-header',
            ];
            
            if ($custodianType === 'venue') {
                // Venue Custodian (role='custodian-venue') - show Venue ONLY
                $navigation[] = [
                    'key' => 'assignments',
                    'label' => 'My Assignments',
                    'route' => route('custodian.assignments'),
                    'route_name' => 'custodian.assignments',
                    'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/></svg>',
                ];
            } elseif ($custodianType === 'equipment') {
                // Equipment Custodian (role='custodian-equipment') - show Equipment ONLY
                $navigation[] = [
                    'key' => 'assignments',
                    'label' => 'My Assignments',
                    'route' => route('custodian.assignments'),
                    'route_name' => 'custodian.assignments',
                    'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2m0 0V3m0 2V5m0 0h2m-6 0h2m0 0h-2m0 2h2m0 0h2m0 0h-2"/></svg>',
                ];
            } else {
                // Generic custodian (role='custodian') - show ONE resource type only
                // Priority: Equipment > Venue (Equipment has more complex operations)
                // SPEC §10: Do NOT infer type from resource existence, but for generic roles
                // we must determine which resource to show operationally
                if ($user->equipmentItems()->exists()) {
                    // Has equipment assigned - show Equipment ONLY
                    $navigation[] = [
                        'key' => 'assignments',
                        'label' => 'My Assignments',
                        'route' => route('custodian.assignments'),
                        'route_name' => 'custodian.assignments',
                        'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2m0 0V3m0 2V5m0 0h2m-6 0h2m0 0h-2m0 2h2m0 0h2m0 0h-2"/></svg>',
                    ];
                } elseif ($user->venues()->exists()) {
                    // No equipment, but has venues - show Venue ONLY
                    $navigation[] = [
                        'key' => 'assignments',
                        'label' => 'My Assignments',
                        'route' => route('custodian.assignments'),
                        'route_name' => 'custodian.assignments',
                        'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/></svg>',
                    ];
                }
                // If no resources assigned at all, show neither (don't show "for discovery")
            }

            // Scheduling section
            $navigation[] = [
                'section' => 'Scheduling',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'calendar',
                'label' => 'Calendar',
                'route' => $calendarRoute,
                'route_name' => $calendarRouteName,
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
            ];

            // Notifications section
            $navigation[] = [
                'section' => 'Notifications',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'notifications',
                'label' => 'Notifications',
                'route' => route('notifications.index'),
                'route_name' => 'notifications.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>',
                'badge' => $notificationCount > 0 ? $notificationCount : null,
            ];

            // Account section
            $navigation[] = [
                'section' => 'Account',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'settings',
                'label' => 'Account Settings',
                'route' => route('custodian.settings'),
                'route_name' => 'custodian.settings',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>',
            ];
        }

        if ($user->isIgp()) {
            // Part 4: IGP > Reservation Management (four sections, same counts as the dashboard).
            $igpCounts = \App\Support\IgpInquiries::counts();
            $igpIcons = [
                'new' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"/></svg>',
                'approved' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
                'ongoing' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>',
                'closed' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4"/></svg>',
            ];
            $navigation[] = [
                'section' => 'Reservation Management',
                'type' => 'section-header',
            ];
            foreach (\App\Support\IgpInquiries::SECTIONS as $igpKey => $igpSection) {
                $navigation[] = [
                    'key' => 'igp-' . $igpKey,
                    'label' => $igpSection['label'],
                    'route' => route('igp.index', ['section' => $igpKey]),
                    'route_name' => 'igp.index',
                    'icon' => $igpIcons[$igpKey],
                    'badge' => $igpKey !== 'closed' && ($igpCounts[$igpKey] ?? 0) > 0 ? $igpCounts[$igpKey] : null,
                ];
            }
            $navigation[] = [
                'section' => 'Other',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'calendar',
                'label' => 'Calendar',
                'route' => route('calendar.index'),
                'route_name' => 'calendar.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
            ];
            $navigation[] = [
                'key' => 'history',
                'label' => 'Reservation History',
                'route' => route('history.index'),
                'route_name' => 'history.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
            ];
            $navigation[] = [
                'section' => 'Notifications',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'notifications',
                'label' => 'Notifications',
                'route' => route('notifications.index'),
                'route_name' => 'notifications.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>',
                'badge' => $notificationCount > 0 ? $notificationCount : null,
            ];
            $navigation[] = [
                'section' => 'Account',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'settings',
                'label' => 'Account Settings',
                'route' => route('igp.settings'),
                'route_name' => 'igp.settings',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>',
            ];
        }

        if (! $user->isAdmin() && ! $user->isCustodian() && ! $user->isIgp()) {
            $navigation[] = [
                'section' => 'Overview',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'overview',
                'label' => 'Dashboard',
                'route' => route('requestor.index', ['tab' => 'overview']),
                'route_name' => 'requestor.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l9-9 9 9v9a2 2 0 01-2 2H5a2 2 0 01-2-2v-9z"/></svg>',
            ];
            $navigation[] = [
                'section' => 'Requests',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'create-request',
                'label' => 'Create Request',
                'route' => route('requestor.index', ['tab' => 'create']),
                'route_name' => 'requestor.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>',
            ];
            $navigation[] = [
                'key' => 'my-requests',
                'label' => 'My Requests',
                'route' => route('requestor.index', ['tab' => 'requests']),
                'route_name' => 'requestor.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2m-1-2h-2a2 2 0 00-2 2v2h6V5a2 2 0 00-2-2z"/></svg>',
            ];
            $navigation[] = [
                'key' => 'calendar',
                'label' => 'Calendar',
                'route' => route('calendar.index'),
                'route_name' => 'calendar.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>',
            ];
            $navigation[] = [
                'section' => 'Notifications',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'notifications',
                'label' => 'Notifications',
                'route' => route('notifications.index'),
                'route_name' => 'notifications.index',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>',
            ];
            $navigation[] = [
                'section' => 'Settings',
                'type' => 'section-header',
            ];
            $navigation[] = [
                'key' => 'settings',
                'label' => 'Account Settings',
                'route' => route('requestor.settings'),
                'route_name' => 'requestor.settings',
                'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>',
            ];
        }

        $historyNavigationItem = [
            'key' => 'history',
            'label' => 'Reservation History',
            'route' => route('history.index'),
            'route_name' => 'history.index',
            'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>',
        ];
        $navigationKeys = array_map(static fn ($item) => $item['key'] ?? null, $navigation);
        // FIX-002-DEC11: only add Reservation History when the role's menu does not already list it
        // (the IGP menu places it under "Other" itself, which produced a second entry).
        if (! in_array('history', $navigationKeys, true)) {
            $calendarIndex = array_search('calendar', $navigationKeys, true);
            $dashboardIndex = array_search('dashboard', $navigationKeys, true);
            $navigationIndex = $calendarIndex !== false ? $calendarIndex + 1 : ($dashboardIndex !== false ? $dashboardIndex + 1 : 0);
            array_splice($navigation, $navigationIndex, 0, [$historyNavigationItem]);
        }
    }

    // FIX-02-DEC: the designated organization authority (any account the System Administrator flags).
    if ($user && \App\Support\OrganizationAffiliation::enabled() && $user->canAuthorizeOrganizations()) {
        $pendingOrgAuthorizations = \App\Models\User::query()->where('org_affiliation_status', 'pending')->count();
        $orgItem = [
            'key' => 'org-authorizations',
            'label' => 'Organization Authorizations',
            'route' => route('organization-authorizations.index'),
            'route_name' => 'organization-authorizations.index',
            'badge' => $pendingOrgAuthorizations > 0 ? $pendingOrgAuthorizations : null,
            'icon' => '<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>',
        ];
        $settingsIndex = null;
        foreach ($navigation as $navIndex => $navItem) {
            if (($navItem['type'] ?? null) === 'section-header' && in_array($navItem['section'] ?? '', ['Account', 'Settings'], true)) {
                $settingsIndex = $navIndex;
            }
        }
        array_splice($navigation, $settingsIndex ?? count($navigation), 0, [$orgItem]);
    }

    if ($currentRoute === 'organization-authorizations.index') {
        $activeKey = 'org-authorizations';
    } elseif ($currentRoute === 'requestor.index' && $activeTab === 'create') {
        $activeKey = 'create-request';
    } elseif ($currentRoute === 'requestor.index' && $activeTab === 'requests') {
        $activeKey = 'my-requests';
    } elseif ($currentRoute === 'requestor.index') {
        $activeKey = 'overview';
    } elseif ($currentRoute === 'requestor.settings') {
        $activeKey = 'settings';
    } elseif ($currentRoute === 'notifications.index') {
        $activeKey = 'notifications';
    } elseif ($currentRoute === 'calendar.index' || $currentRoute === 'supply-office.calendar') {
        $activeKey = 'calendar';
    } elseif ($currentRoute === 'supply-office.index') {
        $activeKey = 'dashboard';
    } elseif ($currentRoute === 'igp.index') {
        $activeKey = array_key_exists((string) request()->query('section'), \App\Support\IgpInquiries::SECTIONS)
            ? 'igp-' . request()->query('section')
            : 'igp-dashboard';
    } elseif ($currentRoute === 'history.index') {
        $activeKey = 'history';
    } elseif ($currentRoute === 'supply-office.venues.index') {
        $activeKey = 'venue-management';
    } elseif ($currentRoute === 'supply-office.equipment.index') {
        $activeKey = 'equipment-management';
    } elseif ($currentRoute === 'supply-office.requests.pending') {
        $activeKey = 'pending-requests';
    } elseif ($currentRoute === 'supply-office.requests.needs-reschedule') {
        $activeKey = 'for-rescheduling';
    } elseif ($currentRoute === 'supply-office.requests.revision') {
        $activeKey = 'for-revision';
    } elseif ($currentRoute === 'supply-office.requests.confirmed') {
        $activeKey = 'confirmed-requests';
    } elseif ($currentRoute === 'supply-office.requests.final-approval') {
        $activeKey = 'final-approval';
    } elseif ($currentRoute === 'supply-office.requests.rejected') {
        $activeKey = 'rejected-requests';
    } elseif ($currentRoute === 'supply-office.requests.approved') {
        $activeKey = 'final-approved-activities';
    } elseif ($currentRoute === 'supply-office.users') {
        $activeKey = 'users';
    } elseif ($currentRoute === 'supply-office.activity-proposals') {
        $activeKey = 'activity-proposals';
    } elseif ($currentRoute === 'supply-office.verifications') {
        $activeKey = 'verifications';
    } elseif ($currentRoute === 'supply-office.audit-logs') {
        $activeKey = 'audit-logs';
    } elseif ($currentRoute === 'supply-office.usage-reports') {
        $activeKey = 'reports';
    } elseif ($currentRoute === 'supply-office.settings') {
        $activeKey = 'settings';
    } elseif ($currentRoute === 'igp.settings') {
        $activeKey = 'settings';
    } elseif ($currentRoute === 'custodian.index') {
        $activeKey = request()->has('filter') ? match (request()->query('filter')) {
            'pending' => 'reservations-pending',
            'rescheduling' => 'reservations-rescheduling',
            'revision' => 'reservations-revision',
            'confirmed', 'approved' => 'reservations-confirmed',
            default => 'reservations-all',
        } : 'dashboard';
    } elseif ($currentRoute === 'custodian.venue' || $currentRoute === 'custodian.equipment') {
        $activeKey = 'assignments';
    } elseif ($currentRoute === 'custodian.assignments') {
        $activeKey = 'assignments';
    } elseif ($currentRoute === 'custodian.settings') {
        $activeKey = 'settings';
    }

    $isActive = fn($key) => $activeKey === $key;

    // FIX-002-DEC11: sidebar icons are decorative; the visible text is the accessible name. Hide the
    // SVG from assistive technology so it is not announced or extracted as "svg" next to the label,
    // and give every icon the same size.
    $sidebarIcon = static function (?string $svg, string $size = 'h-5 w-5'): string {
        if (! is_string($svg) || ! str_contains($svg, '<svg')) {
            return '';
        }
        $svg = preg_replace('/\\sclass="h-\\d+ w-\\d+"/', ' class="' . $size . '"', $svg, 1);

        return preg_replace('/<svg\\b(?![^>]*aria-hidden)/', '<svg aria-hidden="true" focusable="false"', $svg, 1);
    };
@endphp

<div class="flex h-full flex-col bg-white text-slate-900 shadow-[0_20px_60px_rgba(15,23,42,0.08)]">
    <div class="flex-shrink-0 border-b border-slate-200 p-4">
        <div class="flex items-center justify-between gap-2">
            <a href="{{ $dashboardRoute }}" class="flex min-w-0 items-center gap-3">
                <img src="{{ asset('images/PIT-LOGO.png') }}" alt="PIT Logo" class="h-10 w-10 rounded-full border border-slate-200 object-cover shadow-sm">
                <div class="min-w-0">
                    <p class="truncate text-xs font-semibold uppercase tracking-[0.18em] text-slate-900">PITFR - RMS</p>
                    <p class="truncate text-[11px] text-slate-500">Facility Reservation System</p>
                </div>
            </a>
            <button id="sidebar-close" type="button" aria-label="Close navigation menu" title="Close navigation menu" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-600 transition hover:bg-emerald-50 hover:text-emerald-800 lg:hidden">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="group mt-3 rounded-xl border border-slate-200 bg-slate-50 p-2.5 shadow-sm transition duration-300 ease-out motion-safe:animate-[sidebar-card-in_400ms_ease-out_both] hover:-translate-y-0.5 hover:border-emerald-200 hover:shadow-md">
            <p class="text-[9px] font-semibold uppercase tracking-[0.28em] text-slate-500">Signed in as</p>
            <p class="mt-1 break-words text-sm font-semibold text-slate-900">{{ $displayName }}</p>
            <p class="break-words text-xs text-slate-600">{{ $displayIdentity }}</p>
        </div>
    </div>
    <nav class="flex-1 min-h-0 overflow-y-auto px-2.5 py-3">
        <div class="space-y-1">
            @foreach($navigation as $item)
                @if(($item['type'] ?? null) === 'section-header')
                    <div class="mt-4 first:mt-0 flex items-center gap-2 px-3 py-2">
                        @if(isset($item['icon']))
                            <span class="inline-flex h-4 w-4 shrink-0 items-center justify-center text-slate-500" aria-hidden="true">{!! $sidebarIcon($item['icon'], 'h-4 w-4') !!}</span>
                        @endif
                        <p class="text-[10px] font-bold uppercase tracking-[0.32em] text-slate-500">{{ $item['section'] }}</p>
                    </div>
                @elseif($item['label'] === 'Settings' || $item['label'] === 'Account Settings')
                    <a href="{{ $item['route'] }}" data-sidebar-close="true" @if($isActive($item['key'])) aria-current="page" @endif
                       class="group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition {{ $isActive($item['key']) ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/20' : 'text-slate-700 hover:bg-emerald-50 hover:text-emerald-800' }}">
                        <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $isActive($item['key']) ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-500 group-hover:text-emerald-700' }}" aria-hidden="true">
                            {!! $sidebarIcon($item['icon'] ?? null) !!}
                        </span>
                        <span class="min-w-0 flex-1 truncate">{{ $item['label'] }}</span>
                    </a>

                    <form method="POST" action="{{ route('logout') }}" data-page-loader>
                        @csrf
                        <button type="submit" data-sidebar-close="true" data-sidebar-logout
                                class="group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-slate-700 transition hover:bg-rose-50 hover:text-rose-700">
                            <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500 group-hover:text-rose-600" aria-hidden="true">
                                {!! $sidebarIcon('<svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2h6a2 2 0 012 2v1"/></svg>') !!}
                            </span>
                            <span class="min-w-0 flex-1 truncate">Logout</span>
                        </button>
                    </form>
                @else
                    <a href="{{ $item['route'] }}" data-sidebar-close="true" @if($isActive($item['key'])) aria-current="page" @endif
                       class="group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition {{ $isActive($item['key']) ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/20' : 'text-slate-700 hover:bg-emerald-50 hover:text-emerald-800' }}">
                        <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $isActive($item['key']) ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-500 group-hover:text-emerald-700' }}" aria-hidden="true">
                            {!! $sidebarIcon($item['icon'] ?? null) !!}
                        </span>
                        <span class="min-w-0 flex-1 truncate">{{ $item['label'] }}</span>
                        @if($item['key'] === 'notifications' && $notificationCount > 0)
                            <span class="ml-auto shrink-0 rounded-full bg-rose-500 px-2 py-0.5 text-[10px] font-semibold text-white" data-unread-badge>{{ $notificationCount }}</span>
                        @elseif(($item['key'] ?? '') !== 'notifications' && !empty($item['badge']))
                            <span class="ml-auto shrink-0 rounded-full bg-amber-500 px-2 py-0.5 text-[10px] font-semibold text-white">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                @endif
            @endforeach
        </div>
        {{-- D6 / PRV-01: privacy information on every dashboard (hidden unless enabled). --}}
        @if(config('app.privacy_page'))
        <div class="mt-4 rounded-2xl border border-emerald-100 bg-emerald-50/70 p-3 text-xs text-slate-700">
            <p class="font-semibold text-emerald-900">Help &amp; Information</p>
            <p class="mt-1">PIT handles your personal information under the Data Privacy Act of 2012.</p>
            <a href="{{ route('privacy.data-protection') }}" class="mt-2 inline-block font-semibold text-emerald-800 underline underline-offset-2">Privacy &amp; Data Protection</a>
        </div>
        @endif
    </nav>
</div>
