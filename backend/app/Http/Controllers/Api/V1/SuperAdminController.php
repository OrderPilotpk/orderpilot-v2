<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\BusinessServiceAccessPolicy;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\GlobalAiModelService;
use App\Domain\AI\Runtime\ManagedGeminiCredentialService;
use App\Enums\BusinessMemberRole;
use App\Http\Controllers\Controller;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\Plan;
use App\Models\RestaurantOrder;
use App\Models\Subscription;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\AuthService;
use App\Services\PlatformSettingsService;
use App\Services\SensitiveDataRedactor;
use App\Services\WhatsAppService;
use App\Support\ApiResponse;
use Database\Seeders\PlanSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use LogicException;

class SuperAdminController extends Controller
{
    public function __construct(
        private readonly BillingContractService $billingContracts,
        private readonly BusinessSubscriptionService $monthlySubscriptions,
        private readonly BusinessServiceAccessPolicy $serviceAccess,
    ) {}

    /**
     * Platform KPIs & Overview metrics
     */
    public function overview(): JsonResponse
    {
        $totalBusinesses = Business::count();
        $trialActiveBusinesses = Business::trialActive()->count();
        $trialExpiredBusinesses = Business::trialExpired()->count();
        $suspendedBusinesses = Business::where('is_active', false)
            ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'))
            ->count();
        $pendingBusinesses = Business::where('approval_status', 'pending')->count();

        // Active businesses: approved & is_active, excluding trial active and trial expired
        $activeBusinesses = Business::where('is_active', true)
            ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'))
            ->whereNotIn('id', Business::trialActive()->select('id'))
            ->whereNotIn('id', Business::trialExpired()->select('id'))
            ->count();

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

        $trialAlerts = Business::trialExpired()
            ->with(['users'])
            ->latest('trial_ends_at')
            ->take(10)
            ->get()
            ->map(function ($b) {
                $owner = $b->users->first();
                $diffSecs = $b->trial_ends_at ? max(0, (int) (now()->timestamp - $b->trial_ends_at->timestamp)) : 0;
                return [
                    'business_id' => (string) $b->id,
                    'business_name' => $b->name,
                    'owner_name' => $owner?->name ?? 'N/A',
                    'owner_email' => $owner?->email ?? null,
                    'phone' => $b->phone,
                    'trial_ends_at' => $b->trial_ends_at?->toIso8601String(),
                    'expired_for_seconds' => $diffSecs,
                ];
            })
            ->values();

        return ApiResponse::success([
            'kpis' => [
                'total_businesses' => $totalBusinesses,
                'active_businesses' => $activeBusinesses,
                'trial_active_businesses' => $trialActiveBusinesses,
                'trial_expired_businesses' => $trialExpiredBusinesses,
                'suspended_businesses' => $suspendedBusinesses,
                'pending_businesses' => $pendingBusinesses,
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
            'trial_alerts' => $trialAlerts,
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
            'recent_businesses' => Business::with(['users', 'whatsappConnection', 'activeSubscription.plan'])
                ->latest()
                ->take(6)
                ->get()
                ->map(function ($b) {
                    $isTrialExpired = $b->isTrialExpired();
                    $isTrialActive = $b->isTrialActive();

                    $status = match ($b->approval_status) {
                        'pending' => 'pending',
                        'rejected' => 'rejected',
                        default => !$b->is_active
                            ? 'suspended'
                            : ($isTrialExpired
                                ? 'trial_expired'
                                : ($isTrialActive
                                    ? 'trial_active'
                                    : 'active')),
                    };

                    $activeSub = $b->relationLoaded('activeSubscription')
                        ? $b->activeSubscription
                        : $b->activeSubscription()->with('plan')->first();

                    return [
                        'id' => $b->id,
                        'name' => $b->name,
                        'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                        'owner_name' => $b->users->first()?->name ?? 'N/A',
                        'is_active' => (bool) $b->is_active,
                        'is_trial_active' => $isTrialActive,
                        'is_trial_expired' => $isTrialExpired,
                        'status' => $status,
                        'plan' => $activeSub?->plan?->name ?? (ucfirst($b->requested_plan ?? 'Business') . ' Plan'),
                        'ai_enabled' => $b->isAiEnabled(),
                        'whatsapp_status' => $b->whatsappConnection?->status ?? 'disconnected',
                        'created_at' => $b->created_at?->toIso8601String(),
                    ];
                }),
        ]);
    }

    /**
     * List all businesses / tenant stores with search & pagination
     */
    public function businesses(Request $request): JsonResponse
    {
        $query = Business::query()->with(['users', 'whatsappConnection', 'activeSubscription.plan']);

        if ($request->filled('search')) {
            $search = strtolower($request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(phone) LIKE ?', ["%{$search}%"]);
            });
        }

        if ($request->filled('vertical')) {
            $query->where('type', $request->query('vertical'));
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status === 'active') {
                $query->where('is_active', true)
                    ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'))
                    ->whereNotIn('id', Business::trialActive()->select('id'))
                    ->whereNotIn('id', Business::trialExpired()->select('id'));
            } elseif ($status === 'trial' || $status === 'trial_active') {
                $query->trialActive();
            } elseif ($status === 'expired' || $status === 'trial_expired') {
                $query->trialExpired();
            } elseif ($status === 'pending') {
                $query->where('approval_status', 'pending');
            } elseif ($status === 'suspended') {
                $query->where('is_active', false)
                    ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'));
            } elseif ($status === 'rejected') {
                $query->where('approval_status', 'rejected');
            } elseif ($status === 'archived') {
                $query->onlyTrashed();
            }
        }

        $businesses = $query->latest()->paginate(20);

        $businessItems = collect($businesses->items());
        $businessIds = $businessItems->pluck('id');

        $monthlySubs = BusinessSubscription::query()
            ->with(['planVersion.plan', 'plan'])
            ->whereIn('business_id', $businessIds)
            ->whereNotNull('current_guard')
            ->get()
            ->keyBy('business_id');

        $versionIds = $businessItems
            ->map(fn ($b) => $b->metadata['subscription_billing_request']['plan_version_id'] ?? null)
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values();

        $preloadedVersions = $versionIds->isNotEmpty()
            ? SubscriptionPlanVersion::with('plan')->findMany($versionIds)->keyBy('id')
            : collect();

        $items = $businessItems->map(function ($b) use ($monthlySubs, $preloadedVersions) {
            $owner = $b->users->first();
            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');
            $waConn = $b->whatsappConnection;
            $activeSub = $b->relationLoaded('activeSubscription')
                ? $b->activeSubscription
                : $b->activeSubscription()->with('plan')->first();

            $monthlySub = $monthlySubs->get($b->id);
            $versionId = $b->metadata['subscription_billing_request']['plan_version_id'] ?? null;
            $preloadedVersion = $versionId ? $preloadedVersions->get($versionId) : null;
            $billingRequest = $this->resolvePendingBillingRequest($b, $preloadedVersion);

            if ($monthlySub) {
                $planName = $monthlySub->planVersion?->plan?->name ?? $monthlySub->plan?->name ?? 'Monthly Subscription';
                $planDisplay = $monthlySub->planVersion?->version ? "{$planName} (v{$monthlySub->planVersion->version})" : $planName;
                $trialEndsAt = $monthlySub->trial_ends_at?->toIso8601String();
                $isTrialExpired = $monthlySub->status === 'trialing' && $monthlySub->trial_ends_at?->isPast();
                $isTrialActive = $monthlySub->status === 'trialing' && $monthlySub->trial_ends_at?->isFuture();
            } elseif ($b->approval_status === 'pending' && $billingRequest['requested_billing_model'] === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                $planDisplay = $billingRequest['requested_plan_name']
                    ? "{$billingRequest['requested_plan_name']} (v{$billingRequest['requested_plan_version']})"
                    : 'Monthly Subscription';
                $trialEndsAt = null;
                $isTrialExpired = false;
                $isTrialActive = false;
            } else {
                $planDisplay = $activeSub?->plan?->name ?? (ucfirst($b->requested_plan ?: 'Business').' Plan');
                $trialEndsAt = $b->trial_ends_at?->toIso8601String();
                $isTrialExpired = $b->isTrialExpired();
                $isTrialActive = $b->isTrialActive();
            }

            return [
                'id' => $b->id,
                'name' => $b->name,
                'slug' => $b->slug,
                'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                'phone' => $b->phone,
                'is_active' => (bool) $b->is_active,
                'approval_status' => $b->approval_status ?? 'approved',
                'requested_plan' => $b->requested_plan ?? 'trial',
                'trial_ends_at' => $trialEndsAt,
                'is_trial_expired' => $isTrialExpired,
                'is_trial_active' => $isTrialActive,
                'plan' => $planDisplay,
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
                'requested_billing_model' => $billingRequest['requested_billing_model'],
                'requested_plan_version_id' => $billingRequest['requested_plan_version_id'],
                'requested_plan_name' => $billingRequest['requested_plan_name'],
                'requested_plan_price_minor' => $billingRequest['requested_plan_price_minor'],
                'requested_plan_currency' => $billingRequest['requested_plan_currency'],
                'requested_plan_version' => $billingRequest['requested_plan_version'],
                'is_requested_version_eligible' => $billingRequest['is_requested_version_eligible'],
                'requested_plan_details' => $billingRequest['requested_plan_details'],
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
        $isUuid = Str::isUuid($id);
        $business = Business::withTrashed()
            ->with(['users', 'whatsappConnection'])
            ->where(function ($query) use ($id, $isUuid) {
                if ($isUuid) {
                    $query->where('id', $id);
                } else {
                    $query->where('slug', $id);
                }
            })
            ->first();

        if (! $business) {
            return ApiResponse::error('BUSINESS_NOT_FOUND', 'Business not found', 404);
        }

        $orderCount = RestaurantOrder::where('business_id', $business->id)->count();
        $completedOrders = RestaurantOrder::where('business_id', $business->id)->whereIn('status', ['completed', 'delivered'])->count();
        $pendingOrders = RestaurantOrder::where('business_id', $business->id)->whereIn('status', ['pending', 'new', 'confirmed', 'preparing', 'ready'])->count();
        $cancelledOrders = RestaurantOrder::where('business_id', $business->id)->where('status', 'cancelled')->count();
        $totalRevenue = (float) RestaurantOrder::where('business_id', $business->id)->where('status', '!=', 'cancelled')->sum('total');
        $customersCount = DB::table('customers')->where('business_id', $business->id)->count();

        // 1. Users List
        $users = $business->users->map(function ($u) use ($business) {
            $roleValue = $u->pivot?->role instanceof BusinessMemberRole
                ? $u->pivot->role->value
                : (string) ($u->pivot?->role ?? 'operator');

            return [
                'id' => (string) $u->id,
                'businessId' => (string) $business->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'role' => $roleValue,
                'status' => $u->pivot?->is_active ? 'active' : 'disabled',
                'joinedAt' => $u->pivot?->created_at?->diffForHumans() ?? $u->created_at?->diffForHumans() ?? 'Recent',
                'lastLoginAt' => null,
            ];
        });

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
        $businessAiRuns = AiRun::query()->where('business_id', $business->id);
        $businessToolCallsCount = AiToolCall::query()->whereHas('aiRun', fn ($q) => $q->where('business_id', $business->id))->count();
        $businessAiFailures = (clone $businessAiRuns)->where('status', 'failed')->count()
            + AiProviderCall::withoutGlobalScopes()->where('business_id', $business->id)->where('status', AiProviderCall::STATUS_FAILED)->count();
        $toolBreakdown = AiToolCall::query()
            ->whereHas('aiRun', fn ($q) => $q->where('business_id', $business->id))
            ->select('tool_name', DB::raw('COUNT(*) as calls_count'))
            ->groupBy('tool_name')->orderByDesc('calls_count')->get()
            ->map(fn ($call) => ['toolName' => $call->tool_name, 'callsCount' => (int) $call->calls_count])->values();
        $knowledgeSources = KnowledgeSource::query()->where('business_id', $business->id)->get()->map(function (KnowledgeSource $source) {
            $activeChunks = $source->current_generation_id
                ? KnowledgeChunk::query()->where('source_id', $source->id)->where('generation_id', $source->current_generation_id)->count()
                : 0;
            $config = is_array($source->config) ? $source->config : [];
            $status = match (true) {
                $source->status === 'failed' => 'failed',
                in_array($source->status, ['processing', 'indexing'], true) || $source->pending_generation_id !== null => 'processing',
                $source->current_generation_id !== null && $activeChunks > 0 => 'indexed',
                default => 'pending',
            };
            $lastError = ! empty($config['last_error'])
                ? preg_replace('/\b(api[_-]?key|token|secret|password)\s*[:=]\s*[^\s,;]+/i', '$1=[REDACTED]', SensitiveDataRedactor::redact((string) $config['last_error']))
                : null;

            return ['id' => (string) $source->id, 'name' => $source->name, 'type' => $source->type, 'itemCount' => $activeChunks, 'status' => $status, 'generationId' => $source->current_generation_id, 'lastIndexedAt' => $config['last_indexed_at'] ?? null, 'lastError' => $lastError];
        })->values();

        // 4. Activity Logs for this business (Recent Business Activity)
        $activityLogs = collect();
        $recentMsgs = Message::where('business_id', $business->id)->latest('created_at')->take(15)->get();
        foreach ($recentMsgs as $m) {
            $action = match ($m->sender_type) {
                'ai' => 'AI Reply Sent',
                'agent' => 'Human Reply Sent',
                default => 'Customer Message Received',
            };
            $activityLogs->push([
                'id' => 'act-msg-'.$m->id,
                'actorName' => $m->sender_type === 'ai' ? 'Gemini AI Bot' : ($m->sender_type === 'agent' ? 'Human Agent' : 'WhatsApp Customer'),
                'actorRole' => $m->sender_type === 'ai' ? 'AI Engine' : ($m->sender_type === 'agent' ? 'Operator' : 'Customer'),
                'action' => $action,
                'details' => $action,
                'timestamp' => $m->created_at?->diffForHumans() ?? 'Just now',
                'created_at' => $m->created_at?->toIso8601String(),
            ]);
        }
        $recentOrds = RestaurantOrder::where('business_id', $business->id)->latest('created_at')->take(15)->get();
        foreach ($recentOrds as $o) {
            $statusUpper = strtoupper($o->status);
            $activityLogs->push([
                'id' => 'act-ord-'.$o->id,
                'actorName' => $o->customer_name ?? 'Customer',
                'actorRole' => 'Customer',
                'action' => 'Order '.$statusUpper,
                'details' => 'Order #ORD-'.substr($o->id, 0, 6).' ('.$statusUpper.') - PKR '.number_format((float) ($o->total ?? 0)),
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
                'code' => 'ORD-'.substr($o->id, 0, 6),
                'title' => 'Order ('.strtoupper($o->status).')',
                'customerName' => $o->customer_name ?? 'Customer',
                'amount' => (float) ($o->total ?? 0),
                'status' => $o->status,
                'type' => $o->type ?? 'delivery',
                'timestamp' => $o->created_at?->diffForHumans() ?? 'Just now',
                'details' => $o->delivery_address ?? $o->customer_phone ?? '',
            ]);

        $avgLatency = (int) (clone $businessAiRuns)->whereNotNull('latency_ms')->avg('latency_ms');
        $tokensUsed = (int) (clone $businessAiRuns)->selectRaw('COALESCE(SUM(prompt_tokens), 0) + COALESCE(SUM(completion_tokens), 0) as total_tokens')->value('total_tokens');

        $activeSub = $business->activeSubscription()->with('plan')->first();
        $monthlySub = BusinessSubscription::query()
            ->with(['planVersion.plan', 'plan'])
            ->where('business_id', $business->id)
            ->whereNotNull('current_guard')
            ->first();

        $billingRequest = $this->resolvePendingBillingRequest($business);

        $planAccess = [
            'active_subscription' => $monthlySub ? [
                'id' => (string) $monthlySub->id,
                'plan_id' => (string) $monthlySub->plan_id,
                'plan_name' => $monthlySub->planVersion?->plan?->name ?? $monthlySub->plan?->name ?? 'Monthly Subscription',
                'plan_version' => $monthlySub->planVersion?->version,
                'plan_version_id' => $monthlySub->plan_version_id,
                'status' => $monthlySub->status,
                'billing_cycle' => 'monthly',
                'amount' => $monthlySub->planVersion?->price_minor !== null ? round($monthlySub->planVersion->price_minor / 100, 2) : 0,
                'currency' => $monthlySub->currency ?? 'PKR',
                'starts_at' => $monthlySub->trial_started_at?->toIso8601String(),
                'trial_ends_at' => $monthlySub->trial_ends_at?->toIso8601String(),
                'current_period_ends_at' => $monthlySub->current_period_end?->toIso8601String() ?? $monthlySub->trial_ends_at?->toIso8601String(),
            ] : ($activeSub ? [
                'id' => (string) $activeSub->id,
                'plan_id' => (string) $activeSub->plan_id,
                'plan_name' => $activeSub->plan?->name ?? 'Custom Plan',
                'status' => $activeSub->status,
                'billing_cycle' => $activeSub->billing_cycle,
                'amount' => (float) $activeSub->amount,
                'currency' => $activeSub->currency ?? 'PKR',
                'starts_at' => $activeSub->starts_at?->toIso8601String(),
                'trial_ends_at' => $activeSub->trial_ends_at?->toIso8601String(),
                'current_period_ends_at' => $activeSub->current_period_ends_at?->toIso8601String(),
            ] : null),
            'requested_plan' => ($business->approval_status === 'pending' || ! ($monthlySub || $activeSub))
                ? ($billingRequest['requested_billing_model'] === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
                    ? ($billingRequest['requested_plan_name'] ? "{$billingRequest['requested_plan_name']} (v{$billingRequest['requested_plan_version']})" : 'Monthly Subscription')
                    : $business->requested_plan)
                : null,
            'business_trial_ends_at' => $monthlySub?->trial_ends_at?->toIso8601String() ?? $business->trial_ends_at?->toIso8601String(),
            'trial_expired' => $monthlySub ? ($monthlySub->status === 'trialing' && $monthlySub->trial_ends_at?->isPast()) : $business->isTrialExpired(),
            'requested_billing_model' => $billingRequest['requested_billing_model'],
            'requested_plan_version_id' => $billingRequest['requested_plan_version_id'],
            'requested_plan_name' => $billingRequest['requested_plan_name'],
            'requested_plan_price_minor' => $billingRequest['requested_plan_price_minor'],
            'requested_plan_currency' => $billingRequest['requested_plan_currency'],
            'requested_plan_version' => $billingRequest['requested_plan_version'],
            'is_requested_version_eligible' => $billingRequest['is_requested_version_eligible'],
            'requested_plan_details' => $billingRequest['requested_plan_details'],
        ];

        $computedStatus = match ($business->approval_status) {
            'pending' => 'pending',
            'rejected' => 'rejected',
            default => !$business->is_active
                ? 'suspended'
                : ($business->isTrialExpired()
                    ? 'trial_expired'
                    : ($business->isTrialActive()
                        ? 'trial_active'
                        : 'active')),
        };

        if ($business->approval_status === 'pending') {
            if ($billingRequest['requested_billing_model'] === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                $vName = $billingRequest['requested_plan_name'] ?: 'Monthly Subscription';
                $vNum = $billingRequest['requested_plan_version'] ? " (v{$billingRequest['requested_plan_version']})" : '';
                $computedPlan = "{$vName}{$vNum}";
                $subPlanName = "{$vName}{$vNum} — 14-Day Free Trial (Pending Review)";
                $subAmount = $billingRequest['requested_plan_price_minor'] !== null ? round($billingRequest['requested_plan_price_minor'] / 100, 2) : 0;
                $subStatus = 'pending';
                $subRenewsAt = '14-Day Free Trial upon Approval';
            } else {
                $computedPlan = '3-Day Free Trial';
                $subPlanName = '3-Day Free Trial (Pending Review)';
                $subAmount = 0;
                $subStatus = 'pending';
                $subRenewsAt = 'Pending Approval';
            }
        } elseif ($monthlySub) {
            $planName = $monthlySub->planVersion?->plan?->name ?? $monthlySub->plan?->name ?? 'Monthly Subscription';
            $computedPlan = $monthlySub->planVersion?->version ? "{$planName} (v{$monthlySub->planVersion->version})" : $planName;
            $subPlanName = $computedPlan;
            $subAmount = $monthlySub->planVersion?->price_minor !== null ? round($monthlySub->planVersion->price_minor / 100, 2) : 0;
            $subStatus = $monthlySub->status;
            $subRenewsAt = $monthlySub->status === 'trialing'
                ? ($monthlySub->trial_ends_at ? $monthlySub->trial_ends_at->toFormattedDateString() : 'N/A')
                : ($monthlySub->current_period_end ? $monthlySub->current_period_end->toFormattedDateString() : 'N/A');
        } elseif ($business->trial_ends_at && $business->trial_ends_at->isFuture() && ! $activeSub) {
            $computedPlan = '3-Day Free Trial';
            $subPlanName = '3-Day Free Trial (Business Plan)';
            $subAmount = 0;
            $subStatus = 'trial';
            $subRenewsAt = $business->trial_ends_at->toFormattedDateString();
        } elseif ($activeSub?->plan) {
            $computedPlan = $activeSub->plan->name;
            $subPlanName = $activeSub->plan->name;
            $subAmount = (float) $activeSub->plan->price_monthly ?? (float) $activeSub->amount;
            $subStatus = $activeSub->status;
            $subRenewsAt = $activeSub->current_period_ends_at ? $activeSub->current_period_ends_at->toFormattedDateString() : 'N/A';
        } else {
            $computedPlan = null;
            $subPlanName = null;
            $subAmount = null;
            $subStatus = null;
            $subRenewsAt = null;
        }

        $featuresCatalog = [
            [
                'featureKey' => 'baileys_gateway',
                'featureName' => 'Direct WhatsApp QR Connection',
                'description' => 'Direct QR scan connection for personal or business numbers without developer setup.',
            ],
            [
                'featureKey' => 'meta_cloud_api',
                'featureName' => 'WhatsApp Cloud API Integration',
                'description' => 'Official Cloud API integration with phone WhatsApp coexistence, permanent tokens, and WABA templates.',
            ],
            [
                'featureKey' => 'ai_bot',
                'featureName' => 'Smart AI Customer Assistant',
                'description' => 'Autonomous AI assistant handling customer conversations, inquiries, and FAQs on WhatsApp.',
            ],
            [
                'featureKey' => 'catalog_sync',
                'featureName' => 'Product & Catalog Sync',
                'description' => 'Exposes live menu items, categories, variants, and pricing to AI search and customer browsing in chat.',
            ],
            [
                'featureKey' => 'order_placement',
                'featureName' => 'Automated Order Placement',
                'description' => 'Allows AI and table-ordering to create, calculate totals, and record live orders into the kitchen dashboard.',
            ],
            [
                'featureKey' => 'voice_ordering',
                'featureName' => 'Voice Order Processing',
                'description' => 'Speech-to-text multimodal AI transcription for Urdu/English customer voice notes sent in WhatsApp.',
            ],
            [
                'featureKey' => 'analytics',
                'featureName' => 'Advanced Business Analytics',
                'description' => 'In-depth reporting on revenue, order conversion rates, peak rush hours, and customer trends.',
            ],
            [
                'featureKey' => 'broadcast',
                'featureName' => 'WhatsApp Broadcast Campaigns',
                'description' => 'Bulk promotional messaging and deals distribution to opted-in customer contact lists.',
            ],
        ];

        $hasAuthoritativePlan = (bool) ($monthlySub?->planVersion || ($activeSub && $activeSub->plan));
        $isMonthlyBusiness = (bool) ($monthlySub !== null);
        $featureAccess = array_map(function ($feat) use ($business, $monthlySub, $activeSub, $hasAuthoritativePlan, $isMonthlyBusiness) {
            $key = $feat['featureKey'];
            $planAccess = $monthlySub?->planVersion
                ? (bool) $monthlySub->planVersion->hasFeature($key)
                : ($hasAuthoritativePlan ? (bool) $activeSub?->plan?->hasFeature($key) : null);

            $adminOverride = $isMonthlyBusiness
                ? $business->getExplicitAdminFeatureOverride($key)
                : $business->getFeatureOverride($key);
            $legacyPlan = $business->plan ?: data_get($business->metadata ?? [], 'plan');
            $configuredEntitlement = $adminOverride !== null
                ? $adminOverride
                : ($planAccess !== null ? (bool) $planAccess : (! $isMonthlyBusiness && $legacyPlan ? (bool) $business->hasFeature($key) : null));

            return [
                'featureKey' => $key,
                'featureName' => $feat['featureName'],
                'description' => $feat['description'],
                'planAccess' => $planAccess,
                'adminOverride' => $adminOverride,
                'configuredEntitlement' => $configuredEntitlement,
                'finalAccess' => (bool) $business->hasFeature($key),
                'overrideReason' => $business->getFeatureOverrideReason($key),
                'runtimeAccess' => ['state' => $configuredEntitlement === null ? 'not_available' : 'configuration_only', 'allowed' => null, 'reason_code' => null,
                    'gate' => 'Feature entitlement is checked in selected request paths; full operational and billing eligibility is not centrally evaluated for this feature.'],
            ];
        }, $featuresCatalog);

        foreach ($featureAccess as &$feature) {
            $key = $feature['featureKey'];
            if (! in_array($key, ['ai_bot', 'order_placement'], true)) {
                continue;
            }
            if ($feature['configuredEntitlement'] === null) {
                $feature['runtimeAccess'] = ['state' => 'not_available', 'allowed' => null, 'reason_code' => 'CONFIGURATION_UNKNOWN',
                    'gate' => 'No authoritative plan entitlement is available, so effective feature access cannot be determined.'];
                continue;
            }
            $capability = $key === 'ai_bot'
                ? BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION
                : BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER;
            $billingDecision = $this->serviceAccess->decide($business, $capability);
            $configured = (bool) $feature['configuredEntitlement'];
            $aiEnabled = $key !== 'ai_bot' || $business->isAiEnabled();
            $metadata = is_array($business->metadata) ? $business->metadata : (json_decode((string) $business->metadata, true) ?: []);
            $reasonCodes = [];
            if (! $business->is_active) $reasonCodes[] = 'SECURITY_SUSPENSION';
            if (($metadata['operational_hold'] ?? null) === 'financial') $reasonCodes[] = 'OPERATIONAL_HOLD';
            if (! $configured) $reasonCodes[] = 'FEATURE_NOT_ENTITLED';
            foreach ($billingDecision['restriction_codes'] as $code) $reasonCodes[] = $code;
            if ($key === 'ai_bot' && $configured && $billingDecision['allowed'] && ! $aiEnabled) $reasonCodes[] = 'AI_DISABLED';
            $reasonCodes = array_values(array_unique($reasonCodes));
            $allowed = $reasonCodes === [];
            $feature['runtimeAccess'] = [
                'state' => $allowed ? 'allowed' : 'blocked',
                'allowed' => $allowed,
                'reason_code' => $allowed ? null : $reasonCodes[0],
                'reason_codes' => $reasonCodes,
                'gate' => $key === 'ai_bot' ? 'Authoritative AI capability, business AI setting, security status and Monthly paid/trial access checks.' : 'Authoritative new managed-order, security and Monthly paid/trial access checks; individual order tools also check configured entitlement.',
            ];
        }
        unset($feature);

        return ApiResponse::success([
            'id' => (string) $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
            'ownerName' => $business->users->first()?->name ?? 'N/A',
            'email' => $business->users->first()?->email ?? 'N/A',
            'phone' => $business->phone ?? 'N/A',
            'is_active' => (bool) $business->is_active,
            'status' => $computedStatus,
            'approval_status' => $business->approval_status ?? 'approved',
            'requested_plan' => $business->requested_plan ?? 'trial',
            'trial_ends_at' => $monthlySub?->trial_ends_at?->toIso8601String() ?? $business->trial_ends_at?->toIso8601String(),
            'is_trial_expired' => $monthlySub ? ($monthlySub->status === 'trialing' && $monthlySub->trial_ends_at?->isPast()) : $business->isTrialExpired(),
            'is_trial_active' => $monthlySub ? ($monthlySub->status === 'trialing' && $monthlySub->trial_ends_at?->isFuture()) : $business->isTrialActive(),
            'plan' => $computedPlan,
            'requested_billing_model' => $billingRequest['requested_billing_model'],
            'requested_plan_version_id' => $billingRequest['requested_plan_version_id'],
            'requested_plan_name' => $billingRequest['requested_plan_name'],
            'requested_plan_price_minor' => $billingRequest['requested_plan_price_minor'],
            'requested_plan_currency' => $billingRequest['requested_plan_currency'],
            'requested_plan_version' => $billingRequest['requested_plan_version'],
            'is_requested_version_eligible' => $billingRequest['is_requested_version_eligible'],
            'requested_plan_details' => $billingRequest['requested_plan_details'],
            'whatsappStatus' => $waConn?->status ?? 'disconnected',
            'whatsappNumber' => $waConn?->status === 'connected' ? ($waConn->display_phone_number ?? null) : null,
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
                'number' => $waConn?->status === 'connected' ? ($waConn->display_phone_number ?? null) : null,
                'connectionMethod' => $waConn ? ($waConn->isMetaCloud() ? 'Meta WhatsApp Cloud API' : 'Baileys Multi-Device') : null,
                'connectedSince' => $waConn?->status === 'connected' && $waConn->connected_at ? $waConn->connected_at->diffForHumans() : null,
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
                        'timestamp' => $waConn->updated_at?->diffForHumans(),
                        'details' => 'Socket disconnect or API authentication error',
                    ],
                ] : [],
            ],
            'ai' => [
                'enabled' => $business->isAiEnabled(),
                'model' => rescue(fn () => app(BusinessAiRuntimePolicyResolver::class)->resolve($business)->requestedModel, app(GlobalAiModelService::class)->current()?->provider_model_id),
                'conversationsCount' => $businessConversationsCount,
                'messagesCount' => $businessAiMessages,
                'toolCallsCount' => $businessToolCallsCount,
                'failedCount' => $businessAiFailures,
                'humanTakeoversCount' => Conversation::where('business_id', $business->id)->where('handling_mode', 'human')->count(),
                'avgResponseTimeMs' => $avgLatency > 0 ? $avgLatency : null,
                'tokensUsed' => $tokensUsed,
                'lastUsedAt' => $recentMsgs->firstWhere('sender_type', 'ai')?->created_at?->toIso8601String(),
                'toolBreakdown' => $toolBreakdown,
                'knowledgeSources' => $knowledgeSources,
            ],
            'subscription' => [
                'plan' => $subPlanName,
                'amount' => $subAmount,
                'currency' => 'PKR',
                'billing_cycle' => $activeSub?->billing_cycle,
                'status' => $subStatus,
                'renews_at' => $subRenewsAt,
            ],
            'plan_access' => $planAccess,
            'feature_access' => $featureAccess,
            'metrics' => [
                'customersCount' => $customersCount,
                'newCustomersCount' => null,
                'returningCustomersCount' => null,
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
        $business->is_active = ! $business->is_active;

        // Persist or clean up suspension details in business metadata
        $metadata = $business->metadata ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true) ?? [];
        }

        if (! $business->is_active) {
            $reason = $request->input('reason');
            $notes = $request->input('notes');

            if ($reason !== null && $reason !== '') {
                $metadata['suspension_reason'] = $reason;
            } else {
                unset($metadata['suspension_reason']);
            }

            if ($notes !== null && $notes !== '') {
                $metadata['suspension_notes'] = $notes;
            } else {
                unset($metadata['suspension_notes']);
            }
            $metadata['suspended_at'] = now()->toIso8601String();
        } else {
            // Remove suspension metadata when business is reactivated
            unset($metadata['suspension_reason'], $metadata['suspension_notes'], $metadata['suspended_at']);
        }
        $business->metadata = $metadata;
        $business->save();

        // If the business was just suspended, revoke active user sessions
        if (! $business->is_active) {
            foreach ($business->users as $user) {
                if (! $user->isSuperAdmin()) {
                    $hasOtherActive = $user->businesses()
                        ->where('businesses.id', '!=', $business->id)
                        ->where('businesses.is_active', true)
                        ->wherePivot('is_active', true)
                        ->exists();

                    if (! $hasOtherActive) {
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
     * Approve a business registration request and initiate its canonical billing-model trial or chosen plan.
     */
    public function approveBusiness(Request $request, string $id): JsonResponse
    {
        $business = Business::query()->whereKey($id)->firstOrFail();
        $requestMetadata = $business->metadata['subscription_billing_request'] ?? null;
        $hasMonthlyRequest = is_array($requestMetadata) && (($requestMetadata['billing_model'] ?? null) === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION);

        $data = $request->validate([
            'billing_model' => [$hasMonthlyRequest ? 'required' : 'required_without:plan_id', 'nullable', 'string', Rule::in(BusinessBillingContract::BILLING_MODELS)],
            'plan_id' => ['nullable', 'string'],
            'plan_version_id' => ['nullable', 'uuid'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $billingModel = $data['billing_model'] ?? BusinessBillingContract::MODEL_PAY_PER_ORDER;

        if ($billingModel === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            return $this->approveMonthlyBusiness($id, $data, (string) $request->user()->id);
        }

        try {
            $result = DB::transaction(function () use ($id, $data, $billingModel, $request): array {
                $business = Business::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $approvalAt = now();

                $requestMetadata = $business->metadata['subscription_billing_request'] ?? null;
                if (is_array($requestMetadata) && ($requestMetadata['billing_model'] ?? null) === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
                    throw new LogicException('BILLING_MODEL_MISMATCH');
                }

                if ($business->approval_status === 'approved' && (bool) $business->is_active) {
                    $contract = $this->provisionInitialBillingContract(
                        $business,
                        $billingModel,
                        $approvalAt,
                        (string) $request->user()->id,
                        'Initial billing model provisioned during SuperAdmin approval',
                        false,
                    );

                    $pricingResult = app(\App\Domain\CommercialBilling\CommercialPricingProvisioner::class)
                        ->applyPlatformTemplate($business, $approvalAt, $business->trial_ends_at ?? $approvalAt, (string) $request->user()?->id);

                    return [
                        'business' => $business,
                        'contract' => $contract,
                        'already_approved' => true,
                        'pricing_result' => $pricingResult,
                        'trial_days' => 0,
                    ];
                }

                if ($business->approval_status !== 'pending' || (bool) $business->is_active) {
                    throw new LogicException('BUSINESS_APPROVAL_STATE_CONFLICT');
                }

                $contract = $this->provisionInitialBillingContract(
                    $business,
                    $billingModel,
                    $approvalAt,
                    (string) $request->user()->id,
                    'Initial billing model provisioned during SuperAdmin approval',
                );

                $planSlug = strtolower((string) ($data['plan_id'] ?? ($business->requested_plan ?: 'business')));
                if ($planSlug === 'trial') {
                    $planSlug = 'business';
                }

                $plan = Plan::where('id', $planSlug)
                    ->orWhere('slug', $planSlug)
                    ->orWhere('id', 'plan-'.$planSlug)
                    ->first() ?: Plan::where('slug', 'business')->first();
                $trialDays = (int) ($data['trial_days'] ?? app(PlatformSettingsService::class)->getTrialDays());
                $trialEndsAt = $approvalAt->copy()->addDays($trialDays);

                Subscription::updateOrCreate(
                    ['business_id' => $business->id],
                    [
                        'plan_id' => $plan ? $plan->id : 'plan-business',
                        'status' => $trialDays > 0 ? 'trialing' : 'active',
                        'billing_cycle' => 'monthly',
                        'amount' => $trialDays > 0 ? 0.00 : ($plan ? $plan->price_monthly : 0.00),
                        'currency' => $business->currency ?? 'PKR',
                        'starts_at' => $approvalAt,
                        'trial_ends_at' => $trialEndsAt,
                        'current_period_ends_at' => $trialEndsAt,
                    ]
                );

                $business->forceFill([
                    'approval_status' => 'approved',
                    'is_active' => true,
                    'trial_ends_at' => $trialEndsAt,
                ])->save();

                // The restaurant gets its commercial pricing now (free during the trial, the platform rate after it).
                $pricingResult = app(\App\Domain\CommercialBilling\CommercialPricingProvisioner::class)
                    ->applyPlatformTemplate($business, $approvalAt, $trialEndsAt, (string) $request->user()?->id);

                return [
                    'business' => $business,
                    'contract' => $contract,
                    'already_approved' => false,
                    'pricing_result' => $pricingResult,
                    'trial_days' => $trialDays,
                ];
            });
        } catch (LogicException $exception) {
            if ($exception->getMessage() === 'BILLING_MODEL_MISMATCH') {
                return ApiResponse::error(
                    'BILLING_MODEL_MISMATCH',
                    'Cannot approve a Monthly subscription applicant as Pay Per Order.',
                    422,
                );
            }

            if (in_array($exception->getMessage(), ['BILLING_CONTRACT_CONFLICT', 'BUSINESS_APPROVAL_STATE_CONFLICT'], true)) {
                return ApiResponse::error(
                    $exception->getMessage(),
                    'Business approval conflicts with its current lifecycle or billing-contract state.',
                    409,
                );
            }

            throw $exception;
        }

        /** @var Business $business */
        $business = $result['business'];
        $pricingResult = $result['pricing_result'] ?? null;
        $pricingNote = match ($pricingResult) {
            \App\Domain\CommercialBilling\CommercialPricingProvisioner::APPLIED => ' Commercial pricing was applied from the platform template.',
            \App\Domain\CommercialBilling\CommercialPricingProvisioner::TEMPLATE_NOT_CONFIGURED => ' WARNING: the platform pricing template is not configured, so this restaurant has no commercial pricing yet. Set the template or add its pricing by hand.',
            \App\Domain\CommercialBilling\CommercialPricingProvisioner::FAILED => ' WARNING: commercial pricing could not be applied. Add the pricing of this restaurant by hand.',
            default => '',
        };

        $trialDays = $result['trial_days'] ?? 0;
        $baseMessage = $result['already_approved']
            ? "Business {$business->name} was already approved with the requested billing model."
            : "Registration approved! {$trialDays}-day free trial on Business Plan activated for {$business->name}.";

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'approval_status' => $business->approval_status,
            'is_active' => (bool) $business->is_active,
            'trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
            'billing_model' => $result['contract']->billing_model,
            'commercial_pricing' => $pricingResult,
            'message' => "{$baseMessage}{$pricingNote}",
        ]);
    }

    /** @param array<string, mixed> $data */
    private function approveMonthlyBusiness(string $id, array $data, string $actorId): JsonResponse
    {
        try {
            $result = DB::transaction(function () use ($id, $data, $actorId): array {
                $business = Business::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $approvalAt = now();
                $requestMetadata = $business->metadata['subscription_billing_request'] ?? null;
                $storedVersionId = is_array($requestMetadata) ? ($requestMetadata['plan_version_id'] ?? null) : null;
                if (! is_array($requestMetadata)
                    || ($requestMetadata['billing_model'] ?? null) !== BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
                    || ! is_string($storedVersionId)
                    || $storedVersionId === '') {
                    throw new LogicException('MONTHLY_PLAN_SELECTION_REQUIRED');
                }
                if (! empty($data['plan_version_id']) && $data['plan_version_id'] !== $storedVersionId) {
                    throw new LogicException('MONTHLY_PLAN_SELECTION_MISMATCH');
                }

                $version = SubscriptionPlanVersion::query()->with('plan')->lockForUpdate()->find($storedVersionId);
                if ($version === null
                    || ! $version->plan?->is_active
                    || ! $version->plan?->is_public
                    || $version->effective_from->greaterThan($approvalAt)
                    || ($version->effective_until !== null && $version->effective_until->lessThanOrEqualTo($approvalAt))) {
                    throw new LogicException('MONTHLY_PLAN_SELECTION_STALE');
                }
                if (strtoupper($version->currency) !== strtoupper((string) $business->currency)) {
                    throw new LogicException('MONTHLY_PLAN_SELECTION_CURRENCY_MISMATCH');
                }

                $contract = $this->provisionInitialBillingContract(
                    $business,
                    BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
                    $approvalAt,
                    $actorId,
                    'Initial Monthly billing model provisioned during SuperAdmin approval',
                    $business->approval_status !== 'pending' || (bool) $business->is_active ? false : true,
                );

                if ($business->approval_status === 'approved' && (bool) $business->is_active) {
                    $subscription = BusinessSubscription::query()
                        ->where('business_id', $business->id)
                        ->whereNotNull('current_guard')
                        ->lockForUpdate()
                        ->first();
                    if ($subscription === null || $subscription->plan_version_id !== $version->id
                        || ! SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->exists()) {
                        throw new LogicException('MONTHLY_APPROVAL_STATE_CONFLICT');
                    }

                    return ['business' => $business, 'contract' => $contract, 'subscription' => $subscription, 'already_approved' => true];
                }

                if ($business->approval_status !== 'pending' || (bool) $business->is_active) {
                    throw new LogicException('BUSINESS_APPROVAL_STATE_CONFLICT');
                }

                $subscription = $this->monthlySubscriptions->startTrial($business->id, $version->id, $approvalAt, $actorId);
                $business->forceFill([
                    'approval_status' => 'approved',
                    'is_active' => true,
                    'trial_ends_at' => $subscription->trial_ends_at,
                ])->save();

                event(new \App\Domain\Billing\Events\MonthlyTrialStartedEvent($subscription, $approvalAt, $actorId));

                return ['business' => $business->fresh(), 'contract' => $contract, 'subscription' => $subscription->fresh(), 'already_approved' => false];
            });
        } catch (LogicException $exception) {
            $code = $exception->getMessage();
            $status = in_array($code, ['BILLING_CONTRACT_CONFLICT', 'BUSINESS_APPROVAL_STATE_CONFLICT', 'MONTHLY_APPROVAL_STATE_CONFLICT'], true) ? 409 : 422;

            return ApiResponse::error($code, 'Monthly subscription approval could not be completed with the selected plan.', $status);
        }

        /** @var Business $business */
        $business = $result['business'];
        /** @var BusinessSubscription $subscription */
        $subscription = $result['subscription'];

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'approval_status' => $business->approval_status,
            'is_active' => (bool) $business->is_active,
            'billing_model' => $result['contract']->billing_model,
            'subscription_id' => $subscription->id,
            'trial_started_at' => $subscription->trial_started_at?->toIso8601String(),
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'message' => $result['already_approved']
                ? "Business {$business->name} was already approved with its selected Monthly plan."
                : "Registration approved and Monthly subscription trial provisioned for {$business->name}.",
        ]);
    }

    /**
     * Resolve structured pending billing request attributes for a business.
     *
     * @param Business $business
     * @param SubscriptionPlanVersion|null $preloadedVersion
     * @return array<string, mixed>
     */
    private function resolvePendingBillingRequest(Business $business, ?SubscriptionPlanVersion $preloadedVersion = null): array
    {
        $metadata = $business->metadata['subscription_billing_request'] ?? null;
        $isMonthly = is_array($metadata) && ($metadata['billing_model'] ?? null) === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION;

        $requestedBillingModel = $isMonthly
            ? BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION
            : BusinessBillingContract::MODEL_PAY_PER_ORDER;

        $requestedPlanVersionId = $isMonthly ? ($metadata['plan_version_id'] ?? null) : null;

        $version = null;
        if ($isMonthly && is_string($requestedPlanVersionId) && $requestedPlanVersionId !== '') {
            $version = $preloadedVersion ?? SubscriptionPlanVersion::with('plan')->find($requestedPlanVersionId);
        }

        $isEligible = null;
        if ($isMonthly) {
            $now = now();
            $isEligible = $version !== null
                && (bool) $version->plan?->is_active
                && (bool) $version->plan?->is_public
                && $version->effective_from->lessThanOrEqualTo($now)
                && ($version->effective_until === null || $version->effective_until->greaterThan($now))
                && strtoupper((string) $version->currency) === strtoupper((string) ($business->currency ?? 'PKR'));
        }

        return [
            'requested_billing_model' => $requestedBillingModel,
            'requested_plan_version_id' => $requestedPlanVersionId,
            'requested_plan_name' => $version?->plan?->name,
            'requested_plan_price_minor' => $version?->price_minor,
            'requested_plan_currency' => $version?->currency,
            'requested_plan_version' => $version?->version,
            'is_requested_version_eligible' => $isEligible,
            'requested_plan_details' => $version ? [
                'id' => $version->id,
                'plan_id' => $version->plan_id,
                'name' => $version->plan?->name,
                'price_minor' => $version->price_minor,
                'currency' => $version->currency,
                'version' => $version->version,
                'is_eligible' => $isEligible,
            ] : null,
        ];
    }

    /**
     * Reject business registration request
     */
    public function rejectBusiness(Request $request, string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $business->approval_status = 'rejected';
        $business->is_active = false;
        $business->save();

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'approval_status' => 'rejected',
            'is_active' => false,
            'message' => "Registration request for {$business->name} has been rejected.",
        ]);
    }

    /**
     * Soft delete / Archive a business
     */
    public function destroyBusiness(string $id): JsonResponse
    {
        $business = Business::withTrashed()->findOrFail($id);
        $name = $business->name;

        $business->update([
            'is_active' => false,
            'approval_status' => 'archived',
        ]);
        $business->delete(); // soft delete

        // Revoke tokens for member users
        foreach ($business->users as $u) {
            $u->tokens()->delete();
        }

        return ApiResponse::success([
            'id' => $business->id,
            'approval_status' => 'archived',
            'message' => "Business '{$name}' has been safely archived. You can restore it anytime.",
        ]);
    }

    /**
     * Restore an archived soft-deleted business
     */
    public function restoreBusiness(string $id): JsonResponse
    {
        $business = Business::onlyTrashed()->findOrFail($id);
        $name = $business->name;

        $business->restore();
        $business->update([
            'approval_status' => 'pending',
            'is_active' => false,
        ]);

        return ApiResponse::success([
            'id' => $business->id,
            'approval_status' => 'pending',
            'message' => "Business '{$name}' has been restored to Pending status successfully.",
        ]);
    }

    /**
     * Permanently delete / Purge business from database
     */
    public function purgeBusiness(string $id): JsonResponse
    {
        $business = Business::withTrashed()->findOrFail($id);
        $name = $business->name;

        try {
            DB::transaction(function () use ($business) {
                // 1. Revoke tokens and delete user accounts associated exclusively with this business
                $usersToEvaluate = $business->users;
                foreach ($usersToEvaluate as $u) {
                    $u->tokens()->delete();

                    if (! $u->isSuperAdmin()) {
                        $otherBusinessesCount = $u->businesses()
                            ->where('businesses.id', '!=', $business->id)
                            ->count();

                        if ($otherBusinessesCount === 0) {
                            DB::table('password_reset_tokens')
                                ->where('email', $u->email)
                                ->delete();

                            $u->businesses()->detach();
                            $u->delete();
                        }
                    }
                }

                // 2. Delete physical voice note audio files from disk
                $messages = Message::where('business_id', $business->id)->get();
                foreach ($messages as $msg) {
                    $voicePath = $msg->metadata['voice_file_path'] ?? null;
                    if (! empty($voicePath) && file_exists($voicePath)) {
                        @unlink($voicePath);
                    }
                }

                // 3. Delete physical uploaded menu flyer documents from disk
                $flyers = MenuFlyer::where('business_id', $business->id)->get();
                foreach ($flyers as $flyer) {
                    if ($flyer->file_path && Storage::disk('public')->exists($flyer->file_path)) {
                        Storage::disk('public')->delete($flyer->file_path);
                    }
                }

                // 4. Delete physical business logo file if custom uploaded
                if ($business->logo_url && str_contains($business->logo_url, 'business-logos/')) {
                    $logoPath = 'business-logos/'.basename($business->logo_url);
                    if (Storage::disk('public')->exists($logoPath)) {
                        Storage::disk('public')->delete($logoPath);
                    }
                }

                // 5. Delete menu item images if uploaded to storage
                $menuItems = MenuItem::where('business_id', $business->id)->get();
                foreach ($menuItems as $item) {
                    if ($item->image_url && str_contains($item->image_url, 'storage/')) {
                        $relativePath = Str::after($item->image_url, 'storage/');
                        if (Storage::disk('public')->exists($relativePath)) {
                            Storage::disk('public')->delete($relativePath);
                        }
                    }
                }

                // 6. Delete knowledge source files from disk if present
                if (Schema::hasTable('knowledge_sources')) {
                    $ksList = DB::table('knowledge_sources')
                        ->where('business_id', $business->id)
                        ->get();
                    foreach ($ksList as $ks) {
                        if (! empty($ks->file_path) && Storage::disk('public')->exists($ks->file_path)) {
                            Storage::disk('public')->delete($ks->file_path);
                        }
                    }
                }

                // 7. Delete Baileys / WhatsApp session directory on disk if present
                $baileysSessionDir = storage_path("app/baileys_sessions/{$business->id}");
                if (is_dir($baileysSessionDir)) {
                    File::deleteDirectory($baileysSessionDir);
                }

                // 8. Delete child table records that do not have business_id column directly (via subqueries)
                if (Schema::hasTable('restaurant_order_items') && Schema::hasTable('restaurant_orders')) {
                    DB::table('restaurant_order_items')
                        ->whereIn('restaurant_order_id', function ($query) use ($business) {
                            $query->select('id')->from('restaurant_orders')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('cart_items') && Schema::hasTable('carts')) {
                    DB::table('cart_items')
                        ->whereIn('cart_id', function ($query) use ($business) {
                            $query->select('id')->from('carts')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('menu_deal_items') && Schema::hasTable('menu_deals')) {
                    DB::table('menu_deal_items')
                        ->whereIn('menu_deal_id', function ($query) use ($business) {
                            $query->select('id')->from('menu_deals')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('menu_item_variants') && Schema::hasTable('menu_items')) {
                    DB::table('menu_item_variants')
                        ->whereIn('item_id', function ($query) use ($business) {
                            $query->select('id')->from('menu_items')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('menu_item_add_ons') && Schema::hasTable('menu_items')) {
                    DB::table('menu_item_add_ons')
                        ->whereIn('item_id', function ($query) use ($business) {
                            $query->select('id')->from('menu_items')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('ai_tool_calls') && Schema::hasTable('ai_runs')) {
                    DB::table('ai_tool_calls')
                        ->whereIn('ai_run_id', function ($query) use ($business) {
                            $query->select('id')->from('ai_runs')->where('business_id', $business->id);
                        })->delete();
                }

                if (Schema::hasTable('business_ai_statement_collections') && Schema::hasTable('business_ai_billing_statements')) {
                    DB::table('business_ai_statement_collections')
                        ->whereIn('billing_statement_id', function ($query) use ($business) {
                            $query->select('id')->from('business_ai_billing_statements')->where('business_id', $business->id);
                        })->delete();
                }

                // 9. Explicitly delete records from all database tables containing business_id column
                $tablesToClean = [
                    'restaurant_order_sequences',
                    'restaurant_orders',
                    'carts',
                    'menu_deals',
                    'menu_flyers',
                    'menu_item_variants',
                    'menu_item_add_ons',
                    'menu_items',
                    'menu_categories',
                    'menu_import_logs',
                    'ai_provider_calls',
                    'business_ai_budget_entries',
                    'business_ai_billing_events',
                    'business_ai_spend_reservations',
                    'business_ai_billing_statements',
                    'business_ai_settings',
                    'business_ai_credentials',
                    'business_ai_billing_settings',
                    'ai_runs',
                    'knowledge_chunks',
                    'knowledge_faqs',
                    'knowledge_sources',
                    'messages',
                    'conversations',
                    'customers',
                    'whatsapp_gateway_events',
                    'whatsapp_session_secrets',
                    'whatsapp_connections',
                    'business_hours',
                    'subscriptions',
                    'business_members',
                ];

                foreach ($tablesToClean as $table) {
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'business_id')) {
                        DB::table($table)->where('business_id', $business->id)->delete();
                    }
                }

                // 10. Force delete business record
                $business->forceDelete();
            });

            return ApiResponse::success([
                'id' => $id,
                'message' => "Business '{$name}' and all associated database records, user accounts, WhatsApp voice notes, and media files have been permanently purged.",
            ]);
        } catch (\Throwable $e) {
            Log::error("Purge business error for business {$id}: ".$e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::error(
                "Failed to purge business '{$name}': ".$e->getMessage(),
                'BUSINESS_PURGE_FAILED',
                500,
                [
                    'error_class' => get_class($e),
                    'file' => basename($e->getFile()),
                    'line' => $e->getLine(),
                ]
            );
        }
    }

    /**
     * SuperAdmin Direct Business Creation (matching signup fields)
     */
    public function storeBusiness(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'phone' => 'nullable|string|max:50',
            'password' => 'required|string|min:8',
            'business_name' => 'required|string|max:255',
            'business_type' => 'required|string|in:restaurant,salon,clinic,ecommerce,agency,other',
            'currency' => 'nullable|string|max:10',
            'plan_id' => 'nullable|string',
            'activate_immediately' => 'nullable|boolean',
            'billing_model' => [
                Rule::requiredIf($request->boolean('activate_immediately', true)),
                'nullable',
                'string',
                Rule::in(BusinessBillingContract::BILLING_MODELS),
            ],
        ]);

        $configuredTrialDays = app(PlatformSettingsService::class)->getTrialDays();
        $activateImmediately = $validated['activate_immediately'] ?? true;
        if ($activateImmediately && $validated['billing_model'] === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            return ApiResponse::error(
                'MONTHLY_BILLING_NOT_READY',
                'Monthly Subscription provisioning is not enabled yet. Create the business as pending instead.',
                422,
            );
        }

        $result = DB::transaction(function () use ($validated, $configuredTrialDays, $activateImmediately, $request) {
            $activationAt = now();
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
                'is_superadmin' => false,
            ]);

            $businessName = $validated['business_name'];
            $businessType = $validated['business_type'];
            $requestedPlan = strtolower($validated['plan_id'] ?? 'business');

            $business = Business::create([
                'name' => $businessName,
                'slug' => strtolower(Str::slug($businessName).'-'.Str::random(5)),
                'type' => $businessType,
                'phone' => $validated['phone'] ?? null,
                'currency' => $validated['currency'] ?? 'PKR',
                'timezone' => 'Asia/Karachi',
                'is_active' => false,
                'approval_status' => 'pending',
                'requested_plan' => $requestedPlan,
                'trial_ends_at' => null,
            ]);

            if ($activateImmediately) {
                $this->provisionInitialBillingContract(
                    $business,
                    $validated['billing_model'],
                    $activationAt,
                    (string) $request->user()->id,
                    'Initial billing model provisioned during SuperAdmin direct activation',
                );
            }

            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'role' => 'owner',
                'is_active' => true,
            ]);

            for ($day = 0; $day <= 6; $day++) {
                BusinessHour::create([
                    'business_id' => $business->id,
                    'day_of_week' => $day,
                    'open_time' => '09:00:00',
                    'close_time' => '22:00:00',
                    'is_closed' => false,
                ]);
            }

            if ($activateImmediately) {
                $planSlug = $requestedPlan === 'trial' ? 'business' : $requestedPlan;
                $plan = Plan::where('id', $planSlug)
                    ->orWhere('slug', $planSlug)
                    ->orWhere('id', 'plan-'.$planSlug)
                    ->first() ?: Plan::where('slug', 'business')->first();

                Subscription::create([
                    'business_id' => $business->id,
                    'plan_id' => $plan ? $plan->id : 'plan-business',
                    'status' => 'trialing',
                    'billing_cycle' => 'monthly',
                    'amount' => 0.00,
                    'currency' => $business->currency ?? 'PKR',
                    'starts_at' => $activationAt,
                    'trial_ends_at' => $activationAt->copy()->addDays($configuredTrialDays),
                    'current_period_ends_at' => $activationAt->copy()->addDays($configuredTrialDays),
                ]);

                $business->forceFill([
                    'is_active' => true,
                    'approval_status' => 'approved',
                    'trial_ends_at' => $activationAt->copy()->addDays($configuredTrialDays),
                ])->save();
            }

            return [
                'user' => $user,
                'business' => $business,
            ];
        });

        return ApiResponse::success([
            'id' => $result['business']->id,
            'name' => $result['business']->name,
            'owner_name' => $result['user']->name,
            'email' => $result['user']->email,
            'approval_status' => $result['business']->approval_status,
            'is_active' => (bool) $result['business']->is_active,
            'message' => 'New business store onboarded successfully by SuperAdmin.',
        ], [], 201);
    }

    /**
     * Toggle AI bot reply capability for a business store
     */
    public function toggleBusinessAi(Request $request, string $id): JsonResponse
    {
        $business = Business::findOrFail($id);
        $metadata = $business->metadata ?? [];
        $currentAiState = $business->isAiEnabled();
        $newAiState = ! $currentAiState;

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
        $whatsAppService->disconnect($business);

        return ApiResponse::success([
            'message' => 'WhatsApp disconnected successfully for '.$business->name,
            'success' => true,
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
            'message' => 'WhatsApp reconnection initiated for '.$business->name,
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
            'message' => 'Fresh QR code generated for '.$business->name,
            'status' => $connection->status,
            'qr_code' => $connection->qr_code ?? $result['qr_code'] ?? null,
        ]);
    }

    /**
     * Infrastructure & Service Health Monitor
     */
    /** How the bot has been doing over the last N hours (default 24): turns, failures, delay, throttling, flagged chats. */
    public function botHealth(Request $request): JsonResponse
    {
        return ApiResponse::success(app(\App\Domain\Agent\BotHealthReport::class)->build((int) $request->query('hours', 24)));
    }

    public function systemHealth(): JsonResponse
    {
        // 1. Database check
        $dbStatus = 'healthy';
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $dbStatus = 'down: '.$e->getMessage();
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
        $geminiModel = app(GlobalAiModelService::class)->current()?->provider_model_id;
        $geminiStatus = $geminiModel ? 'configured ('.$geminiModel.')' : 'not configured';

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
                    'id' => 'err-'.$conn->id,
                    'timestamp' => $conn->updated_at?->diffForHumans() ?? 'Recent',
                    'message' => $conn->last_error,
                    'details' => 'Gateway socket/API failure',
                ];
            }

            return [
                'id' => $conn?->id ?? ('conn-'.$business->id),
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
        $activeModel = app(GlobalAiModelService::class)->current()?->provider_model_id;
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
        $overallAvgLatency = (int) AiRun::avg('latency_ms');

        $businesses = Business::all()->map(function ($b) use ($activeModel) {
            $convCount = Conversation::where('business_id', $b->id)->count();
            $msgCount = Message::where('business_id', $b->id)->where('sender_type', 'ai')->count();
            $toolsCount = Message::where('business_id', $b->id)->where('sender_type', 'ai')->whereNotNull('metadata')->count();
            $failedCount = Message::where('business_id', $b->id)->where('status', 'failed')->count();
            $avgLatency = (int) AiRun::where('business_id', $b->id)->avg('latency_ms');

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
                'model' => rescue(fn () => app(BusinessAiRuntimePolicyResolver::class)->resolve($b)->requestedModel, $activeModel),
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
            'fallback_models' => [],
            'total_conversations' => $totalConversations,
            'total_ai_messages' => $totalAiMessages,
            'today_ai_messages' => $todayAiMessages,
            'total_tool_calls' => $totalToolCalls,
            'total_failures' => $totalFailures,
            'avg_response_time_ms' => $overallAvgLatency > 0 ? $overallAvgLatency : null,
            'daily_quota_limit' => null,
            'status' => $activeModel ? 'configured' : 'not_configured',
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

            $contentPreview = $msg->content ? (mb_strlen($msg->content) > 100 ? mb_substr($msg->content, 0, 100).'...' : $msg->content) : '[Media / Attachment]';

            $activities->push([
                'id' => 'msg-'.$msg->id,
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
                'id' => 'ord-'.$ord->id,
                'created_at' => $ord->created_at?->toIso8601String(),
                'timestamp' => $ord->created_at?->diffForHumans() ?? 'Just now',
                'actorName' => $ord->customer_name ?? 'WhatsApp Customer',
                'actorRole' => 'Customer',
                'action' => 'Order '.$statusLabel,
                'actionType' => 'user',
                'businessId' => (string) $ord->business_id,
                'businessName' => $ord->business?->name ?? 'System Store',
                'details' => 'Order #ORD-'.substr($ord->id, 0, 6).' for PKR '.number_format((float) ($ord->total ?? 0)).' placed ('.($ord->type ?? 'delivery').')',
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
                'id' => 'conn-'.$conn->id,
                'created_at' => $conn->updated_at?->toIso8601String(),
                'timestamp' => $conn->updated_at?->diffForHumans(),
                'actorName' => $conn->isMetaCloud() ? 'Meta Cloud API Gateway' : 'Baileys Multi-Device Gateway',
                'actorRole' => 'Transport Engine',
                'action' => 'WhatsApp Session '.strtoupper($conn->status),
                'actionType' => 'whatsapp',
                'businessId' => (string) $conn->business_id,
                'businessName' => $conn->business?->name ?? 'System Store',
                'details' => "Transport socket status updated to {$conn->status}".($conn->last_error ? " (Last error: {$conn->last_error})" : ''),
                'status' => $conn->status === 'connected' ? 'success' : ($conn->status === 'disconnected' ? 'error' : 'warning'),
            ]);
        }

        // 4. Business Stores Events
        $recentBusinesses = Business::latest('created_at')
            ->take(20)
            ->get();

        foreach ($recentBusinesses as $b) {
            $activities->push([
                'id' => 'biz-'.$b->id,
                'created_at' => $b->created_at?->toIso8601String(),
                'timestamp' => $b->created_at?->diffForHumans(),
                'actorName' => $b->users->first()?->name ?? 'Store Owner',
                'actorRole' => 'Store Owner',
                'action' => 'Store Registered',
                'actionType' => 'business',
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'details' => 'New '.($b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant')).' store onboarded with phone '.($b->phone ?? 'N/A'),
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
                'joinedAt' => $u->created_at ? $u->created_at->format('M d, Y') : null,
                'lastLoginAt' => $u->updated_at ? $u->updated_at->diffForHumans() : null,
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
        $dbPlans = Plan::where('is_active', true)->get();

        $businesses = Business::with(['activeSubscription.plan', 'monthlySubscriptions.planVersion.plan', 'users'])->get();

        $plansList = $dbPlans->map(function ($p) use ($businesses) {
            $activeCount = $businesses->filter(function ($b) use ($p) {
                if ($b->activeSubscription && $b->activeSubscription->plan_id === $p->id) {
                    return true;
                }
                $monthlySub = $b->monthlySubscriptions->whereIn('status', \App\Models\BusinessSubscription::NON_TERMINAL_STATUSES)->first();
                if ($monthlySub && $monthlySub->plan_id === $p->id) {
                    return true;
                }

                return false;
            })->count();

            return [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'priceMonthly' => (float) $p->price_monthly,
                'priceYearly' => (float) $p->price_yearly,
                'currency' => $p->currency,
                'maxStaffUsers' => $p->max_staff_users,
                'activeBusinesses' => $activeCount,
                'activeSubscribers' => $activeCount,
                'description' => $p->description,
                'features' => $p->features,
                'isPublic' => (bool) $p->is_public,
            ];
        });

        $subscriptions = $businesses->map(function ($b) {
            $sub = $b->activeSubscription;
            $monthlySub = $b->monthlySubscriptions->whereIn('status', \App\Models\BusinessSubscription::NON_TERMINAL_STATUSES)->sortByDesc('created_at')->first();

            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');

            if ($sub) {
                return [
                    'id' => $sub->id,
                    'businessId' => (string) $b->id,
                    'businessName' => $b->name,
                    'planName' => $sub->plan?->name,
                    'planId' => $sub->plan_id,
                    'billingCycle' => $sub->billing_cycle ?? 'monthly',
                    'status' => $sub->status,
                    'amount' => (float) ($sub->plan?->price_monthly ?? $sub->amount),
                    'currency' => $sub->currency ?? 'PKR',
                    'nextBillingDate' => $sub->current_period_ends_at?->format('M d, Y'),
                    'joinedAt' => $b->created_at ? $b->created_at->format('M d, Y') : 'Recent',
                    'ordersCount' => $orderCount,
                    'totalRevenue' => $totalRevenue,
                ];
            }

            if ($monthlySub) {
                $version = $monthlySub->planVersion;
                $plan = $version?->plan;

                return [
                    'id' => $monthlySub->id,
                    'businessId' => (string) $b->id,
                    'businessName' => $b->name,
                    'planName' => $plan?->name,
                    'planId' => $monthlySub->plan_id,
                    'billingCycle' => 'monthly',
                    'status' => $monthlySub->status,
                    'amount' => $version ? (float) ($version->price_minor / 100) : 0.0,
                    'currency' => $monthlySub->currency ?? 'PKR',
                    'nextBillingDate' => $monthlySub->current_period_end?->format('M d, Y'),
                    'joinedAt' => $b->created_at ? $b->created_at->format('M d, Y') : 'Recent',
                    'ordersCount' => $orderCount,
                    'totalRevenue' => $totalRevenue,
                ];
            }

            return [
                'id' => null,
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'planName' => null,
                'planId' => null,
                'billingCycle' => null,
                'status' => $b->is_active ? 'unsubscribed' : 'suspended',
                'amount' => 0.0,
                'currency' => $b->currency ?? 'PKR',
                'nextBillingDate' => null,
                'joinedAt' => $b->created_at ? $b->created_at->format('M d, Y') : 'Recent',
                'ordersCount' => $orderCount,
                'totalRevenue' => $totalRevenue,
            ];
        });

        return ApiResponse::success([
            'plans' => $plansList,
            'subscriptions' => $subscriptions,
        ]);
    }

    /**
     * Update plan details (price, limits, features)
     */
    public function updatePlan(Request $request, string $id): JsonResponse
    {
        return $this->phaseOneDisabled('Subscription plan editing is disabled while the commercial billing model is being finalized.');

        $plan = Plan::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string',
            'price_monthly' => 'sometimes|numeric|min:0',
            'price_yearly' => 'sometimes|numeric|min:0',
            'max_staff_users' => 'sometimes|integer|min:1',
            'description' => 'nullable|string',
            'features' => 'nullable|array',
            'is_active' => 'sometimes|boolean',
            'is_public' => 'sometimes|boolean',
        ]);

        $plan->update($validated);

        if (isset($validated['price_monthly'])) {
            Subscription::where('plan_id', $plan->id)
                ->update(['amount' => $plan->price_monthly]);
        }

        return ApiResponse::success([
            'message' => 'Subscription plan updated successfully.',
            'plan' => $plan,
        ]);
    }

    /**
     * Assign or change plan for a business
     */
    public function assignPlan(Request $request, string $businessId): JsonResponse
    {
        return $this->phaseOneDisabled('Subscription plan assignment is disabled while the commercial billing model is being finalized.');

        $business = Business::findOrFail($businessId);

        $validated = $request->validate([
            'plan_id' => 'required|string|exists:plans,id',
            'billing_cycle' => 'nullable|string|in:monthly,yearly',
            'status' => 'nullable|string|in:trialing,active,grace_period,expired,cancelled',
        ]);

        $plan = Plan::findOrFail($validated['plan_id']);
        $cycle = $validated['billing_cycle'] ?? 'monthly';
        $amount = $cycle === 'yearly' ? $plan->price_yearly : $plan->price_monthly;
        $status = $validated['status'] ?? 'active';

        // Update metadata plan for fallback compatibility
        $metadata = $business->metadata ?? [];
        $metadata['plan'] = $plan->name;
        $business->metadata = $metadata;
        $business->save();

        // Create or update subscription
        $subscription = Subscription::updateOrCreate(
            ['business_id' => $business->id],
            [
                'plan_id' => $plan->id,
                'status' => $status,
                'billing_cycle' => $cycle,
                'amount' => $amount,
                'currency' => $plan->currency,
                'starts_at' => now(),
                'current_period_ends_at' => $cycle === 'yearly' ? now()->addYear() : now()->addMonth(),
                'payment_method' => 'admin_assigned',
            ]
        );

        return ApiResponse::success([
            'message' => "Plan '{$plan->name}' successfully assigned to {$business->name}.",
            'subscription' => $subscription->load('plan'),
        ]);
    }

    /**
     * Update feature override setting for a specific business
     */
    public function updateFeatureOverride(Request $request, string $id): JsonResponse
    {
        $business = Business::find($id);
        if (! $business) {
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
                $whatsAppService = app(WhatsAppService::class);
                $whatsAppService->disconnect($business);
            } catch (\Throwable $e) {
                Log::warning('Failed to disconnect Baileys on feature override: '.$e->getMessage());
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
        $hasSecret = ! empty(config('services.whatsapp_gateway.secret')) || ! empty(env('GATEWAY_SECRET'));
        $platform = app(PlatformSettingsService::class);
        $globalModel = app(GlobalAiModelService::class)->current();
        $managedCredential = app(ManagedGeminiCredentialService::class)->status();

        $defaultSettings = [
            'general' => [
                'platformName' => 'OrderPilot',
                'supportEmail' => 'support@orderpilot.ai',
                'defaultCurrency' => 'PKR',
                'defaultTimezone' => 'Asia/Karachi',
                'allowPublicSignups' => true,
            ],
            'defaults' => [
                'defaultPlan' => null,
                'trialDays' => $platform->getTrialDays(),
            ],
            'gateway' => [
                'baileysServerUrl' => config('services.whatsapp_gateway.url', 'http://localhost:3001'),
                'metaCloudWebhookUrl' => config('app.url').'/api/v1/whatsapp/events',
                'session_secret_configured' => $hasSecret,
                'enableCoexistence' => true,
            ],
            'aiRuntime' => [
                'defaultModel' => $globalModel ? ['id' => $globalModel->id, 'provider_model_id' => $globalModel->provider_model_id, 'display_name' => $globalModel->display_name] : null,
                'fallbackEnabled' => true,
                'fallbackModels' => app(GeminiLlmClient::class)->getRuntimeCandidateModels($globalModel?->provider_model_id),
                'managedCredential' => $managedCredential,
            ],
        ];

        $savedSettings = $platform->getSettings();
        if ($savedSettings !== []) {
            $settings = $defaultSettings;
            foreach (['general', 'defaults', 'gateway'] as $section) {
                foreach (array_keys($defaultSettings[$section]) as $key) {
                    if (array_key_exists($key, $savedSettings[$section] ?? [])) {
                        $settings[$section][$key] = $savedSettings[$section][$key];
                    }
                }
            }
            $settings['gateway']['session_secret_configured'] = $hasSecret;

            return ApiResponse::success($settings);
        }

        return ApiResponse::success($defaultSettings);
    }

    /**
     * Update platform settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'general' => 'nullable|array:platformName,supportEmail,defaultCurrency,defaultTimezone,allowPublicSignups',
            'general.platformName' => 'nullable|string|max:100',
            'general.supportEmail' => 'nullable|email|max:150',
            'general.defaultCurrency' => 'nullable|string|max:10',
            'general.defaultTimezone' => 'nullable|string|max:50',
            'general.allowPublicSignups' => 'nullable|boolean',
            'defaults' => 'nullable|array:defaultPlan,trialDays',
            'defaults.defaultPlan' => 'nullable|string|in:Starter,Pro,Business',
            'defaults.trialDays' => 'nullable|integer|min:0|max:365',
            'gateway' => 'nullable|array:baileysServerUrl,metaCloudWebhookUrl,enableCoexistence',
            'gateway.baileysServerUrl' => 'nullable|url|max:255',
            'gateway.metaCloudWebhookUrl' => 'nullable|url|max:255',
            'gateway.enableCoexistence' => 'nullable|boolean',
        ]);

        DB::table('system_settings')->updateOrInsert(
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

    /**
     * SuperAdmin action: Dispatch password reset instructions to a target user email
     */
    public function sendUserPasswordReset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $authService = app(AuthService::class);
        $result = $authService->forgotPassword($validated['email']);

        return ApiResponse::success([
            'message' => "Password reset instructions sent successfully to {$validated['email']}.",
            'details' => $result['message'],
        ]);
    }

    /**
     * AI quality evaluation metrics layer.
     */
    public function aiQualityEvaluation(Request $request): JsonResponse
    {
        $businessId = $request->query('business_id');
        $days = (int) $request->query('days', 30);

        $evalService = app(\App\Domain\AI\Services\AiQualityEvaluationService::class);
        $result = $evalService->evaluate($businessId ? (string) $businessId : null, $days);

        return ApiResponse::success($result);
    }

    private function phaseOneDisabled(string $message): JsonResponse
    {
        return ApiResponse::error('FEATURE_DISABLED', $message, 410);
    }

    private function provisionInitialBillingContract(
        Business $business,
        string $billingModel,
        \Carbon\CarbonInterface $effectiveFrom,
        string $createdBy,
        string $reason,
        bool $allowCreate = true,
    ): BusinessBillingContract {
        $contracts = BusinessBillingContract::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderBy('effective_from')
            ->lockForUpdate()
            ->get();

        if ($contracts->isEmpty()) {
            if (! $allowCreate) {
                throw new LogicException('BILLING_CONTRACT_CONFLICT');
            }

            return $this->billingContracts->create(
                $business->id,
                $billingModel,
                $effectiveFrom,
                $reason,
                null,
                $createdBy,
            );
        }

        $matching = $contracts->filter(fn (BusinessBillingContract $contract): bool =>
            $contract->billing_model === $billingModel
            && $contract->effective_from->lessThanOrEqualTo($effectiveFrom)
            && ($contract->effective_until === null || $contract->effective_until->greaterThan($effectiveFrom))
        );

        if ($contracts->count() === 1 && $matching->count() === 1) {
            return $matching->first();
        }

        throw new LogicException('BILLING_CONTRACT_CONFLICT');
    }
}
