<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Token;
use Symfony\Component\HttpFoundation\Response;

class AuthService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly StorageService $storageService,
    ) {
    }

    public function findUserForLogin(Request $request): User|HttpStatusCodeEnum
    {
        try {
            $personalNumber = (string) $request->input('personal_number');

            if (preg_match('/^\d{7,8}$/', $personalNumber) !== 1) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $user = $this->userService->findForLogin([$personalNumber]);

            return $user && !$user->is_deleted ? $user : HttpStatusCodeEnum::NOT_FOUND;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function loginResponse(User $user): JsonResponse
    {
        // Whoever logs in has at least the user role; the ביטחון מידע / תקשוב types only a person of חט"ל gets on their own.
        $this->userService->ensureUserRole($user, $this->userService->hatalOnlyBookingTypes($user));

        Token::where('user_id', $user->id)->update(['revoked' => true]);

        $tokenName = config('auth.access_token_name');
        $token = $user->createToken($tokenName);

        $roles = $user->roles()->orderBy('id')->pluck('name')->all();

        $permissions = $user->validPermissionNames();

        return response()->json(
            [
                "full name" => $user->full_name,
                "personal_number" => $user->personal_number,
                "role" => $roles,
                "permissions" => $permissions
            ],
            Response::HTTP_CREATED
        )
            ->withCookie(Cookie::make($tokenName, $token->accessToken));
    }

    public function logoutResponse(?User $user): JsonResponse
    {
        try {
            $token = $user?->token();

            // A transient (session) token has nothing to revoke.
            if ($token && method_exists($token, 'revoke')) {
                $token->revoke();
            }

            return response()->json(['message' => 'התנתקות בוצעה בהצלחה'])
                ->withCookie(Cookie::forget(config('auth.access_token_name')));
        } catch (\Exception $e) {
            Log::error('Error in AuthService: logoutResponse function: ' . $e->getMessage());
            $this->storageService->logToS3();
            return response()->json(
                ['message' => HttpStatusCodeEnum::INTERNAL_SERVER_ERROR->getMessage()],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
}
