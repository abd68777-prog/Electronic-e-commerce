<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Requests\Admin\Content\TestimonialRequest;
use App\Http\Resources\Admin\AdminTestimonialResource;
use App\Models\Testimonial;
use App\Services\TestimonialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class TestimonialController extends Controller
{
    public function __construct(private readonly TestimonialService $testimonials) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminTestimonialResource::collection($this->testimonials->all());
    }

    public function store(TestimonialRequest $request): JsonResponse
    {
        return AdminTestimonialResource::make($this->testimonials->create($request->validated()))->response()->setStatusCode(201);
    }

    public function update(TestimonialRequest $request, Testimonial $testimonial): AdminTestimonialResource
    {
        return AdminTestimonialResource::make($this->testimonials->update($testimonial, $request->validated()));
    }

    public function destroy(Testimonial $testimonial): Response
    {
        $this->testimonials->delete($testimonial);

        return response()->noContent();
    }

    public function sort(SortRequest $request): Response
    {
        $this->testimonials->sort($request->ids());

        return response()->noContent();
    }
}
