<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\WebsiteBannerService;
use Symfony\Component\HttpFoundation\Response;

class WebsiteBannerController extends Controller
{
    public function __construct(private readonly WebsiteBannerService $banners) {}

    /** Public: one slider banner of a restaurant's storefront. */
    public function show(string $businessId, string $id): Response
    {
        return $this->banners->response($businessId, $id) ?? response('', 404);
    }
}
