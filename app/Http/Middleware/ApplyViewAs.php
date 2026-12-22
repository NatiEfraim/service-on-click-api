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

class ApplyViewAs
{
    private const ATTRIBUTE = 'view_as';

    private const READS_THAT_POST = [
        'api/bookings-approver-management/settings/references/*/impact',
        'api/bookings-admin-management/bookings-report/export',
        'api/logout',
    ];

    private const WRITES_THAT_GET = [
        'api/bookings-super-admin-management/digital-hatch/export-booking-status',
        'api/bookings-super-admin-management/digital-hatch/export-users',
        'api/bookings-super-admin-management/digital-hatch/export-system-references',
        'api/bookings-super-admin-management/digital-hatch/export-org',
        'api/bookings-super-admin-management/digital-hatch/import-booking-json',
        'api/bookings-super-admin-management/digital-hatch/import-application-log-json',
        'api/bookings-super-admin-management/digital-hatch/import-files',
    ];

    public static function of(Request $request): ?ViewAs
    {
        $view = $request->attributes->get(self::ATTRIBUTE);

        return $view instanceof ViewAs ? $view : null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!ViewAs::isTurnedOn()) {
            return $next($request);
        }

        $header = (string) $request->header(ViewAs::HEADER, '');

        if (trim($header) === '') {
            return $next($request);
        }

        $user = Auth::user();

        if ($user === null) {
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
        return response()->json(['message' => $message, 'code' => ViewAs::INVALID], $status);
    }
}
