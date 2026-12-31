<?php

namespace App\Services;

use App\Domain\Workflow\Transition;
use App\Domain\Workflow\TypeRoute;
use App\Domain\Workflow\Workflow;
use App\Enums\ActionTypeEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FormFieldEnum;
use App\Enums\FormSectionEnum;
use App\Enums\StatusBookingEnum;
use App\Enums\SystemReferenceEnum;
use App\Exceptions\DomainError;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\Comment;
use App\Models\FormField;
use App\Models\Status;
use App\Models\SyncConflict;
use App\Models\SystemReference;
use App\Models\User;
use App\Models\ViceApproverHasBooking;
use App\Support\AccessScope;
use App\Support\DueMoment;
use App\Support\FieldValueValidator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingWorkflowService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly BookingStatusRecorder $recorder,
        private readonly SupplierDetailService $supplierDetails,
    ) {
    }

    public function changeStatus(AccessScope $scope, int $serial, int $targetStatusId, ?string $comment, int $expectedVersion, ?string $idempotencyKey = null, array $values = [], array $supplierDetails = []): array
    {
        $user = $scope->user;
        $comment = Workflow::normalizeComment($comment);
        $values = $this->cleanValues($values);
        $requestHash = hash('sha256', json_encode([$serial, $targetStatusId, $expectedVersion, $comment, $values, ...($supplierDetails === [] ? [] : [$supplierDetails])], JSON_UNESCAPED_UNICODE));

        if ($idempotencyKey !== null && ($replay = $this->replay($user, $idempotencyKey, $requestHash)) !== null) {
            return $replay;
        }

        $target = StatusBookingEnum::tryFrom($targetStatusId) ?? throw new DomainError('סטטוס יעד אינו תקין', 422);

        $this->assertMayChange($scope, Booking::query()->where('serial_number', $serial)->first(), $serial, $target, $comment, $expectedVersion, $values, $supplierDetails, audit: true);

        return DB::transaction(function () use ($scope, $user, $serial, $target, $comment, $expectedVersion, $idempotencyKey, $requestHash, $values, $supplierDetails): array {
            $booking = Booking::query()->where('serial_number', $serial)->lockForUpdate()->first();

            if ($idempotencyKey !== null && ($replay = $this->replay($user, $idempotencyKey, $requestHash)) !== null) {
                return $replay;
            }

            $transition = $this->assertMayChange($scope, $booking, $serial, $target, $comment, $expectedVersion, $values, $supplierDetails, audit: false);

            if (SyncConflict::query()->where('booking_id', $booking->id)->where('state', SyncConflict::STATE_OPEN)->exists()) {
                throw new DomainError('קיימת התנגשות סנכרון פתוחה לקריאה זו. יש ליישב אותה לפני פעולה נוספת.', 409);
            }

            $bookingTypeId = (int) $booking->booking_type_id;
            $route = $scope->workflow()->routeFor($bookingTypeId);
            $webOnly = BookingTypeEnum::isWebOnlyId($bookingTypeId);
            $current = $booking->statusEnum();
            $before = ['status_id' => $current->value, 'version' => (int) $booking->version];
            $cancellationAnswer = $this->cancellationAnswer($current, $target);
            $valueChanges = null;

            if ($route !== null && $transition !== null) {
                $assignmentChange = [];

                if ($transition->assignsActor && $booking->handler_user_id === null) {
                    $assignmentChange = ['handler_user_id' => $user->id, 'handler_assigned_at' => now()];
                } elseif ($transition->releasesHandler && $booking->handler_user_id !== null) {
                    $assignmentChange = ['handler_user_id' => null, 'handler_assigned_at' => null];
                }

                $handlerFields = $this->handlerFields($booking);
                $written = $this->writeHandlerValues($booking, $handlerFields, $values);
                $cleared = $this->clearHandlerValues($booking, $handlerFields, $transition->clearsFields);
                $dueAt = DueMoment::for($route, $target->value, $this->handlerValuesByName($booking, $handlerFields));

                $correlationId = $this->recorder->apply(
                    $booking,
                    $target,
                    $user,
                    'internal',
                    null,
                    $this->actionTypeFor($transition),
                    ['stage_due_at' => $dueAt] + $assignmentChange,
                );

                if ($written !== [] || $cleared !== []) {
                    $valueChanges = ['before' => $cleared, 'after' => $written];
                }
            } else {
                $correlationId = $this->recorder->apply($booking, $target, $user, actionType: $cancellationAnswer);
                $valueChanges = $this->supplierDetails->write($booking, $supplierDetails, $user);
            }

            if ($comment !== '') {
                Comment::query()->create(['booking_id' => $booking->id, 'user_id' => $user->id, 'comment' => $comment]);
            }

            if ($route === null && $cancellationAnswer === null) {
                $this->linkViceApprover($booking, $target, $user, $scope->actingPermissionsFor($booking));
            }

            $this->audit->record([
                'action' => 'booking.status_change',
                'entity_type' => 'booking',
                'entity_id' => $serial,
                'booking_serial' => $serial,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
                'before' => $before + ($valueChanges !== null ? ['values' => $valueChanges['before']] : []),
                'after' => ['status_id' => $target->value, 'version' => (int) $booking->version]
                    + ($booking->parked_status_id !== null ? ['parked_status_id' => (int) $booking->parked_status_id] : [])
                    + ($valueChanges !== null ? ['values' => $valueChanges['after']] : []),
                'reason' => $comment !== '' ? $comment : null,
                'correlation_id' => $correlationId,
            ], $user);

            $result = [
                'serial_number' => $serial,
                'status_id' => $target->value,
                'status_label' => Status::query()->whereKey($target->value)->value('display_name'),
                'version' => (int) $booking->version,
                'correlation_id' => $correlationId,
                'sync_state' => $webOnly ? null : 'pending',
                'message' => $webOnly ? 'הסטטוס עודכן.' : 'הסטטוס עודכן. ההחלטה תועבר לאפליקציה בסבב הסנכרון הבא.',
            ];

            if ($idempotencyKey !== null) {
                DB::table('idempotency_keys')->insert([
                    'user_id' => $user->id,
                    'key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'response' => json_encode($result, JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $result;
        });
    }

    private function assertMayChange(AccessScope $scope, ?Booking $booking, int $serial, StatusBookingEnum $target, string $comment, int $expectedVersion, array $values, array $supplierDetails, bool $audit): ?Transition
    {
        $user = $scope->user;

        if ($booking === null || !$scope->managesBooking($booking->unit_id, (int) $booking->booking_type_id)) {
            $audit && $this->audit->denied('booking.status_change', 'booking', $serial, 'not_visible', $user, ['booking_serial' => $serial]);

            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        if ((int) $booking->version !== $expectedVersion) {
            throw new DomainError('הקריאה עודכנה בינתיים (ייתכן שבאפליקציה). יש לרענן ולבדוק את המצב העדכני.', 409);
        }

        if (!$scope->canSee($booking)) {
            $audit && $this->audit->denied('booking.status_change', 'booking', $serial, 'not_visible', $user, ['booking_serial' => $serial]);

            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        $context = ['booking_serial' => $serial, 'unit_id' => $booking->unit_id, 'booking_type_id' => $booking->booking_type_id];
        $current = $booking->statusEnum();
        $bookingTypeId = (int) $booking->booking_type_id;

        if (Workflow::isRequesterOnly($target, $current)) {
            $audit && $this->audit->denied('booking.status_change', 'booking', $serial, 'requester_only', $user, $context);

            throw new DomainError('ביטול על ידי המזמין מתבצע באפליקציה בלבד', 403);
        }

        $action = $scope->workflow()->actionTo($booking->positionStatus(), $target, $scope->actingPermissionsFor($booking), $bookingTypeId, $booking->holdStatus(), $booking->statusBeforeCancellation());

        if ($action === null) {
            $audit && $this->audit->denied('booking.status_change', 'booking', $serial, "transition {$current->value}->{$target->value} not allowed", $user, $context);

            throw new DomainError('הפעולה אינה זמינה עבורך בשלב הנוכחי של הקריאה', 403);
        }

        $transition = $scope->workflow()->transitionFor($bookingTypeId, $booking->positionStatus(), $target);

        if ($error = Workflow::validateComment($target, $comment, $transition?->commentRequired ?? $action['comment_required'] ?? null, $booking->commentMaxLength())) {
            throw new DomainError($error, 422);
        }

        $this->assertCancellationDeadline($booking, $target);
        $this->supplierDetails->assertMove($scope, $booking, $target, $supplierDetails);

        if ($transition !== null) {
            $this->assertRouteMove($scope->workflow()->routeFor($bookingTypeId), $booking, $transition, $values);
        }

        return $transition;
    }

    private function assertRouteMove(TypeRoute $route, Booking $booking, Transition $transition, array $values): void
    {
        if ($transition->requiresHandler && !$transition->assignsActor && $booking->handler_user_id === null) {
            throw new DomainError('יש להקצות מטפל לפני קביעת מועד התחקיר', 422);
        }

        $handlerFields = $this->handlerFields($booking);
        $errors = [];

        foreach ($values as $fieldId => $value) {
            $field = $handlerFields->get((int) $fieldId);

            if ($field === null) {
                $errors["values.{$fieldId}"][] = 'ניתן לעדכן רק את השדות שממלאים הגורמים המטפלים';
                continue;
            }

            foreach (FieldValueValidator::errorsFor($field, $value) as $error) {
                $errors["values.{$fieldId}"][] = $error;
            }
        }

        $stored = $this->handlerValuesByName($booking, $handlerFields);
        $merged = $stored;

        foreach ($values as $fieldId => $value) {
            if (($field = $handlerFields->get((int) $fieldId)) !== null) {
                $merged[$field->field_name] = $value;
            }
        }

        foreach ($transition->requiredFields as $fieldName) {
            $field = $handlerFields->first(fn (FormField $candidate): bool => $candidate->field_name === $fieldName);

            if ($field !== null && trim((string) ($merged[$fieldName] ?? '')) === '') {
                $errors["values.{$field->id}"][] = FieldValueValidator::requiredMessage($field);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $dueAt = DueMoment::for($route, $transition->to, $merged);

        if ($dueAt !== null && $dueAt->lessThanOrEqualTo(now())) {
            throw new DomainError('מועד התחקיר חייב להיות עתידי', 422);
        }
    }

    private function handlerFields(Booking $booking): Collection
    {
        return FormField::query()
            ->where('booking_type_id', $booking->booking_type_id)
            ->where('unit_id', $booking->unit_id)
            ->section(FormSectionEnum::HANDLER)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
    }

    private function handlerValuesByName(Booking $booking, Collection $handlerFields): array
    {
        if ($handlerFields->isEmpty()) {
            return [];
        }

        $rows = BookingValue::query()
            ->where('booking_id', $booking->id)
            ->whereIn('form_field_id', $handlerFields->keys()->all())
            ->whereNull('option_field_id')
            ->get(['form_field_id', 'value']);

        $byName = [];

        foreach ($rows as $row) {
            $value = $row->value;

            if (is_array($value) && array_is_list($value) && count($value) === 1) {
                $value = $value[0];
            }

            if (is_scalar($value) && (string) $value !== '') {
                $byName[$handlerFields->get((int) $row->form_field_id)->field_name] = (string) $value;
            }
        }

        return $byName;
    }

    private function writeHandlerValues(Booking $booking, Collection $handlerFields, array $values): array
    {
        $written = [];

        foreach ($values as $fieldId => $value) {
            $field = $handlerFields->get((int) $fieldId);

            if ($field === null) {
                continue;
            }

            $isSelect = (int) $field->field_type_id === FieldTypeEnum::SELECT->value;

            BookingValue::query()->updateOrCreate(
                ['booking_id' => $booking->id, 'form_field_id' => $field->id],
                ['option_field_id' => $isSelect ? (int) $value : null, 'value' => $isSelect ? null : (string) $value],
            );

            $written[$field->field_display_name] = (string) $value;
        }

        return $written;
    }

    private function clearHandlerValues(Booking $booking, Collection $handlerFields, array $fieldNames): array
    {
        $fields = $handlerFields->filter(fn (FormField $field): bool => in_array($field->field_name, $fieldNames, true));

        if ($fields->isEmpty()) {
            return [];
        }

        $cleared = [];

        foreach (BookingValue::query()->where('booking_id', $booking->id)->whereIn('form_field_id', $fields->keys()->all())->get() as $row) {
            $value = $row->value;
            $cleared[$fields->get((int) $row->form_field_id)->field_display_name] = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
            $row->delete();
        }

        return $cleared;
    }

    private function actionTypeFor(Transition $transition): ActionTypeEnum
    {
        return match ($transition->direction) {
            Transition::DIRECTION_BACK => ActionTypeEnum::RETURN_STAGE,
            Transition::DIRECTION_REJECT => ActionTypeEnum::REJECT_BOOKING,
            default => ActionTypeEnum::ADVANCE_STAGE,
        };
    }

    private function cancellationAnswer(StatusBookingEnum $current, StatusBookingEnum $target): ?ActionTypeEnum
    {
        if ($current !== StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL) {
            return null;
        }

        return $target === StatusBookingEnum::CANCELED_BY_USER
            ? ActionTypeEnum::APPROVE_BOOKING_CANCELLATION
            : ActionTypeEnum::REJECT_BOOKING_CANCELLATION;
    }

    private function cleanValues(array $values): array
    {
        $clean = [];

        foreach ($values as $fieldId => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value !== '' && ctype_digit((string) $fieldId)) {
                $clean[(int) $fieldId] = $value;
            }
        }

        ksort($clean);

        return $clean;
    }

    private function replay(User $user, string $key, string $requestHash): ?array
    {
        $row = DB::table('idempotency_keys')->where('user_id', $user->id)->where('key', $key)->first();

        if ($row === null) {
            return null;
        }

        if ($row->request_hash !== $requestHash) {
            throw new DomainError('מפתח הפעולה כבר שימש לבקשה אחרת', 422);
        }

        return json_decode($row->response, true);
    }

    private function assertCancellationDeadline(Booking $booking, StatusBookingEnum $target): void
    {
        if ($target !== StatusBookingEnum::CANCELED_BY_APPROVER) {
            return;
        }

        $bookingTypeId = (int) $booking->booking_type_id;

        [$daysReference, $supplyDateField] = match (true) {
            $bookingTypeId === BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId()
                => [SystemReferenceEnum::IN_UNIT_FOOD_CANCELLATION_ADVANCE_DAYS, FormFieldEnum::IN_UNIT_SUPPLY_DATE],
            $bookingTypeId === BookingTypeEnum::OUT_UNIT_FOOD_BOOKING->getBookingTypeId()
                => [SystemReferenceEnum::OUT_UNIT_FOOD_CANCELLATION_ADVANCE_DAYS, FormFieldEnum::OUT_UNIT_SUPPLY_DATE],
            default => [null, null],
        };

        if ($daysReference === null) {
            return;
        }

        $days = (int) (SystemReference::query()
            ->where('unit_id', $booking->unit_id)
            ->where('booking_type_id', $bookingTypeId)
            ->where('name', $daysReference->getSystemReferenceName())
            ->first()?->decodedValue()['cancellation_advance_days'] ?? 0);

        $supplyDate = BookingValue::query()
            ->where('booking_id', $booking->id)
            ->where('form_field_id', $supplyDateField->getFormFieldId())
            ->whereNull('option_field_id')
            ->value('value');

        if ($days <= 0 || !is_string($supplyDate) || $supplyDate === '') {
            return;
        }

        try {
            $deadline = Workflow::lastAllowedCancellation(new \DateTimeImmutable($supplyDate), $days);
        } catch (\Exception) {
            return;
        }

        if (new \DateTimeImmutable() > $deadline) {
            throw new DomainError("לא ניתן לבטל הזמנה זו - יש לבטל לפחות {$days} ימי עסקים לפני תאריך האספקה", 422);
        }
    }

    private function linkViceApprover(Booking $booking, StatusBookingEnum $target, User $user, array $permissionNames): void
    {
        $approved = Workflow::viceApproverAnswer($target, $permissionNames, (int) $booking->booking_type_id);

        if ($approved !== null) {
            ViceApproverHasBooking::remember($booking->id, $user->id, $approved);
        }
    }
}
