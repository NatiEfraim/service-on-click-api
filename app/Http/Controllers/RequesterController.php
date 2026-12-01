<?php

namespace App\Http\Controllers;

use App\Enums\BookingTypeEnum;
use App\Http\Requests\StoreBookingRequest;
use App\Services\PersonLookupService;
use App\Services\RequesterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequesterController extends Controller
{
    public function __construct(private readonly RequesterService $requesterService)
    {
    }

    /** GET /requester/catalog */
    public function catalog(): JsonResponse
    {
        return response()->json(['data' => $this->requesterService->getCatalog()], Response::HTTP_OK);
    }

    /** GET /requester/form/{bookingTypeId} */
    public function form(int $bookingTypeId): JsonResponse
    {
        $available = $this->requesterService->availableBookingTypeIds(Auth::user());
        if (!in_array($bookingTypeId, $available, true)) {
            return response()->json(['message' => 'אין הרשאה לסוג בקשה זה'], Response::HTTP_FORBIDDEN);
        }

        $fields = $this->requesterService->getFormDetails($bookingTypeId);

        return response()->json([
            'data' => $fields,
            // Whether the submission takes files: false on the תקשוב types, whose forms carry no attachments block.
            'allows_attachments' => BookingTypeEnum::allowsRequesterAttachments($bookingTypeId),
        ], Response::HTTP_OK);
    }

    /**
     * GET /requester/infosec-guidelines - the הנחיות ביטחון המידע document the פתיחת משתמש checkbox points at
     * (form_fields.help_url). The commanders' UPLOADED regulations first (POST bookings-admin-management/
     * infosec-guidelines), then the ops override file, then the committed placeholder - so the requester always
     * reads SOMETHING before ticking "קראתי ואני מאשר/ת".
     */
    public function infosecGuidelines(): Response
    {
        try {
            $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.storage_service'));
            $key = \App\Services\BookingSuperAdminManagementService::INFOSEC_GUIDELINES_KEY;

            if ($disk->exists($key)) {
                return response($disk->get($key), Response::HTTP_OK, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="infosec-guidelines.pdf"',
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Infosec guidelines: storage unreachable, serving the fallback: ' . $e->getMessage());
        }

        $path = (string) (config('services.ict.infosec_guidelines_file') ?: resource_path('docs/infosec-guidelines-placeholder.pdf'));

        if (!is_file($path)) {
            return response()->json(['message' => 'קובץ ההנחיות אינו זמין כעת'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="infosec-guidelines.pdf"',
        ]);
    }

    /**
     * GET /requester/person-lookup?booking_type_id=14&personal_number=9810738
     * The details a form's lookup field fills (ID number, names, rank, phone) for the PERSONAL NUMBER typed - Vatican is keyed
     * by it, so people the system never met are found too; only on a type the caller may submit and whose form has such a
     * field. 200 with found true/false; 503 when the source could not be reached.
     */
    public function personLookup(Request $request): JsonResponse
    {
        $user = Auth::user();
        $bookingTypeId = (int) $request->query('booking_type_id');
        $personalNumber = trim((string) $request->query('personal_number', ''));

        $available = $this->requesterService->availableBookingTypeIds($user);

        if (!in_array($bookingTypeId, $available, true) || !$this->requesterService->hasPersonLookup($bookingTypeId, $user->unit_id)) {
            return response()->json(['message' => 'אין הרשאה לסוג בקשה זה'], Response::HTTP_FORBIDDEN);
        }

        if (preg_match(PersonLookupService::PERSONAL_NUMBER_REGEX, $personalNumber) !== 1) {
            return response()->json(['message' => PersonLookupService::PERSONAL_NUMBER_ERROR], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->requesterService->lookupPerson($user, $bookingTypeId, $personalNumber);

        if (!$result['available']) {
            return response()->json(['message' => 'שירות איתור הפרטים אינו זמין כעת, ניתן להזין את הפרטים ידנית'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json(['data' => [
            'found' => $result['found'],
            'person' => $result['person'],
            'message' => $result['found'] ? null : 'לא נמצאו פרטים עבור המספר האישי שהוזן',
        ]], Response::HTTP_OK);
    }

    /** POST /bookings/{bookingTypeId} */
    public function store(StoreBookingRequest $request, int $bookingTypeId): JsonResponse
    {
        $booking = $this->requesterService->createBooking($request, $bookingTypeId);

        return response()->json(['data' => $booking], Response::HTTP_CREATED);
    }

    /** GET /requester/counters */
    public function counters(): JsonResponse
    {
        return response()->json(['data' => $this->requesterService->getCounters()], Response::HTTP_OK);
    }
}
