<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Coupons\CouponCodeRequest;
use App\Http\Requests\Admin\Coupons\CouponIndexRequest;
use App\Http\Requests\Admin\Coupons\CouponRequest;
use App\Http\Resources\Admin\AdminCouponResource;
use App\Http\Resources\Admin\AdminCouponUsageResource;
use App\Http\Resources\Concerns\PaginatesResponse;
use App\Models\Coupon;
use App\Services\CouponService;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Admin coupons and the orders that used them.
 */
class CouponController extends Controller
{
    use PaginatesResponse;

    public function __construct(private readonly CouponService $coupons) {}

    public function index(CouponIndexRequest $request): JsonResponse
    {
        return $this->paginated($this->coupons->listQuery($request->filters()), AdminCouponResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT);
    }

    public function codeAvailable(CouponCodeRequest $request): JsonResponse
    {
        $except = $request->validated('except');

        return response()->json(['data' => [
            'available' => $this->coupons->isCodeAvailable($request->validated('code'), $except === null ? null : (int) $except),
        ]]);
    }

    public function store(CouponRequest $request): JsonResponse
    {
        return AdminCouponResource::make($this->coupons->create($request->validated()))->response()->setStatusCode(201);
    }

    public function show(Coupon $coupon): AdminCouponResource
    {
        return AdminCouponResource::make($this->coupons->present($coupon));
    }

    public function update(CouponRequest $request, Coupon $coupon): AdminCouponResource
    {
        return AdminCouponResource::make($this->coupons->update($coupon, $request->validated()));
    }

    public function destroy(Coupon $coupon): Response
    {
        $this->coupons->delete($coupon);

        return response()->noContent();
    }

    public function usages(Coupon $coupon): JsonResponse
    {
        return $this->paginated($this->coupons->usagesQuery($coupon), AdminCouponUsageResource::class, PerPage::ADMIN_MAX, PerPage::ADMIN_DEFAULT);
    }
}
