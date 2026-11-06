<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\BusinessLogoService;
use Symfony\Component\HttpFoundation\Response;

class BusinessLogoController extends Controller
{
    public function __construct(private readonly BusinessLogoService $logos) {}

    /** Public: a restaurant's logo, for the dashboard, the web menu and the browser tab icon. */
    public function show(string $id): Response
    {
        $business = Business::withoutGlobalScopes()->find($id);
        $response = $business ? $this->logos->response($business) : null;

        return $response ?? response('', 404);
    }
}
