<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Services\WorkspaceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly WorkspaceService $workspaceService
    ) {}

    public function show(Request $request): JsonResponse
    {
        $workspace = $this->workspaceService->getCurrentWorkspace($request->user());

        return ApiResponse::success($workspace);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:30',
            'currency' => 'sometimes|string|size:3',
            'timezone' => 'sometimes|string|max:50',
            'hours' => 'sometimes|array',
            'hours.*.day_of_week' => 'required_with:hours|integer|min:0|max:6',
            'hours.*.open_time' => 'required_with:hours|string',
            'hours.*.close_time' => 'required_with:hours|string',
            'hours.*.is_closed' => 'required_with:hours|boolean',
        ]);

        $business = CurrentBusinessResolver::get();
        $this->workspaceService->updateWorkspace($business, $validated);
        $updatedWorkspace = $this->workspaceService->getCurrentWorkspace($request->user());

        return ApiResponse::success($updatedWorkspace);
    }
}
