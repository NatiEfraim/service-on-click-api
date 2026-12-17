<?php

namespace App\Http\Controllers;

use App\Enums\BookingTypeEnum;
use App\Http\Requests\StoreBookingRequest;
use App\Models\Rank;
use App\Services\BookingSuperAdminManagementService;
use App\Services\PersonLookupService;
use App\Services\RequesterService;
use App\Support\AttachmentGuidance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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
            'allows_attachments' => BookingTypeEnum::allowsRequesterAttachments($bookingTypeId),
            'attachments_required' => AttachmentGuidance::isRequiredFor($bookingTypeId),
            'attachments_note' => AttachmentGuidance::noteFor($bookingTypeId),
            'attachments_template_url' => AttachmentGuidance::templateUrlFor($bookingTypeId),
        ], Response::HTTP_OK);
    }

    /** GET /requester/form-template/{bookingTypeId} - the blank form the requester fills in by hand and scans back. */
    public function formTemplate(int $bookingTypeId): Response
    {
        if (!in_array($bookingTypeId, $this->requesterService->availableBookingTypeIds(Auth::user()), true)) {
            return response()->json(['message' => 'אין הרשאה לסוג בקשה זה'], Response::HTTP_FORBIDDEN);
        }

        $key = AttachmentGuidance::templateKey($bookingTypeId);

        try {
            $disk = Storage::disk(config('filesystems.storage_service'));

            if ($disk->exists($key)) {
                return response($disk->get($key), Response::HTTP_OK, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="form-template.pdf"',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Form template: storage unreachable: ' . $e->getMessage());
        }

        return response()->json(['message' => 'הטופס להורדה אינו זמין כעת'], Response::HTTP_SERVICE_UNAVAILABLE);
    }

    public function infosecGuidelines(): Response
    {
        try {
            $disk = Storage::disk(config('filesystems.storage_service'));
            $key = BookingSuperAdminManagementService::INFOSEC_GUIDELINES_KEY;

            if ($disk->exists($key)) {
                return response($disk->get($key), Response::HTTP_OK, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="infosec-guidelines.pdf"',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Infosec guidelines: storage unreachable, serving the fallback: ' . $e->getMessage());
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
        $booking = $this->requesterService->createBookingOnce($request, $bookingTypeId);

        return response()->json(['data' => $booking], Response::HTTP_CREATED);
    }

    /** GET /requester/counters */
    public function counters(): JsonResponse
    {
        return response()->json(['data' => $this->requesterService->getCounters()], Response::HTTP_OK);
    }

    /** GET /requester/ranks: the active ranks to pick from, for a requester whose rank is not given by SAP / Vatican. */
    public function ranks(): JsonResponse
    {
        $ranks = Rank::query()->where('is_active', true)->orderBy('id')->get(['id', 'name'])
            ->map(fn (Rank $rank): array => ['id' => (int) $rank->id, 'name' => (string) $rank->name])
            ->values()
            ->all();

        return response()->json(['data' => $ranks], Response::HTTP_OK);
    }
}
