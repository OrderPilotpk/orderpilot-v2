<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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
        $totalRevenue = (float) RestaurantOrder::where('status', 'completed')->sum('total_amount');

        $totalMessages = Message::count();
        $aiMessages = Message::where('sender_type', 'ai')->count();
        $humanMessages = Message::where('sender_type', 'agent')->count();
        $aiAutomationRate = $totalMessages > 0
            ? round(($aiMessages / $totalMessages) * 100, 1)
            : 0;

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
            ],
            'recent_businesses' => Business::latest()
                ->take(5)
                ->get()
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'name' => $b->name,
                    'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                    'is_active' => (bool) $b->is_active,
                    'ai_enabled' => $b->isAiEnabled(),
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
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', 'completed')->sum('total_amount');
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
     * Toggle active/suspended status for a business store
     */
    public function toggleBusinessStatus(Request $request, string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $business->is_active = !$business->is_active;
        $business->save();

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
                'type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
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
        $connections = WhatsAppConnection::with('business')->get();

        $sessions = $connections->map(fn ($conn) => [
            'id' => $conn->id,
            'business_id' => $conn->business_id,
            'business_name' => $conn->business?->name ?? 'Unknown Store',
            'phone' => $conn->phone,
            'status' => $conn->status,
            'last_ping_at' => $conn->updated_at?->toIso8601String(),
        ]);

        return ApiResponse::success([
            'total_connections' => $connections->count(),
            'connected_count' => $connections->where('status', 'connected')->count(),
            'disconnected_count' => $connections->where('status', '!=', 'connected')->count(),
            'sessions' => $sessions,
        ]);
    }

    /**
     * AI Engine Request & Quota Usage statistics
     */
    public function aiUsageStats(): JsonResponse
    {
        $totalAiMessages = Message::where('sender_type', 'ai')->count();
        $todayAiMessages = Message::where('sender_type', 'ai')
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        $activeModel = config('ai.gemini.model', 'gemini-3.6-flash');

        return ApiResponse::success([
            'active_model' => $activeModel,
            'fallback_models' => ['gemini-3.6-flash', 'gemini-2.5-flash'],
            'total_ai_messages' => $totalAiMessages,
            'today_ai_messages' => $todayAiMessages,
            'daily_quota_limit' => '1,500 RPD (Standard Tier)',
            'status' => 'operational',
        ]);
    }
}
