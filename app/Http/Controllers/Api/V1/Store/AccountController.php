<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\Account\ChangeEmailRequest;
use App\Http\Requests\Store\Account\ChangePasswordRequest;
use App\Http\Requests\Store\Account\TraderApplicationRequest;
use App\Http\Requests\Store\Account\UpdateMeRequest;
use App\Http\Resources\Store\StoreUserResource;
use App\Http\Resources\Store\TraderProfileResource;
use App\Services\AccountService;
use App\Services\TraderStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AccountController extends Controller
{
    public function __construct(private readonly AccountService $account) {}

    public function show(Request $request): StoreUserResource
    {
        return StoreUserResource::make($request->user()->load('traderProfile'));
    }

    public function update(UpdateMeRequest $request): StoreUserResource
    {
        $user = $this->account->updateProfile($request->user(), $request->validated());

        return StoreUserResource::make($user->load('traderProfile'));
    }

    public function changePassword(ChangePasswordRequest $request): Response
    {
        $this->account->changePassword(
            $request->user(),
            $request->string('current_password')->toString(),
            $request->string('password')->toString(),
        );

        return response()->noContent();
    }

    public function changeEmail(ChangeEmailRequest $request): StoreUserResource
    {
        $user = $this->account->changeEmail(
            $request->user(),
            $request->string('current_password')->toString(),
            $request->string('email')->toString(),
        );

        return StoreUserResource::make($user->load('traderProfile'));
    }

    public function trader(Request $request): JsonResponse
    {
        $profile = $request->user()->traderProfile?->load(['governorate', 'district']);

        return response()->json(['data' => $profile ? TraderProfileResource::make($profile)->resolve($request) : null]);
    }

    public function applyAsTrader(TraderApplicationRequest $request, TraderStatusService $traderStatus): JsonResponse
    {
        $profile = $traderStatus->submitApplication($request->user(), $request->validated(), $request->file('cr_image'));

        // 200 even for a new profile, as in the contract (a resource would answer 201).
        return TraderProfileResource::make($profile)->response()->setStatusCode(200);
    }
}
