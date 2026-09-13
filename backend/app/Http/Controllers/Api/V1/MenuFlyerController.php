<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MenuFlyer;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MenuFlyerController extends Controller
{
    /**
     * Get all uploaded menu flyers for the current business.
     */
    public function index(): JsonResponse
    {
        $flyers = MenuFlyer::latest()->get();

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

        $count = MenuFlyer::count();
        if ($count >= 5) {
            return ApiResponse::error('LIMIT_EXCEEDED', 'Maximum limit of 5 files reached. Delete an existing file before uploading a new one.', 422);
        }

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType() ?? 'application/octet-stream';
        $fileSize = $file->getSize();

        // Store file securely in public disk under menu-flyers directory
        $filename = Str::uuid() . '.' . $extension;
        $filePath = $file->storeAs('menu-flyers', $filename, 'public');

        // Generate public URL
        $fileUrl = asset('storage/' . $filePath);

        $flyer = MenuFlyer::create([
            'original_name' => $originalName,
            'file_path' => $filePath,
            'file_url' => $fileUrl,
            'file_size' => $fileSize,
            'mime_type' => $mimeType,
            'extension' => $extension,
            'status' => 'ready',
        ]);

        return ApiResponse::success($flyer, [], 201);
    }

    /**
     * Delete a menu flyer and remove physical file from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        $flyer = MenuFlyer::findOrFail($id);

        // Delete physical file from storage disk if exists
        if ($flyer->file_path && Storage::disk('public')->exists($flyer->file_path)) {
            Storage::disk('public')->delete($flyer->file_path);
        }

        $flyer->delete();

        return ApiResponse::success(['message' => 'Menu flyer deleted successfully.']);
    }
}
