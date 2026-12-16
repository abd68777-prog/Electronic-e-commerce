<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Staff\StaffRequest;
use App\Http\Resources\Admin\StaffMemberResource;
use App\Models\User;
use App\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Staff accounts (staff.manage, the owner only). {id} is a staff member; disabling the owner is
 * 422, any other account 404.
 */
class StaffController extends Controller
{
    public function __construct(private readonly StaffService $staff) {}

    public function index(): AnonymousResourceCollection
    {
        return StaffMemberResource::collection($this->staff->list());
    }

    public function store(StaffRequest $request): JsonResponse
    {
        return StaffMemberResource::make($this->staff->invite($request->validated('name'), $request->validated('email'), $request->user()))
            ->response()
            ->setStatusCode(201);
    }

    public function update(StaffRequest $request, int $id): StaffMemberResource
    {
        return StaffMemberResource::make($this->staff->updateInvited($this->staff->find($id), $request->validated()));
    }

    public function destroy(int $id): Response
    {
        $this->staff->cancelInvite($this->staff->find($id));

        return response()->noContent();
    }

    public function inviteLink(int $id): JsonResponse
    {
        return response()->json(['data' => $this->staff->inviteLink($this->staff->find($id))])->header('Cache-Control', 'no-store');
    }

    public function disable(int $id): StaffMemberResource
    {
        $owner = User::query()->whereKey($id)->where('type', UserType::Owner)->first();

        return StaffMemberResource::make($this->staff->disable($owner ?? $this->staff->find($id)));
    }

    public function enable(int $id): StaffMemberResource
    {
        return StaffMemberResource::make($this->staff->enable($this->staff->find($id)));
    }

    public function resendInvite(Request $request, int $id): JsonResponse
    {
        $this->staff->resendInvite($this->staff->find($id));

        return response()->json(['message' => __('staff.invite_sent')], 202);
    }
}
