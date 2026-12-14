<?php

namespace App\Support;

use App\Http\Middleware\RoleMiddleware;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * FIX-001-DEC11: context-aware Back navigation for Request Details.
 *
 * Listing pages link to Request Details with ?from=<their own path and query> (tab, search,
 * filters, page). The Back button returns there when the value is:
 *   - on this site (a path, or this host), never an arbitrary URL;
 *   - one of the listing pages below;
 *   - a page the signed-in user may open (the route's own role middleware and checks).
 * Without a usable "from", a same-site Referer is tried (calendar pop-ups, notifications),
 * then the value remembered for that request (refresh, redirects after an action), and
 * finally the role's home listing.
 */
class BackNavigation
{
    public const PARAM = 'from';

    private const SESSION_KEY = 'request_details_back';

    private const MAX_LENGTH = 2000;

    /** Listing pages that open Request Details => Back button label. */
    public const LISTINGS = [
        'requestor.index' => 'My Requests',
        'history.index' => 'Reservation History',
        'calendar.index' => 'Calendar',
        'notifications.index' => 'Notifications',
        'custodian.index' => 'Dashboard',
        'custodian.assignments' => 'My Assignments',
        'custodian.venue' => 'My Facilities',
        'custodian.equipment' => 'My Equipment',
        'igp.index' => 'IGP Dashboard',
        'supply-office.index' => 'Dashboard',
        'supply-office.calendar' => 'Calendar',
        'supply-office.activity-proposals' => 'Activity Proposals',
        'supply-office.audit-logs' => 'Audit Logs',
        'supply-office.final-approval' => 'Final Approval',
        'supply-office.usage-reports' => 'Reports',
        'supply-office.requests.pending' => 'Pending Requests',
        'supply-office.requests.approved' => 'Approved Requests',
        'supply-office.requests.confirmed' => 'Confirmed Reservations',
        'supply-office.requests.final-approval' => 'Final Approval',
        'supply-office.requests.revision' => 'For Revision',
        'supply-office.requests.needs-reschedule' => 'Needs Rescheduling',
        'supply-office.requests.rejected' => 'Rejected Requests',
        'supply-office.requests.returns' => 'Equipment Returns',
        'admin.index' => 'Dashboard',
        'admin.final-approval' => 'Final Approval',
        'admin.audit-logs' => 'Audit Logs',
        'admin.calendar' => 'Calendar',
        'admin.reports' => 'Reports',
    ];

    /**
     * Request Details URL that remembers the current listing page (used by every
     * "View details" link). Outside a listing page it is the plain details URL.
     */
    public static function detailsUrl($facilityRequest): string
    {
        $id = is_object($facilityRequest) ? $facilityRequest->getKey() : $facilityRequest;
        $current = request();
        $routeName = $current->route()?->getName();
        $parameters = ['id' => $id];
        if ($routeName && array_key_exists($routeName, self::LISTINGS) && $current->isMethod('GET')) {
            $from = $current->getRequestUri();
            if (strlen($from) <= self::MAX_LENGTH) {
                $parameters[self::PARAM] = $from;
            }
        }

        return route('request.show', $parameters);
    }

    /** @return array{url: string, label: string, source: string} */
    public static function resolve(Request $request, int $facilityRequestId, User $user): array
    {
        $session = $request->hasSession() ? $request->session() : null;
        $remembered = $session ? (array) $session->get(self::SESSION_KEY, []) : [];

        foreach ([
            'from' => $request->query(self::PARAM),
            'referer' => $request->headers->get('referer'),
            'session' => $remembered[$facilityRequestId] ?? null,
        ] as $source => $candidate) {
            $target = self::validate(is_string($candidate) ? $candidate : null, $request, $user);
            if ($target) {
                if ($source !== 'session' && $session) {
                    unset($remembered[$facilityRequestId]);
                    $remembered[$facilityRequestId] = $target['path'];
                    $session->put(self::SESSION_KEY, array_slice($remembered, -25, null, true));
                }

                return ['url' => $target['url'], 'label' => $target['label'], 'source' => $source];
            }
        }

        return self::fallback($user) + ['source' => 'fallback'];
    }

    /** The role's home listing when there is no usable origin. */
    public static function fallback(User $user): array
    {
        return match (true) {
            $user->isAdmin() => ['url' => route('supply-office.index'), 'label' => 'Dashboard'],
            $user->isCustodian() => ['url' => route('custodian.index'), 'label' => 'Dashboard'],
            $user->isIgp() => ['url' => route('igp.index'), 'label' => 'IGP Dashboard'],
            default => ['url' => route('requestor.index', ['tab' => 'requests']), 'label' => 'My Requests'],
        };
    }

    /**
     * A safe, permitted listing URL, or null. Only the path and query are kept and the
     * URL is rebuilt for this application, so nothing outside the app can be reached.
     *
     * @return array{url: string, path: string, label: string}|null
     */
    public static function validate(?string $candidate, Request $request, User $user): ?array
    {
        $candidate = trim((string) $candidate);
        if ($candidate === '' || strlen($candidate) > self::MAX_LENGTH || preg_match('/[\x00-\x1F\\\\]/', $candidate)) {
            return null;
        }
        $parts = parse_url($candidate);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            $sameSite = isset($parts['scheme'], $parts['host'])
                && strtolower($parts['scheme']) === strtolower($request->getScheme())
                && strtolower($parts['host']) === strtolower($request->getHost())
                && (int) ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)) === (int) $request->getPort()
                && ! isset($parts['user']);
            if (! $sameSite) {
                return null;
            }
        }
        $path = $parts['path'] ?? '';
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return null;
        }
        // Strip an application sub-folder prefix (the app may not run at the web root).
        $base = $request->getBaseUrl();
        $routePath = $base !== '' && str_starts_with($path, $base) ? (substr($path, strlen($base)) ?: '/') : $path;

        try {
            $route = app('router')->getRoutes()->match(Request::create($routePath, 'GET'));
        } catch (\Throwable) {
            return null;
        }
        $name = $route->getName();
        if (! $name || ! array_key_exists($name, self::LISTINGS) || ! self::userMayOpen($route, $user)) {
            return null;
        }

        parse_str($parts['query'] ?? '', $query);
        unset($query[self::PARAM]);
        $query = array_filter($query, fn ($value) => is_scalar($value) || (is_array($value) && array_filter($value, 'is_array') === []));
        $queryString = http_build_query($query);
        $relative = $routePath . ($queryString !== '' ? '?' . $queryString : '');

        return [
            'url' => url($relative),
            'path' => $relative,
            'label' => self::label($name, $query),
        ];
    }

    /** The same access rules as the listing route itself (role middleware and page checks). */
    private static function userMayOpen(Route $route, User $user): bool
    {
        if ($user->is_active === false) {
            return false;
        }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if ($middleware === 'guest' || str_starts_with($middleware, 'guest:')) {
                return false;
            }
            if (str_starts_with($middleware, 'role:')) {
                $roles = array_filter(explode(',', substr($middleware, 5)));
                if (! RoleMiddleware::allows($user, $roles)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function label(string $routeName, array $query): string
    {
        if ($routeName === 'requestor.index') {
            return match ($query['tab'] ?? null) {
                'requests' => 'My Requests',
                'create' => 'Create Request',
                default => 'Dashboard',
            };
        }
        if ($routeName === 'igp.index' && is_string($query['section'] ?? null) && isset(IgpInquiries::SECTIONS[$query['section']])) {
            return IgpInquiries::SECTIONS[$query['section']]['label'];
        }

        return self::LISTINGS[$routeName];
    }
}
