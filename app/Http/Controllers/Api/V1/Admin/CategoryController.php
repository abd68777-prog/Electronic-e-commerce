<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\CategoryRequest;
use App\Http\Requests\Admin\Catalog\SortRequest;
use App\Http\Resources\Admin\AdminCategoryResource;
use App\Models\Category;
use App\Services\Catalog\CategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class CategoryController extends Controller
{
    public function __construct(private readonly CategoryService $categories) {}

    public function index(): AnonymousResourceCollection
    {
        return AdminCategoryResource::collection($this->categories->tree());
    }

    public function store(CategoryRequest $request): JsonResponse
    {
        return AdminCategoryResource::make($this->categories->create($request->validated()))->response()->setStatusCode(201);
    }

    public function show(Category $category): AdminCategoryResource
    {
        return AdminCategoryResource::make($this->categories->present($category));
    }

    public function update(CategoryRequest $request, Category $category): AdminCategoryResource
    {
        return AdminCategoryResource::make($this->categories->update($category, $request->validated()));
    }

    public function destroy(Category $category): Response
    {
        $this->categories->delete($category);

        return response()->noContent();
    }

    public function sort(SortRequest $request): Response
    {
        $this->categories->sort($request->ids());

        return response()->noContent();
    }
}
