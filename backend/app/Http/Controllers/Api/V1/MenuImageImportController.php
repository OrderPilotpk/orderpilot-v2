<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\MenuImageImport\MenuImageImportException;
use App\Domain\Restaurant\MenuImageImport\MenuImageImportService;
use App\Http\Controllers\Controller;
use App\Models\MenuImageImport;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Menu import from image. POST starts a run (202) or returns the earlier run for the same pictures (200, meta.reused); GET returns a
 * run with the items read so far, for the dashboard to poll. Owner and manager only; plan feature menu_image_import (route middleware).
 */
class MenuImageImportController extends Controller
{
    public function __construct(private readonly MenuImageImportService $imports) {}

    public function store(Request $request): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'Workspace context required.', 400);
        }

        $request->validate([
            'images' => 'required|array|min:1|max:'.(int) config('ai.menu_image_import.max_images', 5),
            'images.*' => 'required|file|mimes:jpg,jpeg,png,webp|max:'.(int) config('ai.menu_image_import.max_image_kb', 8192),
        ], [
            'images.required' => 'Choose at least one picture of your menu.',
            'images.max' => 'You can upload at most :max pictures at a time.',
            'images.*.mimes' => 'Only JPG, PNG and WebP pictures can be read.',
            'images.*.max' => 'Each picture must be at most 8 MB.',
        ]);

        try {
            [$import, $reused] = $this->imports->start($business, $request->user(), (array) $request->file('images'));
        } catch (MenuImageImportException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status);
        }

        return ApiResponse::success($this->imports->present($import), ['reused' => $reused], $reused ? 200 : 202);
    }

    public function show(string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        if (! $business) {
            return ApiResponse::error('TENANT_NOT_FOUND', 'Workspace context required.', 400);
        }

        $import = Str::isUuid($id) ? MenuImageImport::withoutGlobalScopes()->where('business_id', $business->id)->whereKey($id)->first() : null;
        if ($import === null) {
            return ApiResponse::error('NOT_FOUND', 'This menu import was not found.', 404);
        }

        return ApiResponse::success($this->imports->present($this->imports->expireIfStale($import)));
    }
}
