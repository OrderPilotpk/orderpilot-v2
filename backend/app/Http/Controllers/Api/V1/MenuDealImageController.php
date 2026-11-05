<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\MenuDealImageService;
use App\Http\Controllers\Controller;
use App\Models\MenuDeal;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MenuDealImageController extends Controller
{
    public function __construct(private readonly MenuDealImageService $images) {}

    /** Public: the picture of a deal, for the web menu. */
    public function show(string $id): Response
    {
        $deal = MenuDeal::query()->find($id);
        $response = $deal ? $this->images->response($deal) : null;

        return $response ?? response('', 404);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $request->validate(['image' => 'required|file|max:5120']);
        $deal = $this->ownDeal($id);

        $deal = $this->images->store($deal, $request->file('image'));

        return ApiResponse::success(['id' => (string) $deal->id, 'image_url' => $deal->image_url]);
    }

    public function destroy(string $id): JsonResponse
    {
        $deal = $this->images->remove($this->ownDeal($id));

        return ApiResponse::success(['id' => (string) $deal->id, 'image_url' => $deal->image_url]);
    }

    /** Only a deal of the signed-in restaurant (anything else is a 404). */
    private function ownDeal(string $id): MenuDeal
    {
        $businessId = CurrentBusinessResolver::id()
            ?? auth()->user()?->business_id
            ?? throw new \RuntimeException('Business ID could not be resolved.');

        return MenuDeal::where('business_id', $businessId)->findOrFail($id);
    }
}
