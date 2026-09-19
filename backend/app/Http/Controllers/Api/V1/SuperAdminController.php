<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\WhatsAppService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class SuperAdminController extends Controller
{
    /**
     * Platform KPIs & Overview metrics
     */
    public function overview(): JsonResponse
    {
        $totalBusinesses = Business::count();
        $activeBusinesses = Business::where('is_active', true)->count();
        $suspendedBusinesses = Business::where('is_active', false)->count();

        $totalUsers = User::count();
        $totalOrders = RestaurantOrder::count();
        $totalRevenue = (float) RestaurantOrder::where('status', '!=', 'cancelled')->sum('total');

        $totalMessages = Message::count();
        $aiMessages = Message::where('sender_type', 'ai')->count();
        $humanMessages = Message::where('sender_type', 'agent')->count();
        $aiAutomationRate = $totalMessages > 0
            ? round(($aiMessages / $totalMessages) * 100, 1)
            : 0;

        $whatsappConnectedCount = WhatsAppConnection::where('status', 'connected')->count();
        $aiConversationsCount = Conversation::count();

        // Businesses distribution by vertical type
        $typeCounts = DB::table('businesses')
            ->select('type', DB::raw('count(*) as count'))
            ->groupBy('type')
            ->pluck('count', 'type')
            ->toArray();

        // Growth Trend (30 days)
        $growthTrend = collect(range(29, 0))->map(function ($daysAgo) {
            $targetDate = now()->subDays($daysAgo)->endOfDay();
            $count = Business::where('created_at', '<=', $targetDate)->count();
            return [
                'date' => $targetDate->format('M d'),
                'businesses' => $count,
                'days_ago' => $daysAgo,
            ];
        })->values();

        // Platform Activity Volume (Last 7 days) - Real activity, zero if none
        $platformActivity = collect(range(6, 0))->map(function ($daysAgo) {
            $date = now()->subDays($daysAgo);
            $startOfDay = (clone $date)->startOfDay();
            $endOfDay = (clone $date)->endOfDay();

            $aiCount = Message::where('sender_type', 'ai')
                ->whereBetween('created_at', [$startOfDay, $endOfDay])
                ->count();
            $waCount = Message::whereBetween('created_at', [$startOfDay, $endOfDay])->count();
            $txCount = RestaurantOrder::whereBetween('created_at', [$startOfDay, $endOfDay])->count();

            return [
                'day' => $date->format('D'),
                'date' => $date->format('M d'),
                'aiConversations' => $aiCount,
                'whatsappMessages' => $waCount,
                'transactions' => $txCount,
            ];
        })->values();

        return ApiResponse::success([
            'kpis' => [
                'total_businesses' => $totalBusinesses,
                'active_businesses' => $activeBusinesses,
                'suspended_businesses' => $suspendedBusinesses,
                'total_users' => $totalUsers,
                'total_orders' => $totalOrders,
                'total_revenue' => $totalRevenue,
                'total_messages' => $totalMessages,
                'ai_messages' => $aiMessages,
                'human_messages' => $humanMessages,
                'ai_automation_rate' => $aiAutomationRate,
                'whatsapp_connected' => $whatsappConnectedCount,
                'ai_conversations' => $aiConversationsCount,
            ],
            'businesses_by_type' => [
                'restaurant' => (int) ($typeCounts['restaurant'] ?? 0),
                'salon' => (int) ($typeCounts['salon'] ?? 0),
                'clinic' => (int) ($typeCounts['clinic'] ?? 0),
                'ecommerce' => (int) ($typeCounts['ecommerce'] ?? 0),
                'agency' => (int) ($typeCounts['agency'] ?? 0),
                'other' => (int) ($typeCounts['other'] ?? 0),
            ],
            'growth_trend' => $growthTrend,
            'platform_activity' => $platformActivity,
            'recent_businesses' => Business::latest()
                ->take(6)
                ->get()
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'name' => $b->name,
                    'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                    'owner_name' => $b->users->first()?->name ?? 'N/A',
                    'is_active' => (bool) $b->is_active,
                    'ai_enabled' => $b->isAiEnabled(),
                    'whatsapp_status' => $b->whatsappConnection?->status ?? 'disconnected',
                    'created_at' => $b->created_at?->toIso8601String(),
                ]),
        ]);
    }

    /**
     * List all businesses / tenant stores with search & pagination
     */
    public function businesses(Request $request): JsonResponse
    {
        $query = Business::query()->with(['users', 'whatsappConnection']);

        if ($request->filled('search')) {
            $search = strtolower($request->query('search'));
            $query->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                ->orWhereRaw('LOWER(phone) LIKE ?', ["%{$search}%"]);
        }

        if ($request->filled('vertical')) {
            $query->where('type', $request->query('vertical'));
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status === 'active') {
                $query->where('is_active', true);
            } elseif ($status === 'suspended') {
                $query->where('is_active', false);
            }
        }

        $businesses = $query->latest()->paginate(20);

        $items = collect($businesses->items())->map(function ($b) {
            $owner = $b->users->first();
            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');
            $waConn = $b->whatsappConnection;

            return [
                'id' => $b->id,
                'name' => $b->name,
                'slug' => $b->slug,
                'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                'phone' => $b->phone,
                'is_active' => (bool) $b->is_active,
                'ai_enabled' => $b->isAiEnabled(),
                'owner' => $owner ? [
                    'id' => $owner->id,
                    'name' => $owner->name,
                    'email' => $owner->email,
                ] : null,
                'whatsapp' => [
                    'status' => $waConn?->status ?? 'disconnected',
                    'phone' => $waConn?->phone ?? $b->phone,
                ],
                'stats' => [
                    'orders_count' => $orderCount,
                    'revenue' => $totalRevenue,
                ],
                'created_at' => $b->created_at?->toIso8601String(),
            ];
        });

        return ApiResponse::success([
            'data' => $items,
            'meta' => [
                'current_page' => $businesses->currentPage(),
                'last_page' => $businesses->lastPage(),
                'per_page' => $businesses->perPage(),
                'total' => $businesses->total(),
            ],
        ]);
    }

    /**
     * Show single business 360 detail
     */
    /**
     * Show single business 360 detail for all tabs
     */
    public function showBusiness(string $id): JsonResponse
    {
        $business = Business::with(['users', 'whatsappConnection'])->find($id);

        if (!$business) {
            return ApiResponse::error('Business not found', 404);
        }

        $orderCount = RestaurantOrder::where('business_id', $business->id)->count();
        $completedOrders = RestaurantOrder::where('business_id', $business->id)->whereIn('status', ['completed', 'delivered'])->count();
        $pendingOrders = RestaurantOrder::where('business_id', $business->id)->whereIn('status', ['pending', 'new', 'confirmed', 'preparing', 'ready'])->count();
        $cancelledOrders = RestaurantOrder::where('business_id', $business->id)->where('status', 'cancelled')->count();
        $totalRevenue = (float) RestaurantOrder::where('business_id', $business->id)->where('status', '!=', 'cancelled')->sum('total');
        $customersCount = DB::table('customers')->where('business_id', $business->id)->count();

        // 1. Users List
        $users = $business->users->map(fn ($u) => [
            'id' => (string) $u->id,
            'businessId' => (string) $business->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $business->phone ?? 'N/A',
            'role' => 'Owner',
            'status' => 'active',
            'joinedAt' => $u->created_at?->diffForHumans() ?? 'Recent',
            'lastLoginAt' => $u->updated_at?->diffForHumans() ?? 'Recent',
        ]);

        // 2. WhatsApp Connection
        $waConn = $business->whatsappConnection;
        $waIncoming = Message::where('business_id', $business->id)->where('sender_type', 'customer')->count();
        $waOutgoing = Message::where('business_id', $business->id)->whereIn('sender_type', ['ai', 'agent', 'system'])->count();
        $waAiReplies = Message::where('business_id', $business->id)->where('sender_type', 'ai')->count();
        $waHumanReplies = Message::where('business_id', $business->id)->where('sender_type', 'agent')->count();
        $lastIncomingMsg = Message::where('business_id', $business->id)->where('sender_type', 'customer')->latest('created_at')->first();

        // 3. AI Usage & Knowledge
        $businessAiMessages = Message::where('business_id', $business->id)->where('sender_type', 'ai')->count();
        $businessConversationsCount = Conversation::where('business_id', $business->id)->count();
        $businessToolCallsCount = Message::where('business_id', $business->id)->where('sender_type', 'ai')->whereNotNull('metadata')->count();
        $businessAiFailures = Message::where('business_id', $business->id)->where('status', 'failed')->count();
        $faqs = Schema::hasTable('knowledge_faqs')
            ? DB::table('knowledge_faqs')->where('business_id', $business->id)->get()->map(fn ($f) => [
                'id' => (string) $f->id,
                'name' => $f->question ?? 'FAQ Item',
                'type' => 'FAQ',
                'itemCount' => 1,
                'status' => 'indexed',
            ])
            : (Schema::hasTable('knowledge_sources')
                ? DB::table('knowledge_sources')->where('business_id', $business->id)->get()->map(fn ($f) => [
                    'id' => (string) $f->id,
                    'name' => $f->name ?? 'Knowledge Source',
                    'type' => $f->type ?? 'Source',
                    'itemCount' => 1,
                    'status' => 'indexed',
                ])
                : collect());

        // 4. Activity Audit Trail for this business
        $activityLogs = collect();
        $recentMsgs = Message::where('business_id', $business->id)->latest('created_at')->take(15)->get();
        foreach ($recentMsgs as $m) {
            $activityLogs->push([
                'id' => 'act-msg-' . $m->id,
                'actorName' => $m->sender_type === 'ai' ? 'Gemini AI Bot' : ($m->sender_type === 'agent' ? 'Human Agent' : 'WhatsApp Customer'),
                'actorRole' => $m->sender_type === 'ai' ? 'AI Engine' : ($m->sender_type === 'agent' ? 'Operator' : 'Customer'),
                'action' => $m->sender_type === 'ai' ? 'AI Reply Sent' : 'Message Received',
                'details' => substr($m->content ?? '[Attachment]', 0, 100),
                'timestamp' => $m->created_at?->diffForHumans() ?? 'Just now',
                'created_at' => $m->created_at?->toIso8601String(),
            ]);
        }
        $recentOrds = RestaurantOrder::where('business_id', $business->id)->latest('created_at')->take(15)->get();
        foreach ($recentOrds as $o) {
            $activityLogs->push([
                'id' => 'act-ord-' . $o->id,
                'actorName' => $o->customer_name ?? 'Customer',
                'actorRole' => 'Customer',
                'action' => 'Order ' . strtoupper($o->status),
                'details' => "Order #ORD-" . substr($o->id, 0, 6) . " for PKR " . number_format((float) ($o->total ?? 0)),
                'timestamp' => $o->created_at?->diffForHumans() ?? 'Just now',
                'created_at' => $o->created_at?->toIso8601String(),
            ]);
        }
        $activityLogs = $activityLogs->sortByDesc('created_at')->values();

        // 5. Operations / Orders list for Overview tab
        $recentOrders = RestaurantOrder::where('business_id', $business->id)
            ->latest()
            ->take(10)
            ->get()
            ->map(fn ($o) => [
                'id' => (string) $o->id,
                'code' => 'ORD-' . substr($o->id, 0, 6),
                'title' => 'Order (' . strtoupper($o->status) . ')',
                'customerName' => $o->customer_name ?? 'Customer',
                'amount' => (float) ($o->total ?? 0),
                'status' => $o->status,
                'type' => $o->type ?? 'delivery',
                'timestamp' => $o->created_at?->diffForHumans() ?? 'Just now',
                'details' => $o->delivery_address ?? $o->customer_phone ?? '',
            ]);

        $avgLatency = (int) \App\Models\AiRun::where('business_id', $business->id)->avg('latency_ms');

        return ApiResponse::success([
            'id' => (string) $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
            'ownerName' => $business->users->first()?->name ?? 'N/A',
            'email' => $business->users->first()?->email ?? 'N/A',
            'phone' => $business->phone ?? 'N/A',
            'status' => $business->is_active ? 'active' : 'suspended',
            'plan' => $business->plan ?? 'No plan assigned',
            'whatsappStatus' => $waConn?->status ?? 'disconnected',
            'whatsappNumber' => $waConn?->display_phone_number ?? $waConn?->phone ?? $business->phone ?? 'N/A',
            'aiEnabled' => $business->isAiEnabled(),
            'onboardingStatus' => 'complete',
            'joinedAt' => $business->created_at?->toIso8601String(),
            'lastActiveAt' => $business->updated_at?->diffForHumans() ?? 'Just now',
            'address' => $business->metadata['address'] ?? null,
            'timezone' => $business->timezone ?? 'Asia/Karachi',
            'currency' => $business->currency ?? 'PKR',
            'users' => $users,
            'whatsapp' => [
                'id' => $waConn?->id,
                'status' => $waConn?->status ?? 'disconnected',
                'number' => $waConn?->status === 'connected' ? ($waConn->display_phone_number ?? $waConn->phone ?? 'Linked') : 'Not Connected',
                'connectionMethod' => $waConn?->isMetaCloud() ? 'Meta WhatsApp Cloud API' : 'Baileys Multi-Device',
                'connectedSince' => $waConn?->status === 'connected' && $waConn->connected_at ? $waConn->connected_at->diffForHumans() : 'N/A',
                'qr_code' => $waConn?->qr_code,
                'lastIncomingAt' => $lastIncomingMsg?->created_at?->diffForHumans() ?? 'Never',
                'incomingCount' => $waIncoming,
                'outgoingCount' => $waOutgoing,
                'aiRepliesCount' => $waAiReplies,
                'humanRepliesCount' => $waHumanReplies,
                'recentErrors' => $waConn?->last_error ? [
                    [
                        'id' => 'err-wa-1',
                        'type' => 'session_disconnected',
                        'message' => $waConn->last_error,
                        'timestamp' => $waConn->updated_at?->diffForHumans() ?? 'Recently',
                        'details' => 'Socket disconnect or API authentication error',
                    ]
                ] : [],
            ],
            'ai' => [
                'enabled' => $business->isAiEnabled(),
                'model' => config('ai.gemini.model', 'gemini-2.0-flash'),
                'conversationsCount' => $businessConversationsCount,
                'messagesCount' => $businessAiMessages,
                'toolCallsCount' => $businessToolCallsCount,
                'failedCount' => $businessAiFailures,
                'humanTakeoversCount' => Conversation::where('business_id', $business->id)->where('requires_human', true)->count(),
                'avgResponseTimeMs' => $avgLatency > 0 ? $avgLatency : null,
                'tokensUsed' => null,
                'toolBreakdown' => [],
                'knowledgeSources' => $faqs,
            ],
            'subscription' => $business->plan ? [
                'plan' => $business->plan,
                'status' => $business->is_active ? 'active' : 'suspended',
            ] : null,
            'feature_access' => [
                [
                    'featureKey' => 'baileys_gateway',
                    'featureName' => 'Baileys Web Gateway (QR Scan)',
                    'description' => 'Direct QR scan connection via Baileys socket for personal or business numbers without Meta Developer setup.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('baileys_gateway'),
                    'finalAccess' => $business->hasFeature('baileys_gateway'),
                    'overrideReason' => $business->getFeatureOverrideReason('baileys_gateway'),
                ],
                [
                    'featureKey' => 'meta_cloud_api',
                    'featureName' => 'WhatsApp Cloud API (Meta Coexistence)',
                    'description' => 'Official Meta Cloud API integration with phone WhatsApp coexistence, permanent tokens, and WABA templates.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('meta_cloud_api'),
                    'finalAccess' => $business->hasFeature('meta_cloud_api'),
                    'overrideReason' => $business->getFeatureOverrideReason('meta_cloud_api'),
                ],
                [
                    'featureKey' => 'ai_bot',
                    'featureName' => 'AI Customer Service Bot',
                    'description' => 'Autonomous Gemini AI assistant handling customer conversations, inquiries, and FAQs on WhatsApp.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('ai_bot'),
                    'finalAccess' => $business->hasFeature('ai_bot'),
                    'overrideReason' => $business->getFeatureOverrideReason('ai_bot'),
                ],
                [
                    'featureKey' => 'catalog_sync',
                    'featureName' => 'Product & Catalog Sync',
                    'description' => 'Exposes live menu items, categories, variants, and pricing to AI search and customer browsing in chat.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('catalog_sync'),
                    'finalAccess' => $business->hasFeature('catalog_sync'),
                    'overrideReason' => $business->getFeatureOverrideReason('catalog_sync'),
                ],
                [
                    'featureKey' => 'order_placement',
                    'featureName' => 'Automated Order Placement',
                    'description' => 'Allows AI and table-ordering to create, calculate totals, and record live orders into the kitchen dashboard.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('order_placement'),
                    'finalAccess' => $business->hasFeature('order_placement'),
                    'overrideReason' => $business->getFeatureOverrideReason('order_placement'),
                ],
                [
                    'featureKey' => 'voice_ordering',
                    'featureName' => 'Voice Order Processing',
                    'description' => 'Speech-to-text multimodal AI transcription for Urdu/English customer voice notes sent in WhatsApp.',
                    'planAccess' => false,
                    'adminOverride' => $business->getFeatureOverride('voice_ordering'),
                    'finalAccess' => $business->hasFeature('voice_ordering'),
                    'overrideReason' => $business->getFeatureOverrideReason('voice_ordering'),
                ],
                [
                    'featureKey' => 'analytics',
                    'featureName' => 'Advanced Business Analytics',
                    'description' => 'In-depth reporting on revenue, order conversion rates, peak rush hours, and customer trends.',
                    'planAccess' => true,
                    'adminOverride' => $business->getFeatureOverride('analytics'),
                    'finalAccess' => $business->hasFeature('analytics'),
                    'overrideReason' => $business->getFeatureOverrideReason('analytics'),
                ],
                [
                    'featureKey' => 'broadcast',
                    'featureName' => 'WhatsApp Broadcast Campaigns',
                    'description' => 'Bulk promotional messaging and deals distribution to opted-in customer contact lists.',
                    'planAccess' => false,
                    'adminOverride' => $business->getFeatureOverride('broadcast'),
                    'finalAccess' => $business->hasFeature('broadcast'),
                    'overrideReason' => $business->getFeatureOverrideReason('broadcast'),
                ],
            ],
            'metrics' => [
                'customersCount' => $customersCount,
                'newCustomersCount' => max(0, (int)($customersCount * 0.2)),
                'returningCustomersCount' => max(0, (int)($customersCount * 0.8)),
                'revenue' => $totalRevenue,
                'totalTransactions' => $orderCount,
                'completedTransactions' => $completedOrders,
                'pendingTransactions' => $pendingOrders,
                'cancelledTransactions' => $cancelledOrders,
                'avgOrderValue' => $orderCount > 0 ? round($totalRevenue / $orderCount) : 0,
            ],
            'activity_logs' => $activityLogs,
            'recent_operations' => $recentOrders,
        ]);
    }

    /**
     * Toggle active/suspended status for a business store
     */
    public function toggleBusinessStatus(Request $request, string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $business->is_active = !$business->is_active;
        $business->save();

        // If the business was just suspended, revoke active user sessions
        if (!$business->is_active) {
            foreach ($business->users as $user) {
                if (!$user->isSuperAdmin()) {
                    $hasOtherActive = $user->businesses()
                        ->where('businesses.id', '!=', $business->id)
                        ->where('businesses.is_active', true)
                        ->wherePivot('is_active', true)
                        ->exists();

                    if (!$hasOtherActive) {
                        $user->tokens()->delete();
                    }
                }
            }
        }

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'is_active' => (bool) $business->is_active,
            'message' => $business->is_active ? 'Business store activated.' : 'Business store suspended.',
        ]);
    }

    /**
     * Toggle AI bot reply capability for a business store
     */
    public function toggleBusinessAi(Request $request, string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $metadata = $business->metadata ?? [];
        $currentAiState = $business->isAiEnabled();
        $newAiState = !$currentAiState;

        $metadata['ai_active'] = $newAiState;
        $metadata['ai_enabled'] = $newAiState;
        $business->ai_enabled = $newAiState;
        $business->metadata = $metadata;
        $business->save();

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'ai_enabled' => $newAiState,
            'message' => $newAiState ? 'AI bot auto-replies enabled.' : 'AI bot auto-replies disabled.',
        ]);
    }

    /**
     * Issue store impersonation context for superadmin support access
     */
    public function impersonateToken(string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $owner = $business->users()->first();

        return ApiResponse::success([
            'business' => [
                'id' => $business->id,
                'name' => $business->name,
                'slug' => $business->slug,
                'type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
                'currency' => $business->currency ?? 'PKR',
                'is_active' => (bool) $business->is_active,
                'features' => [
                    'broadcast' => $business->hasFeature('broadcast'),
                    'analytics' => $business->hasFeature('analytics'),
                    'ai_bot' => $business->hasFeature('ai_bot'),
                    'whatsapp_gateway' => $business->hasFeature('whatsapp_gateway'),
                ],
            ],
            'owner' => $owner ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ] : null,
            'message' => 'Impersonation context prepared successfully.',
        ]);
    }

    /**
     * Disconnect WhatsApp connection for a business
     */
    public function disconnectWhatsApp(string $id, WhatsAppService $whatsAppService): JsonResponse
    {
        $business = Business::findOrFail($id);
        $success = $whatsAppService->disconnect($business);

        return ApiResponse::success([
            'message' => 'WhatsApp disconnected successfully for ' . $business->name,
            'success' => $success,
        ]);
    }

    /**
     * Reconnect WhatsApp connection for a business
     */
    public function reconnectWhatsApp(string $id, WhatsAppService $whatsAppService): JsonResponse
    {
        $business = Business::findOrFail($id);
        $result = $whatsAppService->reconnect($business);

        return ApiResponse::success([
            'message' => 'WhatsApp reconnection initiated for ' . $business->name,
            'result' => $result,
        ]);
    }

    /**
     * Generate fresh QR code for WhatsApp connection for a business
     */
    public function generateQrWhatsApp(string $id, WhatsAppService $whatsAppService): JsonResponse
    {
        $business = Business::findOrFail($id);
        $connection = $whatsAppService->getConnection($business);

        // If currently connected or has existing session, clean disconnect first
        if ($connection->status === 'connected') {
            $whatsAppService->disconnect($business);
        }

        $result = $whatsAppService->connect($business);
        $connection->refresh();

        return ApiResponse::success([
            'message' => 'Fresh QR code generated for ' . $business->name,
            'status' => $connection->status,
            'qr_code' => $connection->qr_code ?? $result['qr_code'] ?? null,
        ]);
    }

    /**
     * Infrastructure & Service Health Monitor
     */
    public function systemHealth(): JsonResponse
    {
        // 1. Database check
        $dbStatus = 'healthy';
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $dbStatus = 'down: ' . $e->getMessage();
        }

        // 2. Gateway service check (port 3001)
        $gatewayStatus = 'down';
        try {
            $res = Http::timeout(2)->get('http://127.0.0.1:3001/health');
            if ($res->successful()) {
                $gatewayStatus = 'healthy';
            }
        } catch (\Throwable $e) {
            $gatewayStatus = 'offline';
        }

        // 3. Gemini API check
        $geminiModel = config('ai.gemini.model', 'gemini-3.6-flash');
        $geminiStatus = 'configured (' . $geminiModel . ')';

        return ApiResponse::success([
            'timestamp' => now()->toIso8601String(),
            'services' => [
                'backend_api' => [
                    'name' => 'Laravel Backend API',
                    'status' => 'healthy',
                    'version' => '1.0.0',
                    'php_version' => PHP_VERSION,
                ],
                'database' => [
                    'name' => 'Database Engine',
                    'status' => $dbStatus,
                    'driver' => config('database.default'),
                ],
                'wa_gateway' => [
                    'name' => 'Baileys WhatsApp Gateway (port 3001)',
                    'status' => $gatewayStatus,
                ],
                'ai_engine' => [
                    'name' => 'Gemini AI Orchestrator',
                    'status' => $geminiStatus,
                    'model' => $geminiModel,
                ],
            ],
        ]);
    }

    /**
     * WhatsApp Gateway Sessions matrix across all stores
     */
    public function gatewaySessions(): JsonResponse
    {
        $businesses = Business::with('whatsappConnection')->get();

        $todayStart = now()->startOfDay();

        $totalMessagesToday = Message::where('created_at', '>=', $todayStart)->count();
        $totalFailedMessages = Message::where('status', 'failed')
            ->where('created_at', '>=', $todayStart)
            ->count();

        $connectedCount = 0;
        $disconnectedCount = 0;
        $pendingCount = 0;

        $sessions = $businesses->map(function ($business) use (&$connectedCount, &$disconnectedCount, &$pendingCount) {
            $conn = $business->whatsappConnection;

            $status = $conn?->status ?? 'setup_pending';
            if ($status === 'connected') {
                $connectedCount++;
            } elseif ($status === 'disconnected') {
                $disconnectedCount++;
            } else {
                $pendingCount++;
            }

            $number = $conn?->display_phone_number
                ?? $conn?->phone_number_id
                ?? $conn?->phone
                ?? $business->phone
                ?? 'Not Configured';

            $method = $conn
                ? ($conn->isMetaCloud() ? 'Meta Cloud API' : 'Baileys Multi-Device')
                : 'Not Set';

            $lastIncomingMsg = Message::where('business_id', $business->id)
                ->where('sender_type', 'customer')
                ->latest('created_at')
                ->first();

            $lastOutgoingMsg = Message::where('business_id', $business->id)
                ->whereIn('sender_type', ['ai', 'agent', 'system'])
                ->latest('created_at')
                ->first();

            $incomingCount = Message::where('business_id', $business->id)
                ->where('sender_type', 'customer')
                ->count();

            $outgoingCount = Message::where('business_id', $business->id)
                ->whereIn('sender_type', ['ai', 'agent', 'system'])
                ->count();

            $aiCount = Message::where('business_id', $business->id)
                ->where('sender_type', 'ai')
                ->count();

            $agentCount = Message::where('business_id', $business->id)
                ->where('sender_type', 'agent')
                ->count();

            $failedCount = Message::where('business_id', $business->id)
                ->where('status', 'failed')
                ->count();

            $lastIncomingAt = $lastIncomingMsg?->created_at
                ? $lastIncomingMsg->created_at->diffForHumans()
                : ($conn?->last_seen_at ? $conn->last_seen_at->diffForHumans() : 'Never');

            $lastOutgoingAt = $lastOutgoingMsg?->created_at
                ? $lastOutgoingMsg->created_at->diffForHumans()
                : 'Never';

            $lastSyncAt = $conn?->updated_at
                ? $conn->updated_at->diffForHumans()
                : 'Never';

            $connectedSince = $conn?->connected_at
                ? $conn->connected_at->diffForHumans()
                : ($conn?->created_at ? $conn->created_at->diffForHumans() : 'N/A');

            $recentErrors = [];
            if ($conn?->last_error) {
                $recentErrors[] = [
                    'id' => 'err-' . $conn->id,
                    'timestamp' => $conn->updated_at?->diffForHumans() ?? 'Recent',
                    'message' => $conn->last_error,
                    'details' => 'Gateway socket/API failure',
                ];
            }

            return [
                'id' => $conn?->id ?? ('conn-' . $business->id),
                'businessId' => (string) $business->id,
                'business_id' => (string) $business->id,
                'businessName' => $business->name,
                'business_name' => $business->name,
                'businessType' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
                'business_type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
                'number' => $number,
                'phone' => $number,
                'status' => $status,
                'connectionMethod' => $method,
                'connectedSince' => $connectedSince,
                'lastSyncAt' => $lastSyncAt,
                'lastIncomingAt' => $lastIncomingAt,
                'lastOutgoingAt' => $lastOutgoingAt,
                'incomingCount' => $incomingCount,
                'outgoingCount' => $outgoingCount,
                'aiRepliesCount' => $aiCount,
                'humanRepliesCount' => $agentCount,
                'failedCount' => $failedCount,
                'recentErrors' => $recentErrors,
            ];
        });

        return ApiResponse::success([
            'total_connections' => $businesses->count(),
            'connected_count' => $connectedCount,
            'disconnected_count' => $disconnectedCount,
            'pending_count' => $pendingCount,
            'messages_today' => $totalMessagesToday,
            'failed_messages_today' => $totalFailedMessages,
            'sessions' => $sessions->values(),
        ]);
    }

    /**
     * AI Engine Request & Quota Usage statistics
     */
    public function aiUsageStats(): JsonResponse
    {
        $activeModel = config('ai.gemini.model', 'gemini-2.0-flash');
        $todayStart = now()->startOfDay();

        $totalConversations = Conversation::count();
        $totalAiMessages = Message::where('sender_type', 'ai')->count();
        $todayAiMessages = Message::where('sender_type', 'ai')
            ->where('created_at', '>=', $todayStart)
            ->count();

        $totalToolCalls = Message::where('sender_type', 'ai')
            ->whereNotNull('metadata')
            ->count();

        $totalFailures = Message::where('status', 'failed')->count();
        $overallAvgLatency = (int) \App\Models\AiRun::avg('latency_ms');

        $businesses = Business::all()->map(function ($b) use ($activeModel) {
            $convCount = Conversation::where('business_id', $b->id)->count();
            $msgCount = Message::where('business_id', $b->id)->where('sender_type', 'ai')->count();
            $toolsCount = Message::where('business_id', $b->id)->where('sender_type', 'ai')->whereNotNull('metadata')->count();
            $failedCount = Message::where('business_id', $b->id)->where('status', 'failed')->count();
            $avgLatency = (int) \App\Models\AiRun::where('business_id', $b->id)->avg('latency_ms');

            $lastAiMsg = Message::where('business_id', $b->id)
                ->where('sender_type', 'ai')
                ->latest('created_at')
                ->first();

            return [
                'id' => (string) $b->id,
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'businessType' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                'aiEnabled' => $b->isAiEnabled(),
                'model' => $activeModel,
                'conversationsCount' => $convCount,
                'messagesCount' => $msgCount,
                'toolCallsCount' => $toolsCount,
                'failedCount' => $failedCount,
                'avgResponseTimeMs' => $avgLatency > 0 ? $avgLatency : null,
                'lastUsedAt' => $lastAiMsg?->created_at ? $lastAiMsg->created_at->diffForHumans() : 'Never',
            ];
        });

        // Grouped AI Errors analysis based on actual database records
        $failedToolMessages = Message::where('status', 'failed')->whereNotNull('metadata')->get();
        $failedGenericMessages = Message::where('status', 'failed')->whereNull('metadata')->get();

        $groupedErrors = [
            [
                'category' => 'Tool Execution Errors',
                'count' => $failedToolMessages->count(),
                'desc' => 'Catalog query or cart tool invocation exceptions',
                'businessId' => $failedToolMessages->first()?->business_id ?? $businesses->first()['id'] ?? null,
                'businessName' => $failedToolMessages->first()?->business?->name ?? $businesses->first()['businessName'] ?? 'Platform Global',
            ],
            [
                'category' => 'Model Timeout / 429 Quota',
                'count' => Message::where('status', 'failed')->where('created_at', '>=', $todayStart)->count(),
                'desc' => 'Gemini API daily request rate limits or network timeout',
                'businessId' => $businesses->first()['id'] ?? null,
                'businessName' => $businesses->first()['businessName'] ?? 'Platform Global',
            ],
            [
                'category' => 'Knowledge Base / Vector RAG',
                'count' => 0,
                'desc' => 'Vector embeddings semantic search lookup exceptions',
                'businessId' => $businesses->first()['id'] ?? null,
                'businessName' => $businesses->first()['businessName'] ?? 'Platform Global',
            ],
            [
                'category' => 'Structured Payload Parse Failures',
                'count' => $failedGenericMessages->count(),
                'desc' => 'Invalid JSON structure or schema validation errors from model output',
                'businessId' => $failedGenericMessages->first()?->business_id ?? $businesses->first()['id'] ?? null,
                'businessName' => $failedGenericMessages->first()?->business?->name ?? $businesses->first()['businessName'] ?? 'Platform Global',
            ],
        ];

        return ApiResponse::success([
            'active_model' => $activeModel,
            'fallback_models' => ['gemini-2.0-flash'],
            'total_conversations' => $totalConversations,
            'total_ai_messages' => $totalAiMessages,
            'today_ai_messages' => $todayAiMessages,
            'total_tool_calls' => $totalToolCalls,
            'total_failures' => $totalFailures,
            'avg_response_time_ms' => $overallAvgLatency > 0 ? $overallAvgLatency : null,
            'daily_quota_limit' => null,
            'status' => 'operational',
            'businesses' => $businesses->values(),
            'grouped_errors' => $groupedErrors,
        ]);
    }

    /**
     * Real-Time Platform Audit & Activity Logs Matrix
     */
    public function activityLogs(Request $request): JsonResponse
    {
        $activities = collect();

        // 1. WhatsApp & AI Message Events
        $recentMessages = Message::with('business')
            ->latest('created_at')
            ->take(40)
            ->get();

        foreach ($recentMessages as $msg) {
            $isAi = $msg->sender_type === 'ai';
            $isAgent = $msg->sender_type === 'agent';

            $actorName = $isAi ? 'Gemini AI Bot' : ($isAgent ? 'Human Agent' : 'WhatsApp Customer');
            $actorRole = $isAi ? 'AI Engine' : ($isAgent ? 'Store Operator' : 'Customer');
            $action = $isAi ? 'AI Auto-Reply Sent' : ($isAgent ? 'Agent Reply Sent' : 'Inbound WhatsApp Message');
            $actionType = $isAi ? 'ai' : 'whatsapp';

            $contentPreview = $msg->content ? (mb_strlen($msg->content) > 100 ? mb_substr($msg->content, 0, 100) . '...' : $msg->content) : '[Media / Attachment]';

            $activities->push([
                'id' => 'msg-' . $msg->id,
                'created_at' => $msg->created_at?->toIso8601String(),
                'timestamp' => $msg->created_at?->diffForHumans() ?? 'Just now',
                'actorName' => $actorName,
                'actorRole' => $actorRole,
                'action' => $action,
                'actionType' => $actionType,
                'businessId' => (string) $msg->business_id,
                'businessName' => $msg->business?->name ?? 'System Store',
                'details' => $contentPreview,
                'status' => $msg->status === 'failed' ? 'error' : 'success',
            ]);
        }

        // 2. Orders & Transactions Events
        $recentOrders = RestaurantOrder::with('business')
            ->latest('created_at')
            ->take(30)
            ->get();

        foreach ($recentOrders as $ord) {
            $statusLabel = strtoupper($ord->status ?? 'pending');
            $activities->push([
                'id' => 'ord-' . $ord->id,
                'created_at' => $ord->created_at?->toIso8601String(),
                'timestamp' => $ord->created_at?->diffForHumans() ?? 'Just now',
                'actorName' => $ord->customer_name ?? 'WhatsApp Customer',
                'actorRole' => 'Customer',
                'action' => 'Order ' . $statusLabel,
                'actionType' => 'user',
                'businessId' => (string) $ord->business_id,
                'businessName' => $ord->business?->name ?? 'System Store',
                'details' => "Order #ORD-" . substr($ord->id, 0, 6) . " for PKR " . number_format((float) ($ord->total ?? 0)) . " placed (" . ($ord->type ?? 'delivery') . ")",
                'status' => $ord->status === 'cancelled' ? 'warning' : 'success',
            ]);
        }

        // 3. WhatsApp Transport Sessions Events
        $recentConnections = WhatsAppConnection::with('business')
            ->latest('updated_at')
            ->take(20)
            ->get();

        foreach ($recentConnections as $conn) {
            $activities->push([
                'id' => 'conn-' . $conn->id,
                'created_at' => $conn->updated_at?->toIso8601String(),
                'timestamp' => $conn->updated_at?->diffForHumans() ?? 'Recently',
                'actorName' => $conn->isMetaCloud() ? 'Meta Cloud API Gateway' : 'Baileys Multi-Device Gateway',
                'actorRole' => 'Transport Engine',
                'action' => 'WhatsApp Session ' . strtoupper($conn->status),
                'actionType' => 'whatsapp',
                'businessId' => (string) $conn->business_id,
                'businessName' => $conn->business?->name ?? 'System Store',
                'details' => "Transport socket status updated to {$conn->status}" . ($conn->last_error ? " (Last error: {$conn->last_error})" : ''),
                'status' => $conn->status === 'connected' ? 'success' : ($conn->status === 'disconnected' ? 'error' : 'warning'),
            ]);
        }

        // 4. Business Stores Events
        $recentBusinesses = Business::latest('created_at')
            ->take(20)
            ->get();

        foreach ($recentBusinesses as $b) {
            $activities->push([
                'id' => 'biz-' . $b->id,
                'created_at' => $b->created_at?->toIso8601String(),
                'timestamp' => $b->created_at?->diffForHumans() ?? 'Recently',
                'actorName' => $b->users->first()?->name ?? 'Store Owner',
                'actorRole' => 'Store Owner',
                'action' => 'Store Registered',
                'actionType' => 'business',
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'details' => "New " . ($b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant')) . " store onboarded with phone " . ($b->phone ?? 'N/A'),
                'status' => 'success',
            ]);
        }

        // Sort chronologically descending (newest first)
        $sortedActivities = $activities->sortByDesc('created_at')->values();

        // Optional filtering by search query or actionType
        if ($request->filled('search')) {
            $q = strtolower($request->query('search'));
            $sortedActivities = $sortedActivities->filter(function ($item) use ($q) {
                return str_contains(strtolower($item['actorName']), $q)
                    || str_contains(strtolower($item['action']), $q)
                    || str_contains(strtolower($item['details']), $q)
                    || str_contains(strtolower($item['businessName']), $q);
            })->values();
        }

        if ($request->filled('type') && $request->query('type') !== 'all') {
            $targetType = $request->query('type');
            $sortedActivities = $sortedActivities->filter(function ($item) use ($targetType) {
                return $item['actionType'] === $targetType;
            })->values();
        }

        if ($request->filled('business_id') && $request->query('business_id') !== 'all') {
            $bId = (string) $request->query('business_id');
            $sortedActivities = $sortedActivities->filter(function ($item) use ($bId) {
                return isset($item['businessId']) && (string) $item['businessId'] === $bId;
            })->values();
        }


        return ApiResponse::success([
            'total' => $sortedActivities->count(),
            'activities' => $sortedActivities,
        ]);
    }

    /**
     * List all platform users with business associations
     */
    public function users(Request $request): JsonResponse
    {
        $query = User::query()->with('businesses');

        if ($request->filled('search')) {
            $search = strtolower($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                  ->orWhereRaw('LOWER(email) LIKE ?', ["%{$search}%"]);
            });
        }

        $usersList = $query->latest()->get()->map(function ($u) {
            $biz = $u->businesses->first();
            return [
                'id' => (string) $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $biz?->phone ?? 'N/A',
                'role' => $u->is_super_admin ? 'Super Admin' : ($biz ? 'Owner' : 'Staff'),
                'status' => 'active',
                'businessId' => $biz ? (string) $biz->id : null,
                'businessName' => $biz?->name ?? 'Platform Admin',
                'joinedAt' => $u->created_at ? $u->created_at->format('M d, Y') : 'Recent',
                'lastLoginAt' => $u->updated_at ? $u->updated_at->diffForHumans() : 'Recently',
            ];
        });

        return ApiResponse::success([
            'total' => $usersList->count(),
            'users' => $usersList,
        ]);
    }

    /**
     * Plans, features, and active subscriptions statistics
     */
    public function plans(): JsonResponse
    {
        $businesses = Business::with(['users', 'whatsappConnection'])->get();

        $starterCount = $businesses->where('plan', 'Starter')->count();
        $proCount = $businesses->where('plan', 'Pro')->count();
        $businessCount = $businesses->where('plan', 'Business')->count();

        $subscriptions = $businesses->map(function ($b) {
            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');
            return [
                'id' => 'sub-' . $b->id,
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'planName' => $b->plan ?? 'No plan assigned',
                'billingCycle' => $b->plan ? 'monthly' : null,
                'status' => $b->is_active ? 'active' : 'suspended',
                'amount' => $b->plan === 'Starter' ? 4999 : ($b->plan === 'Business' ? 24999 : ($b->plan === 'Pro' ? 12999 : 0)),
                'currency' => 'PKR',
                'nextBillingDate' => null,
                'joinedAt' => $b->created_at ? $b->created_at->format('M d, Y') : 'Recent',
                'ordersCount' => $orderCount,
                'totalRevenue' => $totalRevenue,
            ];
        });

        $plans = [
            [
                'id' => 'plan-starter',
                'name' => 'Starter',
                'price' => 4999,
                'currency' => 'PKR',
                'billingCycle' => 'monthly',
                'activeSubscribers' => $starterCount,
                'features' => ['Up to 500 WhatsApp Messages', 'Basic AI Bot', '1 Staff Account', 'Standard Support'],
            ],
            [
                'id' => 'plan-pro',
                'name' => 'Pro',
                'price' => 12999,
                'currency' => 'PKR',
                'billingCycle' => 'monthly',
                'activeSubscribers' => $proCount,
                'features' => ['Unlimited WhatsApp Messages', 'Gemini AI Assistant', 'Up to 5 Staff Accounts', 'Priority Support', 'Full Analytics'],
            ],
            [
                'id' => 'plan-business',
                'name' => 'Business',
                'price' => 24999,
                'currency' => 'PKR',
                'billingCycle' => 'monthly',
                'activeSubscribers' => $businessCount,
                'features' => ['Custom Integrations', 'Dedicated AI Bot Tuning', 'Unlimited Staff Accounts', '24/7 VIP Support', 'Multi-location Management'],
            ],
        ];

        return ApiResponse::success([
            'plans' => $plans,
            'subscriptions' => $subscriptions,
        ]);
    }

    /**
     * Update feature override setting for a specific business
     */
    public function updateFeatureOverride(Request $request, string $id): JsonResponse
    {
        $business = Business::find($id);
        if (!$business) {
            return ApiResponse::error('Business not found', 404);
        }

        $validated = $request->validate([
            'feature_key' => 'required|string',
            'admin_override' => 'nullable|boolean',
            'reason' => 'nullable|string',
        ]);

        $metadata = $business->metadata ?? [];
        $overrides = $metadata['feature_overrides'] ?? [];

        if ($validated['admin_override'] === null) {
            unset($overrides[$validated['feature_key']]);
        } else {
            $overrides[$validated['feature_key']] = [
                'enabled' => (bool) $validated['admin_override'],
                'reason' => $validated['reason'] ?? '',
                'updated_at' => now()->toIso8601String(),
            ];
        }

        $metadata['feature_overrides'] = $overrides;
        $business->metadata = $metadata;
        $business->save();

        if ($validated['feature_key'] === 'baileys_gateway' && $validated['admin_override'] === false) {
            try {
                $whatsAppService = app(\App\Services\WhatsAppService::class);
                $whatsAppService->disconnect($business);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to disconnect Baileys on feature override: ' . $e->getMessage());
            }
        }

        if (($validated['feature_key'] === 'baileys_gateway' || $validated['feature_key'] === 'meta_cloud_api') && $validated['admin_override'] === false) {
            $conn = $business->whatsappConnection;
            if ($conn && $conn->status !== 'connected') {
                $conn->update([
                    'status' => 'disconnected',
                    'qr_code' => null,
                ]);
            }
        }

        return ApiResponse::success([
            'message' => 'Feature override updated successfully',
            'feature_key' => $validated['feature_key'],
            'enabled' => $business->hasFeature($validated['feature_key']),
            'override' => $business->getFeatureOverride($validated['feature_key']),
            'reason' => $business->getFeatureOverrideReason($validated['feature_key']),
        ]);
    }

    /**
     * Get platform settings
     */
    public function settings(): JsonResponse
    {
        $settingRecord = \Illuminate\Support\Facades\DB::table('system_settings')
            ->where('key', 'platform_settings')
            ->first();

        $hasSecret = !empty(config('services.whatsapp_gateway.secret')) || !empty(env('GATEWAY_SECRET'));

        $defaultSettings = [
            'general' => [
                'platformName' => 'OrderPilot',
                'supportEmail' => 'support@orderpilot.ai',
                'defaultCurrency' => 'PKR',
                'defaultTimezone' => 'Asia/Karachi',
                'allowPublicSignups' => true,
                'maintenanceMode' => false,
            ],
            'defaults' => [
                'defaultPlan' => null,
                'trialDays' => 14,
                'autoVerifyEmails' => true,
                'maxTeamMembersPerBusiness' => 5,
            ],
            'businessTypes' => [
                'restaurant' => true,
                'retail' => true,
                'services' => true,
                'grocery' => true,
            ],
            'gateway' => [
                'baileysServerUrl' => config('services.whatsapp_gateway.url', 'http://localhost:3001'),
                'metaCloudWebhookUrl' => config('app.url') . '/api/v1/whatsapp/events',
                'session_secret_configured' => $hasSecret,
                'enableCoexistence' => true,
            ],
            'aiEngine' => [
                'defaultModel' => config('ai.gemini.model', 'gemini-2.0-flash'),
                'maxTokensPerReply' => 400,
                'ragSimilarityThreshold' => 0.75,
                'fallbackToHuman' => true,
            ],
            'notifications' => [
                'adminNewSignupAlerts' => true,
                'gatewayDisconnections' => true,
                'aiFailureSpikes' => true,
                'dailyReportEmail' => 'admin@orderpilot.ai',
            ],
        ];

        if ($settingRecord && !empty($settingRecord->value)) {
            $savedSettings = json_decode($settingRecord->value, true);
            if (is_array($savedSettings)) {
                $settings = array_replace_recursive($defaultSettings, $savedSettings);
                $settings['gateway']['session_secret_configured'] = $hasSecret;
                unset($settings['gateway']['sessionSecret']);
                return ApiResponse::success($settings);
            }
        }

        return ApiResponse::success($defaultSettings);
    }

    /**
     * Update platform settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'general' => 'nullable|array',
            'general.platformName' => 'nullable|string|max:100',
            'general.supportEmail' => 'nullable|email|max:150',
            'general.defaultCurrency' => 'nullable|string|max:10',
            'general.defaultTimezone' => 'nullable|string|max:50',
            'general.allowPublicSignups' => 'nullable|boolean',
            'general.maintenanceMode' => 'nullable|boolean',
            'defaults' => 'nullable|array',
            'defaults.defaultPlan' => 'nullable|string|in:Starter,Pro,Business',
            'defaults.trialDays' => 'nullable|integer|min:0|max:365',
            'defaults.autoVerifyEmails' => 'nullable|boolean',
            'defaults.maxTeamMembersPerBusiness' => 'nullable|integer|min:1|max:100',
            'businessTypes' => 'nullable|array',
            'gateway' => 'nullable|array',
            'gateway.baileysServerUrl' => 'nullable|url|max:255',
            'gateway.metaCloudWebhookUrl' => 'nullable|url|max:255',
            'gateway.enableCoexistence' => 'nullable|boolean',
            'aiEngine' => 'nullable|array',
            'notifications' => 'nullable|array',
        ]);

        \Illuminate\Support\Facades\DB::table('system_settings')->updateOrInsert(
            ['key' => 'platform_settings'],
            [
                'value' => json_encode($validated),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return ApiResponse::success([
            'message' => 'Platform settings saved successfully to database.',
            'settings' => $validated,
        ]);

    }
}

