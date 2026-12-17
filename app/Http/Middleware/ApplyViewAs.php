<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditService;
use App\Support\AccessScope;
use App\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the X-View-As header and, when a commander really may look through that role, hangs the view on the request
 * for AccessScope::forRequest() to pick up. It is checked against their real permissions on every request, so an
 * admin who loses their role mid-view is refused on the very next one.
 *
 * While a view is on, nothing may be saved: a write would be made under powers the person is only borrowing, and
 * the trail would name the wrong role. Reads that happen to be POSTs are listed below.
 */
class ApplyViewAs
{
    private const ATTRIBUTE = 'view_as';

    /** Reads that are POSTs: they compute an answer and change nothing. */
    private const READS_THAT_POST = [
        'api/bookings-approver-management/settings/references/*/impact',
        'api/bookings-admin-management/bookings-report/export',
        'api/logout',
    ];

    /** Legacy GET/HEAD operations that import/export state or enqueue jobs. */
    private const WRITES_THAT_GET = [
        'api/bookings-super-admin-management/digital-hatch/export-booking-status',
        'api/bookings-super-admin-management/digital-hatch/export-users',
        'api/bookings-super-admin-management/digital-hatch/export-system-references',
        'api/bookings-super-admin-management/digital-hatch/export-org',
        'api/bookings-super-admin-management/digital-hatch/import-booking-json',
        'api/bookings-super-admin-management/digital-hatch/import-application-log-json',
        'api/bookings-super-admin-management/digital-hatch/import-files',
    ];

    /** The view carried by this request, or null when the commander is simply themselves. */
    public static function of(Request $request): ?ViewAs
    {
        $view = $request->attributes->get(self::ATTRIBUTE);

        return $view instanceof ViewAs ? $view : null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Switched off for an environment (production says nothing and is therefore off): the header is ignored,
        // not refused, so a tab still holding a view from testing simply shows the person their own site again.
        if (!ViewAs::isTurnedOn()) {
            return $next($request);
        }

        $header = (string) $request->header(ViewAs::HEADER, '');

        if (trim($header) === '') {
            return $next($request);
        }

        $user = Auth::user();

        if ($user === null) {
            // Logging in and out never look through anybody.
            return $next($request);
        }

        $wanted = ViewAs::parse($header);

        if ($wanted === null) {
            return $this->refuse('בקשת התצוגה אינה תקינה', Response::HTTP_BAD_REQUEST);
        }

        if (!ViewAs::isAllowed(new AccessScope($user), $wanted)) {
            return $this->refuse('אין לך הרשאה לצפות בתפקיד הזה', Response::HTTP_FORBIDDEN);
        }

        if ($this->wouldWrite($request)) {
            return response()->json([
                'message' => "מצב 'תצוגה כ…' פעיל – פעולות שמירה חסומות. יש לחזור לתצוגת האדמין כדי לבצע פעולה.",
                'code' => ViewAs::READ_ONLY,
            ], Response::HTTP_LOCKED);
        }

        $request->attributes->set(self::ATTRIBUTE, $wanted);

        $this->noteOnce($user, $wanted);

        return $next($request);
    }

    /**
     * Who looked as whom. There is no "start" on the server, so the first request of a view writes the entry and
     * the ones that follow it do not: one line per view, not one per click.
     */
    private function noteOnce(User $user, ViewAs $view): void
    {
        $key = 'view-as:' . $user->getKey() . ':' . $view->role->value . ':' . implode(',', $view->bookingTypeIds);

        if (!Cache::add($key, true, now()->addMinutes(30))) {
            return;
        }

        try {
            app(AuditService::class)->record([
                'action' => 'user.view_as',
                'entity_type' => 'user',
                'entity_id' => $user->getKey(),
                'after' => $view->toArray(),
            ], $user);
        } catch (\Throwable $e) {
            Log::warning('ApplyViewAs: the view could not be noted in the audit: ' . $e->getMessage());
        }
    }

    private function wouldWrite(Request $request): bool
    {
        if (in_array($request->method(), ['GET', 'HEAD'], true) && $request->is(...self::WRITES_THAT_GET)) {
            return true;
        }

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        return !$request->is(...self::READS_THAT_POST);
    }

    private function refuse(string $message, int $status): Response
    {
        // The screen drops the header on this code and the commander is themselves again.
        return response()->json(['message' => $message, 'code' => ViewAs::INVALID], $status);
    }
}
