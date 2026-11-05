<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Restaurant\Services\MenuItemImageService;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Services\MenuService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MenuItemImageController extends Controller
{
    public function __construct(
        private readonly MenuService $menuService,
        private readonly MenuItemImageService $images
    ) {}

    /** Public: the picture of a dish, for the dashboard, the web menu and the table QR menu. */
    public function show(string $id): Response
    {
        $item = MenuItem::withoutGlobalScopes()->find($id);
        $response = $item ? $this->images->response($item) : null;

        return $response ?? response('', 404);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $request->validate(['image' => 'required|file|max:5120']);
        $item = $this->menuService->getMenuItem($id);

        $item = $this->images->store($item, $request->file('image'));

        return ApiResponse::success(['id' => (string) $item->id, 'image_url' => $item->image_url]);
    }

    public function destroy(string $id): JsonResponse
    {
        $item = $this->menuService->getMenuItem($id);

        $item = $this->images->remove($item);

        return ApiResponse::success(['id' => (string) $item->id, 'image_url' => $item->image_url]);
    }
}
