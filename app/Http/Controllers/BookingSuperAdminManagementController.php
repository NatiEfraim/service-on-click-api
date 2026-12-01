<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignAdminRoleRequest;
use App\Http\Requests\RemoveOptionFieldRequest;
use App\Http\Requests\UpdateFormFieldOptionRequest;
use App\Http\Requests\UpdateOptionFieldRequest;
use App\Http\Requests\UpdateStatementRequest;
use App\Services\BookingSuperAdminManagementService;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Http\JsonResponse;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatementShowTimeEnum;
use App\Exceptions\DomainError;
use App\Models\FormField;
use App\Models\OptionField;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;



class BookingSuperAdminManagementController extends Controller
{

    public function __construct(
        private readonly BookingSuperAdminManagementService $bookingSuperAdminManagementService
    ) {
    }

    /**
     * The select editor (and the field-label rename) serves two doors since 2026-12-01: the super-admin group
     * (everything) and the admin group, where an admin - or the ICT desk commander, or the infosec commander -
     * manages only a booking type they administer (admin_{type} / admin_ict_{type} / infosec_officer_{type}), in
     * their own unit. A super admin passes untouched.
     */
    private function assertSelectScope(?int $unitId = null, ?int $bookingTypeId = null, ?int $formFieldId = null, ?int $optionFieldId = null): void
    {
        $user = Auth::user();

        if ($user === null || $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
            return;
        }

        if ($optionFieldId !== null && $formFieldId === null) {
            $formFieldId = (int) OptionField::query()->whereKey($optionFieldId)->value('form_field_id');
        }

        if ($formFieldId !== null) {
            $field = FormField::query()->find($formFieldId);

            if ($field === null) {
                throw new DomainError('אין תוצאות', 404);
            }

            $unitId = (int) $field->unit_id;
            $bookingTypeId = (int) $field->booking_type_id;
        }

        $names = $user->validPermissionNames();
        $administers = $bookingTypeId !== null && (
            in_array(PermissionEnum::ADMIN->keyForId($bookingTypeId), $names, true)
            || in_array(PermissionEnum::ADMIN_ICT->keyForId($bookingTypeId), $names, true)
            || in_array(PermissionEnum::INFOSEC_OFFICER->keyForId($bookingTypeId), $names, true)
        );

        if ($unitId === null || !$administers || (int) $user->unit_id !== $unitId) {
            throw new DomainError('ניהול הבחירות שמור למנהל סוג הקריאה ביחידתו', 403);
        }
    }

    /**
     * PUT …/update-field-label/{formFieldId} - rename a field's Hebrew label (display name ONLY): typed inputs, the
     * Vatican-filled fields and the declaration checkbox included; the shared mobile contract's fields refused.
     */
    public function updateFieldLabel(int $formFieldId, \App\Http\Requests\UpdateFieldLabelRequest $request): JsonResponse
    {
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->updateFieldLabel(
            formFieldId: $formFieldId,
            displayName: (string) $request->input('field_display_name'),
        );

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            return response()->json(['message' => 'שדה זה אינו ניתן לשינוי במסך זה'], Response::HTTP_FORBIDDEN);
        }

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => 'יש להזין שם שדה'], Response::HTTP_BAD_REQUEST),
                default => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /**
     * POST …/infosec-guidelines - upload the real הנחיות ביטחון המידע PDF. Reserved for the three commanders
     * (super admin, מפקד תקשוב, מפקד ביטחון מידע): from the moment it lands, GET /requester/infosec-guidelines
     * serves it to every requester instead of the placeholder.
     */
    public function uploadInfosecGuidelines(\App\Http\Requests\UploadInfosecGuidelinesRequest $request): JsonResponse
    {
        $user = Auth::user();
        $mayUpload = $user !== null && (
            $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())
            || $user->hasRole(RoleEnum::ADMIN_ICT->toSpatieRoleName())
            || $user->hasRole(RoleEnum::INFOSEC_OFFICER->toSpatieRoleName())
        );

        if (!$mayUpload) {
            return response()->json(['message' => 'העלאת ההנחיות שמורה למפקדי ביטחון המידע והתקשוב'], Response::HTTP_FORBIDDEN);
        }

        $result = $this->bookingSuperAdminManagementService->uploadInfosecGuidelines($request->file('file'));

        if ($result !== HttpStatusCodeEnum::OK) {
            return response()->json(['message' => 'שירות האחסון אינו זמין כעת, נסו שוב מאוחר יותר'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json(['message' => 'קובץ ההנחיות הועלה בהצלחה'], Response::HTTP_OK);
    }

    /** Assign/remove admin roles and permissions per booking type. */
    public function assignAdminRole(AssignAdminRoleRequest $request): JsonResponse
    {

        $result = $this->bookingSuperAdminManagementService->assignAdminRole(validated: $request->validated());
        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::UNPROCESSABLE_ENTITY => response()->json(['message' => HttpStatusCodeEnum::UNPROCESSABLE_ENTITY->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }
        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /** List admins, optional ?identifier (personal id or name) filter. */
    public function getAdmins(Request $request): JsonResponse
    {
        $result = $this->bookingSuperAdminManagementService->getAdmins(
            identifier: $request->query('identifier'),
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /** Booking types with the user's is_admin flag. */
    public function getAdminPermissions(string $userUuid): JsonResponse
    {
        $result = $this->bookingSuperAdminManagementService->getAdminPermissions(
            userUuid: $userUuid
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /** Selectable fields/options of a booking type in a unit. */
    public function indexSelects(int $unitId, string $bookingType): JsonResponse
    {
        $this->assertSelectScope(unitId: $unitId, bookingTypeId: \App\Enums\BookingTypeEnum::getBookingTypeIdFromRouteName($bookingType));

        $result = $this->bookingSuperAdminManagementService->indexSelects(
            unitId: $unitId,
            bookingType: $bookingType,
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /** Fetch a form field with its select options. */
    public function getSelectOptions(int $formFieldId): JsonResponse
    {
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->getSelectOptions(
            formFieldId: $formFieldId
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }


    /** Option fields of ?formFieldId, optionally under parent ?optionFieldId. */
    public function getOptions(Request $request): JsonResponse
    {
      
        $this->assertSelectScope(
            formFieldId: $request->query("formFieldId") !== null ? (int) $request->query("formFieldId") : null,
            optionFieldId: $request->query("optionFieldId") !== null ? (int) $request->query("optionFieldId") : null,
        );

        $result = $this->bookingSuperAdminManagementService->getOptions(
            formFieldId: $request->query('formFieldId'),
            optionFieldId: $request->query('optionFieldId'),
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }


    /** Fetch the statement of a booking type. */
    public function getStatement(int $bookingTypeId): JsonResponse
    {
        $result = $this->bookingSuperAdminManagementService->getStatement(
            bookingTypeId: $bookingTypeId
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data'=> $result], Response::HTTP_OK);
    }


    /** Option fields that share the given option's parent. */
    public function getSiblingsOptions(int $optionFieldId): JsonResponse
    {
        $this->assertSelectScope(optionFieldId: $optionFieldId);

        $result = $this->bookingSuperAdminManagementService->getSiblingsOptions(
            optionFieldId: $optionFieldId
        );

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }

    /** Update option names and categories of a field. */
    public function updateSelectOptions(int $formFieldId, UpdateFormFieldOptionRequest $request): JsonResponse
    {

        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->updateSelectOptions(formFieldId: $formFieldId, fieldOptions: $request->input('option_fields'));

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            // A handler field (the route's machinery / the shared mobile contract) or an org-driven field: not edited here.
            return response()->json(["message" => "אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה"], Response::HTTP_FORBIDDEN);
        }

        return match ($result) {
            HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            HttpStatusCodeEnum::OK => response()->json(['message' => 'שינויים עודכנו בהצלחה'], Response::HTTP_OK),
            HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_NOT_FOUND),
            HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
            default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
        };
    }

    /** Sync the nested option_fields tree of a form field. */
    public function updateOptions(int $formFieldId, UpdateOptionFieldRequest $request): JsonResponse
    {
   
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->updateOptions(formFieldId: $formFieldId, fieldOptions: $request->input('option_fields'));

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            // A handler field (the route's machinery / the shared mobile contract) or an org-driven field: not edited here.
            return response()->json(["message" => "אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה"], Response::HTTP_FORBIDDEN);
        }

        return match ($result) {
            HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            HttpStatusCodeEnum::OK => response()->json(['message' => 'שינויים עודכנו בהצלחה'], Response::HTTP_OK),
            HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_NOT_FOUND),
            HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
            default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
        };
    }

    /** Update an existing option or create a new one. */
    public function updateOption(int $formFieldId, UpdateOptionFieldRequest $request): JsonResponse
    {
  
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->updateOption(formFieldId: $formFieldId, fieldOptions: $request->validated());

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            // A handler field (the route's machinery / the shared mobile contract) or an org-driven field: not edited here.
            return response()->json(["message" => "אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה"], Response::HTTP_FORBIDDEN);
        }

        if ($result instanceof HttpStatusCodeEnum) {
            return match ($result) {
                HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
                HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
                HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => 'אין תוצאות'], Response::HTTP_NOT_FOUND),
                HttpStatusCodeEnum::CONFLICT => response()->json(['message' => HttpStatusCodeEnum::CONFLICT->getMessage()], Response::HTTP_CONFLICT),
                default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
            };
        }

        return response()->json(['data' => $result], Response::HTTP_OK);
    }


    /** Delete root options and all their children. */
    public function removeSelectOptions(int $formFieldId, RemoveOptionFieldRequest $request): JsonResponse
    {
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->removeSelectOptions(formFieldId: $formFieldId, fieldOptions: $request->input('option_fields'));

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            // A handler field (the route's machinery / the shared mobile contract) or an org-driven field: not edited here.
            return response()->json(["message" => "אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה"], Response::HTTP_FORBIDDEN);
        }
        return match ($result) {
            HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            HttpStatusCodeEnum::OK => response()->json(['message' => 'שינויים עודכנו בהצלחה'], Response::HTTP_OK),
            HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_NOT_FOUND),
            HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
            default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
        };
    }

    /** Delete a single option by option_id. */
    public function removeOption(int $formFieldId, RemoveOptionFieldRequest $request): JsonResponse
    {
        $this->assertSelectScope(formFieldId: $formFieldId);

        $result = $this->bookingSuperAdminManagementService->removeOption(formFieldId: $formFieldId, fieldOptions: $request->validated());

        if ($result === HttpStatusCodeEnum::FORBIDDEN) {
            // A handler field (the route's machinery / the shared mobile contract) or an org-driven field: not edited here.
            return response()->json(["message" => "אפשרויות של שדה זה אינן ניתנות לעריכה במסך זה"], Response::HTTP_FORBIDDEN);
        }
        return match ($result) {
            HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            HttpStatusCodeEnum::OK => response()->json(['message' => 'שינויים עודכנו בהצלחה'], Response::HTTP_OK),
            HttpStatusCodeEnum::CONFLICT => response()->json(['message' => HttpStatusCodeEnum::CONFLICT->getMessage()], Response::HTTP_CONFLICT),
            HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_NOT_FOUND),
            HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
            default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
        };
    }

    /** Set statement, is_active, show_time (omit = keep). */
    public function updateStatement(int $unitId,int $booingTypeId, UpdateStatementRequest $request): JsonResponse
    {
       
        $result = $this->bookingSuperAdminManagementService->updateStatement(
            unitId: $unitId,
            bookingTypeId: $booingTypeId,
            statement: $request->statement,
            isActive: $request->boolean('is_active'),
            showTime: $request->has('show_time')
                ? StatementShowTimeEnum::from((int) $request->input('show_time'))
                : null,
        );

        return match ($result) {
            HttpStatusCodeEnum::INTERNAL_SERVER_ERROR => response()->json(['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR),
            HttpStatusCodeEnum::BAD_REQUEST => response()->json(['message' => HttpStatusCodeEnum::BAD_REQUEST->getMessage()], Response::HTTP_BAD_REQUEST),
            HttpStatusCodeEnum::OK => response()->json(['message' => 'שינויים עודכנו בהצלחה'], Response::HTTP_OK),
            HttpStatusCodeEnum::NOT_FOUND => response()->json(['message' => HttpStatusCodeEnum::NOT_FOUND->getMessage()], Response::HTTP_BAD_REQUEST),
            default => response()->json(['message' => HttpStatusCodeEnum::NO_CONTENT->getMessage()], Response::HTTP_NO_CONTENT)
        };
    }
}
