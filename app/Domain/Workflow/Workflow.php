<?php

namespace App\Domain\Workflow;

use App\Enums\BookingStageEnum;
use App\Enums\PermissionEnum;
use App\Enums\StatusBookingEnum as Status;

/**
 * The booking route rules, shared by the UI buttons (BookingResource::next_actions) and the server checks (BookingWorkflowService).
 * Turn-based: only the role whose turn it is may act; the admin never acts. Status ids are the mobile app's - never renumber.
 */
final class Workflow
{
    public const COMMENT_MAX_LENGTH = 100;

    public const COMMENT_CHARACTERS = 'א-תA-Za-z0-9 !@#$\'"_.,:/()+-';
    public const COMMENT_REGEX = '~^[' . self::COMMENT_CHARACTERS . ']+$~u';

    public const COMMENT_CHARACTERS_ERROR = 'ההערה יכולה להכיל אותיות בעברית ובאנגלית, ספרות, רווח והסימנים ! @ # $ \' " _ . , : / ( ) + - בלבד';

    public function __construct(
        private readonly array $controlOfficerBookingTypeIds = [],
        private readonly ?int $transportationBookingTypeId = null,
        private readonly ?int $barberBookingTypeId = null,
        private readonly array $waitingForExternalPartyBookingTypeIds = [],
        private readonly array $routes = [],
    ) {
    }


    public function routeFor(int $bookingTypeId): ?TypeRoute
    {
        return $this->routes[$bookingTypeId] ?? null;
    }

    public function hasRoute(int $bookingTypeId): bool
    {
        return isset($this->routes[$bookingTypeId]);
    }

    /** @return array<int, int> */
    public function routeTypeIds(): array
    {
        return array_keys($this->routes);
    }

    public function completedStatusIds(): array
    {
        $ids = [Status::COMPLETED->value];

        foreach ($this->routes as $route) {
            $ids[] = $route->successStatus();
        }

        return array_values(array_unique($ids));
    }

    /** The status a new booking of the type is created in; a gated ICT request starts one step earlier. */
    public function initialStatus(int $bookingTypeId, bool $needsInfosecApproval = false): Status
    {
        $route = $this->routeFor($bookingTypeId);

        if ($route === null) {
            return Status::RECEIVED;
        }

        if ($needsInfosecApproval && $route instanceof Routes\IctServiceDeskRoute && $route->hasInfosecGate()) {
            return Status::from($route->gatedInitialStatus());
        }

        return Status::from($route->initialStatus());
    }

    public function transitionFor(int $bookingTypeId, Status $from, Status $to): ?Transition
    {
        $route = $this->routeFor($bookingTypeId);

        if ($route === null) {
            return null;
        }

        foreach ($route->transitionsFrom($from->value) as $transition) {
            if ($transition->isManual() && $transition->to === $to->value) {
                return $transition;
            }
        }

        return null;
    }

    public function holdsRouteRole(iterable $permissionNames, array $roles, int $bookingTypeId): bool
    {
        $names = is_array($permissionNames) ? $permissionNames : iterator_to_array($permissionNames, false);

        // The commander of the system the type belongs to (מפקד מחנה / מפקד תקשוב / מפקד ביטחון מידע) stands in every
        // role of its route: no step of a type under their command needs anybody else.
        foreach (PermissionEnum::commanderPrefixes() as $commanderPrefix) {
            if (in_array($commanderPrefix . $bookingTypeId, $names, true)) {
                return true;
            }
        }

        foreach ($roles as $role) {
            if (in_array($role->toPermissionEnum()->value . $bookingTypeId, $names, true)) {
                return true;
            }
        }

        return false;
    }

    private function routeActions(TypeRoute $route, Status $current, iterable $permissionNames, int $bookingTypeId): array
    {
        $actions = [];

        foreach ($route->transitionsFrom($current->value) as $transition) {
            if ($transition->isManual() && $this->holdsRouteRole($permissionNames, $transition->roles, $bookingTypeId)) {
                $actions[] = ['status' => Status::from($transition->to), 'label' => $transition->label, 'transition' => $transition];
            }
        }

        return $actions;
    }

    public static function roleFlags(iterable $permissionNames, int $bookingTypeId): array
    {
        $names = is_array($permissionNames) ? $permissionNames : iterator_to_array($permissionNames, false);
        $has = fn (PermissionEnum $permission): bool => in_array($permission->value . $bookingTypeId, $names, true);

        return [
            'isControlOfficer' => $has(PermissionEnum::TRANSPORTATION_CONTROL_OFFICER) || $has(PermissionEnum::OUT_UNIT_FOOD_CONTROL_OFFICER),
            'isViceApprover' => $has(PermissionEnum::VICE_APPROVER),
            'isApprover' => $has(PermissionEnum::APPROVER),
            // View and manage only - an admin never acts on a booking.
            'isAdmin' => $has(PermissionEnum::ADMIN),
        ];
    }

    public function hasControlOfficerStage(int $bookingTypeId): bool
    {
        return in_array($bookingTypeId, $this->controlOfficerBookingTypeIds, true);
    }

    public function hasWaitingForExternalParty(int $bookingTypeId): bool
    {
        return in_array($bookingTypeId, $this->waitingForExternalPartyBookingTypeIds, true);
    }

    private function isBarberBooking(int $bookingTypeId): bool
    {
        return $this->barberBookingTypeId !== null && $bookingTypeId === $this->barberBookingTypeId;
    }

    private function barberStageOf(Status $status): BookingStageEnum
    {
        return $status->isTerminal() || $status === Status::APPROVED_BY_BARBER ? BookingStageEnum::CLOSED : BookingStageEnum::BARBER;
    }

    /** Who or what a booking in this status is waiting for. */
    public function stageOf(Status $status, int $bookingTypeId): BookingStageEnum
    {
        if (($route = $this->routeFor($bookingTypeId)) !== null) {
            return $route->stageOf($status->value);
        }

        if ($this->isBarberBooking($bookingTypeId)) {
            return $this->barberStageOf($status);
        }

        return match (true) {
            $status->isTerminal() => BookingStageEnum::CLOSED,
            $status === Status::RECEIVED => $this->hasControlOfficerStage($bookingTypeId) ? BookingStageEnum::CONTROL_OFFICER : BookingStageEnum::VICE_APPROVER,
            $status->isWaitingForViceApprover() => BookingStageEnum::VICE_APPROVER,
            $status->isWaitingForApprover() => BookingStageEnum::APPROVER,
            $status === Status::PENDING_FILE => BookingStageEnum::SUPPLIER_FILES,
            $status === Status::PENDING_PROCESSING => BookingStageEnum::SUPPLIER_APPROVAL,
            $status === Status::PENDING_APPROVED => BookingStageEnum::SUPPLIER_NUMBER,
            $status === Status::WAITING_FOR_EXTERNAL_PARTY => BookingStageEnum::EXTERNAL_PARTY,
            $status === Status::APPROVED => BookingStageEnum::REALIZATION,
            default => BookingStageEnum::CLOSED,
        };
    }

    public function allowedTransitions(Status $current, array $flags, int $bookingTypeId, ?Status $hold = null): array
    {
        $transitions = [];
        $isTransportation = $this->transportationBookingTypeId !== null && $bookingTypeId === $this->transportationBookingTypeId;

        $holds = function (array &$transitions) use ($current, $isTransportation): void {
            if (!$isTransportation) {
                return;
            }

        $labels = [
            Status::PENDING_FILE->value => 'העבר לממתין לקבצים מהלקוח',
            Status::PENDING_PROCESSING->value => 'העבר לממתין לאישור ספק',
            Status::PENDING_APPROVED->value => 'העבר לממתין למספר ספק',
        ];
        $moves = [];

            foreach ([Status::PENDING_FILE, Status::PENDING_PROCESSING, Status::PENDING_APPROVED] as $hold) {
                if ($hold !== $current) {
                    $transitions[] = ['status' => $hold, 'label' => $labels[$hold->value]];
                }
            }
        };

        switch ($this->stageOf($current, $bookingTypeId)) {
            case BookingStageEnum::CONTROL_OFFICER:
                if (!empty($flags['isControlOfficer'])) {
                    $transitions[] = ['status' => Status::CONTROL_OFFICER_APPROVED, 'label' => 'אישור והעברה לגורם המטפל'];
                    $transitions[] = ['status' => Status::CONTROL_OFFICER_REJECTED, 'label' => 'דחייה'];
                    $holds($transitions);
                }
                break;

            case BookingStageEnum::VICE_APPROVER:
                if (!empty($flags['isViceApprover'])) {
                    $transitions[] = ['status' => Status::VICE_APPROVER_APPROVED, 'label' => 'אישור והעברה למפקד התחום'];
                    $transitions[] = ['status' => Status::VICE_APPROVER_REJECTED, 'label' => 'דחייה'];
                    $holds($transitions);
                }
                break;

            case BookingStageEnum::APPROVER:
            case BookingStageEnum::SUPPLIER_FILES:
            case BookingStageEnum::SUPPLIER_APPROVAL:
            case BookingStageEnum::SUPPLIER_NUMBER:
                if (!empty($flags['isApprover'])) {
                    $transitions[] = ['status' => Status::APPROVED, 'label' => 'אישור סופי'];
                    $transitions[] = ['status' => Status::REJECTED, 'label' => 'דחייה סופית'];
                    $holds($transitions);
                }
                break;

            case BookingStageEnum::REALIZATION:
                if ($this->barberBookingTypeId !== null && $bookingTypeId === $this->barberBookingTypeId && !empty($flags['isViceApprover'])) {
                    $transitions[] = ['status' => Status::APPROVED_BY_BARBER, 'label' => 'אישור על ידי הספר'];
                }

                if (!empty($flags['isApprover'])) {
                    if ($bookingTypeId !== $this->barberBookingTypeId) {
                        $transitions[] = ['status' => Status::COMPLETED, 'label' => 'סיום קריאה'];
                    }

                    $transitions[] = ['status' => Status::CANCELED_BY_APPROVER, 'label' => 'ביטול קריאה'];
                }
                break;

            case BookingStageEnum::BARBER_DONE:
                if (!empty($flags['isApprover'])) {
                    $transitions[] = ['status' => Status::COMPLETED, 'label' => 'סיום קריאה'];
                    $transitions[] = ['status' => Status::CANCELED_BY_APPROVER, 'label' => 'ביטול קריאה'];
                }
                break;

            case BookingStageEnum::CLOSED:
                break;
        }

        return $transitions;
    }

    /** Single source for the UI buttons and the server check. @param iterable<string> $permissionNames @return array<int, array{status: Status, label: string}> */
    public function availableActions(Status $current, iterable $permissionNames, int $bookingTypeId): array
    {
        return $this->allowedTransitions($current, self::roleFlags($permissionNames, $bookingTypeId), $bookingTypeId);
    }

    /** @param iterable<string> $permissionNames */
    public function canChangeTo(Status $current, Status $target, iterable $permissionNames, int $bookingTypeId, ?Status $hold = null): bool
    {
        foreach ($this->availableActions($current, $permissionNames, $bookingTypeId, $hold) as $action) {
            if ($action['status'] === $target) {
                return true;
            }
        }

        return false;
    }

    public function canEditValues(Status $current, iterable $permissionNames, int $bookingTypeId): bool
    {
        if (($route = $this->routeFor($bookingTypeId)) !== null) {
            $roles = $route->handlerFieldStatuses()[$this->routePosition($route, $current)] ?? null;

            return $roles !== null && $this->holdsRouteRole($permissionNames, $roles, $bookingTypeId);
        }

        if ($current->isTerminal() || $current === Status::APPROVED || $current === Status::APPROVED_BY_BARBER) {
            return false;
        }

        return $this->turnTransitions($current, self::roleFlags($permissionNames, $bookingTypeId), $bookingTypeId) !== [];
    }

    public function routePosition(TypeRoute $route, Status $current): int
    {
        if (in_array($current->value, $route->statusIds(), true) || $current->isTerminal()) {
            return $current->value;
        }

        return $route->initialStatus();
    }

    /** Statuses only the requester may set (mobile app only). */
    public static function isRequesterOnly(Status $target): bool
    {
        return $target === Status::CANCELED_BY_USER;
    }

    public static function validateComment(Status $target, ?string $comment, ?bool $required = null): ?string
    {
        $comment = self::normalizeComment($comment);
        $required ??= in_array($target, [Status::CONTROL_OFFICER_REJECTED, Status::VICE_APPROVER_REJECTED, Status::REJECTED, Status::CANCELED_BY_APPROVER, Status::CANCELED_BY_BARBER], true);

        if ($required && $comment === '') {
            return 'יש לצרף הערה לביצוע פעולה זו';
        }

        if ($comment === '') {
            return null;
        }

        if (mb_strlen($comment) > self::COMMENT_MAX_LENGTH) {
            return 'ההערה ארוכה מ-' . self::COMMENT_MAX_LENGTH . ' תווים';
        }

        if (!preg_match(self::COMMENT_REGEX, $comment)) {
            return self::COMMENT_CHARACTERS_ERROR;
        }

        return null;
    }

    public static function normalizeComment(?string $comment): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $comment));
    }

    public static function sanitizeComment(?string $comment): ?string
    {
        $comment = (string) preg_replace('~[^' . self::COMMENT_CHARACTERS . ']+~u', '', self::normalizeComment($comment));
        $comment = trim(mb_substr($comment, 0, self::COMMENT_MAX_LENGTH));

        return $comment === '' ? null : $comment;
    }

    public static function lastAllowedCancellation(\DateTimeImmutable $supplyDate, int $businessDays): \DateTimeImmutable
    {
        $day = $supplyDate->setTime(0, 0);
        $left = $businessDays;

        while ($left > 0) {
            $day = $day->modify('-1 day');
            $weekday = (int) $day->format('w');

            if ($weekday !== 5 && $weekday !== 6) {
                $left--;
            }
        }

        return $day->setTime(23, 59, 59);
    }
}
