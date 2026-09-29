<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Http\Controllers\Controller;
use App\Models\MenuFlyer;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MenuFlyerController extends Controller
{
    public function __construct(
        private readonly MenuFlyerService $flyerService = new MenuFlyerService()
    ) {}

    /**
     * Get all uploaded menu flyers for the current business.
     */
    public function index(Request $request): JsonResponse
    {
        $businessId = (string) (
            $request->attributes->get('business_id')
            ?? $request->user()?->business_id
            ?? $request->header('X-Business-Id')
        );
        if (!$businessId) {
            $flyers = MenuFlyer::latest()->get();
        } else {
            // Retrieve verified flyers with deliverable URLs
            $flyers = $this->flyerService->getUsableFlyers($businessId);
        }

        return ApiResponse::success($flyers);
    }

    /**
     * Upload a new menu flyer image or document.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,png,jpg,jpeg,webp',
                'max:2048', // 2 MB in KB
            ],
        ], [
            'file.required' => 'Please select a file to upload.',
            'file.mimes' => 'Supported formats are PDF, PNG, JPG, JPEG, and WEBP.',
            'file.max' => 'File size must not exceed 2 MB.',
        ]);

        $businessId = (string) (
            $request->attributes->get('business_id')
            ?? $request->user()?->business_id
            ?? $request->header('X-Business-Id')
        );

        $count = MenuFlyer::where('business_id', $businessId)->count();
        if ($count >= 5) {
            return ApiResponse::error('LIMIT_EXCEEDED', 'Maximum limit of 5 files reached. Delete an existing file before uploading a new one.', 422);
        }

        $file = $request->file('file');
        $flyer = $this->flyerService->storeFlyer($file, $businessId);

        return ApiResponse::success($flyer, [], 201);
    }

    /**
     * Delete a menu flyer and remove physical file from assigned storage disk.
     */
    public function destroy(string $id): JsonResponse
    {
        $flyer = MenuFlyer::findOrFail($id);

        $this->flyerService->deleteFlyer($flyer);

        return ApiResponse::success(['message' => 'Menu flyer deleted successfully.']);
    }
}
