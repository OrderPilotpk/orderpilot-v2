<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\Subscriptions\Notifications\NoticeCopyRegistry;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeLocale;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The language (English or Urdu) of this restaurant's subscription e-mails. Read: owner and manager; change: owner only (route middleware). */
class SubscriptionNoticeLanguageController extends Controller
{
    public function show(): JsonResponse
    {
        return ApiResponse::success(['language' => SubscriptionNoticeLocale::forBusiness($this->business()), 'available' => NoticeCopyRegistry::LOCALES]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => 'required|string|in:'.implode(',', NoticeCopyRegistry::LOCALES)]);
        SubscriptionNoticeLocale::set($this->business(), $data['language']);

        return ApiResponse::success(['language' => $data['language'], 'available' => NoticeCopyRegistry::LOCALES]);
    }

    private function business(): \App\Models\Business
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return $business;
    }
}
