<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Auth\ForgotPasswordRequest;
use App\Http\Requests\Store\Auth\LoginRequest;
use App\Http\Requests\Store\Auth\RegisterRequest;
use App\Http\Requests\Store\Auth\ResetPasswordRequest;
use App\Http\Resources\Store\StoreUserResource;
use App\Models\User;
use App\Services\Auth\StoreAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    public function __construct(private readonly StoreAuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $this->auth->register($request->validated(), $request->file('cr_image'));

        return $this->authResponse($user, $token, 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        ['user' => $user, 'token' => $token] = $this->auth->login($request->string('email')->toString(), $request->string('password')->toString());

        return $this->authResponse($user, $token);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout($request->user());

        return response()->noContent();
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->auth->sendResetLink($request->string('email')->toString());

        return response()->json(['message' => __('passwords.sent_if_exists')], 202);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->auth->resetPassword($request->string('email')->toString(), $request->string('token')->toString(), $request->string('password')->toString());

        return response()->json(['message' => __('passwords.reset')]);
    }

    private function authResponse(User $user, string $token, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => [
                'token' => $token,
                'user' => StoreUserResource::make($user->load('traderProfile'))->resolve(),
            ],
        ], $status);
    }
}
