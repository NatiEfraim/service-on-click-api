<?php

namespace App\Http\Controllers;

use App\Enums\HttpStatusCodeEnum;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\TestImportRequest;
use App\Services\ImportBookingService;
use App\Services\StorageService;
use App\Services\UserService;
use App\Traits\ImportsApplicationLogJson;
use App\Traits\ImportsBookingJson;
use App\Traits\ImportsFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserController extends Controller
{
    use ImportsApplicationLogJson;
    use ImportsBookingJson;
    use ImportsFile;

    public function __construct(
        private readonly UserService $userService,
        private readonly ImportBookingService $importBookingService,
        private readonly StorageService $storageService,
    ) {
    }

    public function user(): JsonResponse
    {
        $result = $this->userService->user();

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    public function index(Request $request, ?string $identifier = null): JsonResponse
    {
        $result = $this->userService->index(
            identifier: $identifier,
            inactive: $request->boolean('inactive'),
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::UNPROCESSABLE_ENTITY => response()->json(['message' => HttpStatusCodeEnum::UNPROCESSABLE_ENTITY->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY),
                HttpStatusCodeEnum::FORBIDDEN => response()->json(['message' => HttpStatusCodeEnum::FORBIDDEN->getMessage()], Response::HTTP_FORBIDDEN),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result, 'meta' => $this->pageMeta($result->resource)], Response::HTTP_OK);
    }

    public function lookupVatican(Request $request): JsonResponse
    {
        $personalNumber = trim((string) $request->query('personal_number', ''));

        if (preg_match('/^\d{7,8}$/', $personalNumber) !== 1) {
            return response()->json(['message' => 'מספר אישי חייב להכיל 7 או 8 ספרות'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->userService->lookupFromVatican($personalNumber);

        if ($result === HttpStatusCodeEnum::NOT_FOUND) {
            return response()->json(['message' => 'המשתמש לא נמצא'], Response::HTTP_NOT_FOUND);
        }

        if ($result instanceof HttpStatusCodeEnum) {
            return response()->json(['message' => 'שגיאה בגישה לשירות הפנים'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $result = $this->userService->store($request->only([
            'personal_number',
            'personal_id',
            'full_name',
            'phone',
            'unit_id',
            'department_id',
        ]), $request->fromVatican());

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json([
            'data' => $result,
            ...($request->returningPerson() === null ? [] : ['message' => 'המשתמש חזר לפעילות כמשתמש רגיל']),
        ], Response::HTTP_CREATED);
    }
}
