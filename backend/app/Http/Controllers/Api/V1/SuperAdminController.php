<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\TenantRetentionService;
use App\Support\LikeSearch;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\Entitlements\FeatureOverridePolicy;

use App\Domain\Agent\BotHealthReport;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Runtime\GlobalAiModelService;
use App\Domain\AI\Runtime\ManagedGeminiCredentialService;
use App\Domain\AI\Services\AiQualityEvaluationService;
use App\Domain\Business\Services\BusinessApprovalException;
use App\Domain\Business\Services\BusinessApprovalService;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Onboarding\MonthlyBusinessApprovalService;
use App\Domain\CommercialBilling\Onboarding\OnboardingException;
use App\Domain\CommercialBilling\Onboarding\SignupPlanConsentService;
use App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService;
use App\Models\BusinessCommercialModel;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Enums\BusinessMemberRole;
use App\Http\Controllers\Controller;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\BusinessWallet;
use App\Models\WalletReservation;
use App\Models\Business;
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

class SuperAdminController extends Controller
{
    /**
     * Platform KPIs & Overview metrics
     */
    public function overview(): JsonResponse
    {
        $totalBusinesses = Business::count();
        $trialActiveBusinesses = Business::trialActive()->count();
        $trialExpiredBusinesses = Business::trialExpiredUnpaid()->count();
        $suspendedBusinesses = Business::where('is_active', false)
            ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'))
            ->count();
        $pendingBusinesses = Business::where('approval_status', 'pending')->count();

        // Active businesses: approved & is_active, excluding trial active and trial expired
        $activeBusinesses = Business::where('is_active', true)
            ->where(fn ($q) => $q->where('approval_status', 'approved')->orWhereNull('approval_status'))
            ->whereNotIn('id', Business::trialActive()->select('id'))
            ->whereNotIn('id', Business::trialExpiredUnpaid()->select('id'))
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

        $trialAlerts = Business::trialExpiredUnpaid()
            ->with(['users'])
            ->latest('trial_ends_at')
            ->take(10)
            ->get()
            ->map(function ($b) {
                $owner = $b->ownerMember();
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
                    $isTrialExpired = $b->isTrialExpiredForDisplay();
                    $isTrialActive = $b->isTrialActive();

                    $status = match ($b->approval_status) {
                        'pending' => 'pending',
                        'rejected' => 'rejected',
                        default => ! $b->is_active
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
                        'owner_name' => $b->ownerMember()?->name ?? 'N/A',
                        'is_active' => (bool) $b->is_active,
                        'is_trial_active' => $isTrialActive,
                        'is_trial_expired' => $isTrialExpired,
                        'status' => $status,
                        'plan' => $activeSub?->plan?->name ?? (ucfirst($b->requested_plan ?? 'Business').' Plan'),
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
            $search = LikeSearch::contains(strtolower($request->query('search')));
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$search]);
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
                    ->whereNotIn('id', Business::trialExpiredUnpaid()->select('id'));
            } elseif ($status === 'trial' || $status === 'trial_active') {
                $query->trialActive();
            } elseif ($status === 'expired' || $status === 'trial_expired') {
                $query->trialExpiredUnpaid();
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

        // Monthly restaurants: the list must show the monthly plan they are on (and its state), not the legacy plan field / "Business Plan".
        $monthlySubs = \App\Models\BusinessSubscription::query()->whereIn('business_id', collect($businesses->items())->pluck('id'))->get()->keyBy('business_id');
        $monthlyVersions = \App\Models\SubscriptionPlanVersion::query()->whereIn('id', $monthlySubs->pluck('plan_version_id'))->get()->keyBy('id');
        $statusReader = app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionStatusReader::class);

        $items = collect($businesses->items())->map(function ($b) use ($monthlySubs, $monthlyVersions, $statusReader) {
            $monthly = $monthlySubs[$b->id] ?? null;
            $monthlyPlan = $monthly ? [
                'name' => $monthlyVersions[$monthly->plan_version_id]->name ?? null,
                'state' => $statusReader->statusOf($monthly)->state,
                'scheduled_plan_pending' => $monthly->scheduled_plan_version_id !== null,
            ] : null;
            $owner = $b->ownerMember();
            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');
            $waConn = $b->whatsappConnection;
            $activeSub = $b->relationLoaded('activeSubscription')
                ? $b->activeSubscription
                : $b->activeSubscription()->with('plan')->first();

            return [
                'id' => $b->id,
                'name' => $b->name,
                'slug' => $b->slug,
                'type' => $b->type?->value ?? (is_string($b->type) ? $b->type : 'restaurant'),
                'phone' => $b->phone,
                'is_active' => (bool) $b->is_active,
                'approval_status' => $b->approval_status ?? 'approved',
                'requested_plan' => $b->requested_plan ?? 'trial',
                'trial_ends_at' => $b->trial_ends_at?->toIso8601String(),
                'is_trial_expired' => $b->isTrialExpiredForDisplay(),
                'is_trial_active' => $b->isTrialActive(),
                'plan' => $monthlyPlan['name'] ?? $activeSub?->plan?->name ?? (ucfirst($b->requested_plan ?? 'Business').' Plan'),
                'monthly_plan' => $monthlyPlan,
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

        $planAccess = [
            'active_subscription' => $activeSub ? [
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
            ] : null,
            'requested_plan' => $business->requested_plan,
            'business_trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
            'trial_expired' => $business->isTrialExpiredForDisplay(),
        ];
        // A monthly restaurant: the derived subscription state (spec §8.8), never the legacy trial flags or weekly row.
        $monthlyStatus = app(\App\Domain\CommercialBilling\Access\BusinessAccessPolicy::class)->subscriptionStatus($business);
        if ($monthlyStatus !== null) {
            $planAccess['monthly_subscription'] = $monthlyStatus->toArray() + ['subscription_id' => $monthlyStatus->subscriptionId, 'plan_version_id' => $monthlyStatus->entitledVersionId];
            $planAccess['trial_expired'] = false;
            // The plan a monthly restaurant is really on (the entitled published version), not the legacy subscription row or "No active plan".
            $entitledVersion = \App\Models\SubscriptionPlanVersion::query()->find($monthlyStatus->entitledVersionId);
            if ($entitledVersion !== null) {
                $planAccess['active_subscription'] = [
                    'id' => (string) $monthlyStatus->subscriptionId, 'plan_id' => (string) $entitledVersion->plan_id,
                    'plan_name' => $entitledVersion->name.' (version '.$entitledVersion->version.')', 'status' => $monthlyStatus->state,
                    'billing_cycle' => 'monthly', 'amount' => $entitledVersion->price_minor / 100, 'currency' => $entitledVersion->currency ?? 'PKR',
                    'starts_at' => $monthlyStatus->since?->toIso8601String(), 'trial_ends_at' => $monthlyStatus->state === 'trialing' ? $monthlyStatus->coveredUntil?->toIso8601String() : null,
                    'current_period_ends_at' => $monthlyStatus->coveredUntil?->toIso8601String(),
                ];
            }
        }

        $computedStatus = match ($business->approval_status) {
            'pending' => 'pending',
            'rejected' => 'rejected',
            default => ! $business->is_active
                ? 'suspended'
                : ($monthlyStatus !== null
                    ? ['trialing' => 'trial_active', 'active' => 'active', 'grace' => 'subscription_grace', 'expired' => 'subscription_expired', 'cancelled' => 'subscription_cancelled'][$monthlyStatus->state]
                    : ($business->isTrialExpiredForDisplay()
                        ? 'trial_expired'
                        : ($business->isTrialActive()
                            ? 'trial_active'
                            : 'active'))),
        };

        if ($business->approval_status === 'pending') {
            $computedPlan = 'Free Trial';
            $subPlanName = 'Free Trial (Pending Review)';
            $subAmount = 0;
            $subStatus = 'pending';
            $subRenewsAt = 'Pending Approval';
        } elseif ($business->trial_ends_at && $business->trial_ends_at->isFuture() && ! $activeSub) {
            $computedPlan = 'Free Trial';
            $subPlanName = 'Free Trial (Business Plan)';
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
                'description' => 'OFF by default (Meta is the default connection). Switch on only for a restaurant you approved: it then sees the QR option. Unofficial, so the number can be banned by WhatsApp.',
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

        $hasAuthoritativePlan = (bool) ($activeSub && $activeSub->plan);
        $accessPolicy = app(BusinessAccessPolicy::class);
        $resolver = app(EntitlementResolver::class);
        $featureAccess = array_map(function ($feat) use ($business, $activeSub, $hasAuthoritativePlan, $accessPolicy, $resolver) {
            $key = $feat['featureKey'];
            $planAccess = $hasAuthoritativePlan ? (bool) $activeSub->plan->hasFeature($key) : null;
            $entitlement = $resolver->resolve($business, $key);

            return [
                'featureKey' => $key,
                'featureName' => $feat['featureName'],
                'description' => $feat['description'],
                'planAccess' => $planAccess,
                'adminOverride' => $business->getFeatureOverride($key),
                'finalAccess' => $accessPolicy->featureEnabled($business, $key),
                'overrideReason' => $business->getFeatureOverrideReason($key),
                // Phase 6: the canonical decision behind finalAccess (for PAYG, planAccess is legacy information only).
                'entitlementState' => $entitlement->state,
                'entitlementSource' => $entitlement->source,
            ];
        }, $featuresCatalog);

        return ApiResponse::success([
            'id' => (string) $business->id,
            'name' => $business->name,
            'slug' => $business->slug,
            'type' => $business->type?->value ?? (is_string($business->type) ? $business->type : 'restaurant'),
            'ownerName' => $business->ownerMember()?->name ?? 'N/A',
            'email' => $business->ownerMember()?->email ?? 'N/A',
            'phone' => $business->phone ?? 'N/A',
            'is_active' => (bool) $business->is_active,
            'status' => $computedStatus,
            'approval_status' => $business->approval_status ?? 'approved',
            'requested_plan' => $business->requested_plan ?? 'trial',
            'trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
            'is_trial_expired' => $business->isTrialExpiredForDisplay(),
            'is_trial_active' => $business->isTrialActive(),
            'plan' => $computedPlan,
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
            // Which assistant answers this restaurant's new customer chats: the platform mode and this restaurant's switch.
            'agent_bot' => [
                'platform_mode' => (string) config('agent.rollout.mode', 'off'),
                'kernel_available' => (bool) config('agent.kernel.enabled', false),
                'override' => $business->getFeatureOverride('ai_kernel'),
                'uses_new_assistant' => AgentKernelRouting::rolloutCoversBusiness($business),
                'pilot_here' => (bool) config('agent.pilot.enabled', false) && (string) config('agent.pilot.business_id', '') === (string) $business->id,
            ],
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
     * Fresh consent: approval is refused (409 FRESH_CONSENT_REQUIRED) while the customer has not accepted the terms approval would apply.
     * A model/package different from what the customer accepted is stored as a proposal (needs a reason, as before); terms that moved on
     * their own (PAYG terms version, consent text) are derived. A proposal can be withdrawn explicitly (`withdraw_proposal` + reason).
     *
     * @param  array<string, mixed>  $selection
     */
    private function freshConsentGate(Request $request, Business $pending, array $selection, string $model): ?JsonResponse
    {
        $svc = app(SignupTermsReconsentService::class);
        $actor = (string) $request->user()?->id;
        $reason = trim((string) $request->input('reason', ''));

        if (isset($selection['proposal']) && filter_var($request->input('withdraw_proposal'), FILTER_VALIDATE_BOOLEAN)) {
            if (mb_strlen($reason) < 3) {
                return ApiResponse::error('VALIDATION_ERROR', 'Give a reason for withdrawing the proposed terms.', 422, ['reason' => ['Give a reason for withdrawing the proposed terms.']]);
            }
            $svc->withdraw((string) $pending->id, $reason, $actor);
            $pending = $pending->fresh();
            $selection = $svc->selection($pending) ?? $selection;
            $model = (string) ($selection['model'] ?? $model);
        }

        // What the request asks approval to apply (the customer's own accepted terms by default).
        $askedVersion = $request->input('plan_version_id');
        $askedVersion = is_string($askedVersion) && $askedVersion !== '' ? $askedVersion : null;
        $reqVersion = $askedVersion ?? ($model === ($selection['model'] ?? null) ? ($selection['plan_version_id'] ?? null) : null);
        // Choosing monthly without a plan version: the monthly approval reports that itself (422).
        if ($model === BusinessCommercialModel::MODEL_MONTHLY && $reqVersion === null) {
            // Only when the customer's own accepted model is already monthly. Otherwise the approval would fall back to a stale plan the
            // customer accepted earlier (before they moved to PAYG), skipping their latest acceptance.
            if (($selection['model'] ?? null) === BusinessCommercialModel::MODEL_MONTHLY) {
                return null;
            }

            return ApiResponse::error('VALIDATION_ERROR', 'Choose the monthly plan to propose to the customer.', 422, ['plan_version_id' => ['Choose the monthly plan to propose to the customer.']]);
        }
        $same = fn (array $terms): bool => $model === ($terms['model'] ?? null) && ($model === BusinessCommercialModel::MODEL_PAYG || (string) $reqVersion === (string) ($terms['plan_version_id'] ?? ''));
        $stored = is_array($selection['proposal'] ?? null) ? $selection['proposal'] : null;

        if ($stored !== null && $same($stored)) {
            return $this->freshConsentResponse($pending, 'Waiting for the customer to accept the updated terms. This restaurant cannot be approved until they do.');
        }
        if ($same($selection)) {
            if ($stored !== null) {
                return $this->freshConsentResponse($pending, 'A change to the terms is waiting for the customer to accept it. Withdraw it first to approve the terms they accepted.');
            }
            if ($svc->pending($pending) !== null) {
                return $this->freshConsentResponse($pending, 'Waiting for the customer to accept the updated terms. This restaurant cannot be approved until they do.');
            }

            return null;
        }

        $reconsent = $request->has('reconsent_required') ? filter_var($request->input('reconsent_required'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if (mb_strlen($reason) < 3 || $reconsent === null) {
            return ApiResponse::error('VALIDATION_ERROR', 'The customer accepted different terms. Give a reason and say whether they must accept the new terms again.', 422, ['reason' => ['Give a reason for choosing terms the applicant did not accept.'], 'reconsent_required' => ['Say whether the owner must accept the new terms again.']]);
        }
        try {
            $target = $svc->termsFor($model, $reqVersion);
        } catch (OnboardingException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
        }
        if ($target === null) {
            return ApiResponse::error('PAYG_NOT_AVAILABLE', 'Pay-as-you-go is not available right now.', 422);
        }
        $svc->propose((string) $pending->id, $target, $reason, $reconsent, $actor);
        $this->consentProposalStored = true;

        return $this->freshConsentResponse($pending->fresh(), 'The customer must accept the new terms before this restaurant can be approved. They were asked to review them.');
    }

    private function freshConsentResponse(Business $pending, string $message): JsonResponse
    {
        $view = app(SignupTermsReconsentService::class)->view($pending);

        return ApiResponse::error(SignupTermsReconsentService::REQUIRED, $message, 409, ['previous' => $view['previous'], 'proposed' => $view['proposed'], 'reason' => $view['reason']]  /* objects first: the client keeps the message when the first detail is not a sentence */);
    }

    /**
     * Approve a pending business registration: the one approval instant starts the free trial (exactly 14 days for a new
     * PAYG restaurant) and its pricing, all in one transaction (BusinessApprovalService). A business that is not pending
     * is a 409 and nothing changes; a trial length other than the allowed one is a 422; a business that cannot be priced
     * is not approved (409).
     */
    public function approveBusiness(Request $request, string $id): JsonResponse
    {
        if (! app(SignupPlanConsentService::class)->enabled()) {
            return $this->approveBusinessUnderGate($request, $id);
        }

        // Fresh consent is validated under the same lock propose() and accept() take (the business row), inside the approval transaction:
        // a concurrent propose/accept waits for this transaction (or we wait for it), so approval never applies terms the customer has not
        // accepted. The gate and the approval read the locked row; nothing is read from before the lock.
        $this->consentProposalStored = false;
        $refused = null;
        try {
            return DB::transaction(function () use ($request, $id, &$refused): JsonResponse {
                Business::query()->whereKey($id)->lockForUpdate()->firstOrFail();

                $response = $this->approveBusinessUnderGate($request, $id);
                // A refused approval rolls back everything done in this request, including a proposal withdrawal. The one thing that must
                // persist with its 409 is a new proposal (that refusal exists precisely to record it).
                if ($response->getStatusCode() >= 400 && ! $this->consentProposalStored) {
                    $refused = $response;
                    throw new \RuntimeException('approval refused: rolling back');
                }

                return $response;
            });
        } catch (\RuntimeException $e) {
            if ($refused !== null) {
                // Outside the rolled-back transaction: a pricing-text change that blocked this approval is audited once per business and version.
                $business = Business::find($id);
                if ($business !== null) {
                    app(SignupTermsReconsentService::class)->auditTextChange($business);
                }

                return $refused;
            }
            throw $e;
        }
    }

    private bool $consentProposalStored = false;

    private function approveBusinessUnderGate(Request $request, string $id): JsonResponse
    {
        $pending = Business::findOrFail($id);
        $selection = null;
        $paygMismatchReason = null;

        // Monthly onboarding control ON: the SuperAdmin must confirm the commercial model. With the control OFF this block is skipped
        // entirely and the request is handled exactly as before.
        if (app(SignupPlanConsentService::class)->enabled()) {
            // The customer's own selection at sign-up is the default: approval never silently replaces it.
            $selection = is_array($pending->metadata['signup_selection'] ?? null) ? $pending->metadata['signup_selection'] : null;
            $model = $request->input('commercial_model') ?: ($selection['model'] ?? null);
            if ($selection !== null) {
                $blocked = $this->freshConsentGate($request, $pending, $selection, (string) $model);
                if ($blocked !== null) {
                    return $blocked;
                }
                // A withdrawn proposal changes the stored selection.
                $selection = is_array($pending->fresh()->metadata['signup_selection'] ?? null) ? $pending->fresh()->metadata['signup_selection'] : $selection;
                $model = $request->input('commercial_model') ?: ($selection['model'] ?? null);
            }
            if (! in_array($model, [BusinessCommercialModel::MODEL_MONTHLY, BusinessCommercialModel::MODEL_PAYG], true)) {
                return ApiResponse::error('VALIDATION_ERROR', 'Confirm the commercial model for this restaurant: monthly subscription or pay-as-you-go.', 422, ['commercial_model' => ['Choose monthly_subscription or payg.']]);
            }
            if ($model === BusinessCommercialModel::MODEL_MONTHLY) {
                try {
                    $done = app(MonthlyBusinessApprovalService::class)->approve($id, $request->only(['plan_version_id', 'reason', 'reconsent_required', 'trial_days']), (string) $request->user()?->id);
                } catch (BusinessApprovalException $e) {
                    return ApiResponse::error($e->errorCode, $e->getMessage(), 409);
                } catch (OnboardingException $e) {
                    return ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
                }
                $business = $done['business'];

                return ApiResponse::success([
                    'id' => $business->id,
                    'name' => $business->name,
                    'approval_status' => 'approved',
                    'is_active' => true,
                    'commercial_model' => BusinessCommercialModel::MODEL_MONTHLY,
                    'trial_started_at' => $business->trial_started_at?->toIso8601String(),
                    'trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
                    'commercial_pricing' => 'not_applicable',
                    'subscription' => ['id' => $done['subscription']->id, 'plan_version_id' => $done['version']->id, 'plan' => $done['version']->name, 'version' => (int) $done['version']->version, 'price_minor' => (int) $done['version']->price_minor],
                    'message' => "Registration approved for {$business->name} on the monthly {$done['version']->name} plan. ".($done['trial_kept'] ? 'Its original free trial dates were kept.' : '14-day free trial started.'),
                ]);
            }
            // payg: the existing approval below, unchanged.
        }

        try {
            $result = app(BusinessApprovalService::class)
                ->approve($id, $request->only(['plan_id', 'trial_days']), (string) $request->user()?->id);
        } catch (BusinessApprovalException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), 409);
        }

        $business = $result->business;
        if ($selection !== null) {
            // Record what approval did with the customer's selection. Terms that changed before approval were accepted by the customer
            // first (fresh consent), so what changed is read from the consent history, not from a flag the SuperAdmin typed.
            $accepted = collect($selection['history'] ?? [])->where('type', 'accepted')->last();
            $changed = $accepted !== null && in_array($accepted['reason_code'] ?? null, ['model_changed', 'package_changed'], true);
            $selection['confirmed'] = ['model' => BusinessCommercialModel::MODEL_PAYG, 'at' => now()->toIso8601String(), 'by' => (string) $request->user()?->id,
                'changed_from_selection' => $changed, 'reconsent_required' => $accepted !== null, 'terms_changed_since_consent' => false,
                'reason' => $changed ? ($accepted['proposal_reason'] ?? null) : null];
            $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['signup_selection' => $selection])])->save();
        }
        $pricingNote = $result->pricing === CommercialPricingProvisioner::APPLIED ? ' Commercial pricing was applied.' : ' Its existing commercial pricing was kept.';
        $trialNote = $result->trialKept
            ? 'Its original free trial dates were kept.'
            : "{$result->trialDays}-day free trial started.";

        return ApiResponse::success([
            'id' => $business->id,
            'name' => $business->name,
            'approval_status' => 'approved',
            'is_active' => true,
            'trial_started_at' => $business->trial_started_at?->toIso8601String(),
            'trial_ends_at' => $business->trial_ends_at?->toIso8601String(),
            'commercial_pricing' => $result->pricing,
            'message' => "Registration approved for {$business->name}. {$trialNote}{$pricingNote}",
        ]);
    }

    /**
     * Reject business registration request
     */
    public function rejectBusiness(Request $request, string $id): JsonResponse
    {
        Business::findOrFail($id);
        try {
            $business = app(BusinessApprovalService::class)->reject($id);
        } catch (BusinessApprovalException $e) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), 409);
        }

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
    public function purgeBusiness(Request $request, string $id): JsonResponse
    {
        $business = Business::withTrashed()->findOrFail($id);
        $name = $business->name;
        $force = $request->boolean('force');

        // P4d: a purge needs a recorded reason, and a business with retained financial records can never be hard-deleted by code.
        $data = $request->validate(['reason' => 'required|string|min:10|max:500', 'dry_run' => 'sometimes|boolean', 'totp_code' => 'nullable|string|max:32']);
        $retention = app(TenantRetentionService::class);
        $actorId = (string) $request->user()?->id;
        $retained = $retention->retainedRecords((string) $business->id);
        if ($retained !== []) {
            $retention->event((string) $business->id, (string) $name, 'purge_refused', 'refused', $actorId, $data['reason'], ['retained' => $retained]);

            return ApiResponse::error(
                'BUSINESS_PURGE_RETAINED_FINANCIAL_RECORDS',
                "Business '{$name}' has retained financial records and cannot be hard-deleted. Close and anonymise it instead (POST /superadmin/businesses/{id}/anonymise).",
                409,
                ['retained_records' => $retained],
            );
        }
        if ($request->boolean('dry_run')) {
            $retention->event((string) $business->id, (string) $name, 'dry_run_purge', 'dry_run', $actorId, $data['reason'], ['retained' => []]);

            return ApiResponse::success(['dry_run' => true, 'would_purge' => true, 'retained_records' => []]);
        }
        if ($denied = $this->destructiveStepUp($request, $data['totp_code'] ?? null, 'purge', $business, $data['reason'])) {
            return $denied;
        }

        // DB-005: money must not vanish silently. A wallet with a balance or an active hold needs an explicit force.
        $wallet = Schema::hasTable('business_wallets')
            ? BusinessWallet::withoutGlobalScopes()->where('business_id', $business->id)->first()
            : null;
        $activeHolds = $wallet
            ? WalletReservation::withoutGlobalScopes()->where('wallet_id', $wallet->id)->where('status', WalletReservation::STATUS_ACTIVE)->count()
            : 0;
        $balanceMinor = (int) ($wallet?->balance_minor ?? 0);
        if (($balanceMinor !== 0 || $activeHolds > 0) && ! $force) {
            return ApiResponse::error(
                'BUSINESS_PURGE_WALLET_NOT_EMPTY',
                "Business '{$name}' still has wallet funds or active holds. Resolve them, or repeat the request with force=true to purge anyway.",
                409,
                ['balance_minor' => $balanceMinor, 'active_holds' => $activeHolds],
            );
        }

        $orphanedHistory = Schema::hasTable('business_commercial_models') ? DB::table('business_commercial_models')->where('business_id', $business->id)->count() : 0;

        // Files are removed only after the database transaction has committed, so a rollback never leaves a business
        // whose rows survive but whose files are gone.
        $localFiles = [];
        $publicFiles = [];
        $directories = [];

        try {
            DB::transaction(function () use ($business, &$localFiles, &$publicFiles, &$directories) {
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
                    if (! empty($voicePath)) {
                        $localFiles[] = $voicePath;
                    }
                }

                // 3. Delete physical uploaded menu flyer documents from disk
                $flyers = MenuFlyer::where('business_id', $business->id)->get();
                foreach ($flyers as $flyer) {
                    if ($flyer->file_path) {
                        $publicFiles[] = $flyer->file_path;
                    }
                }

                // 4. Delete physical business logo file if custom uploaded
                if ($business->logo_url && str_contains($business->logo_url, 'business-logos/')) {
                    $logoPath = 'business-logos/'.basename($business->logo_url);
                    $publicFiles[] = $logoPath;
                }

                // 5. Delete menu item images if uploaded to storage
                $menuItems = MenuItem::where('business_id', $business->id)->get();
                foreach ($menuItems as $item) {
                    if ($item->image_url && str_contains($item->image_url, 'storage/')) {
                        $relativePath = Str::after($item->image_url, 'storage/');
                        $publicFiles[] = $relativePath;
                    }
                }

                // 6. Delete knowledge source files from disk if present
                if (Schema::hasTable('knowledge_sources')) {
                    $ksList = DB::table('knowledge_sources')
                        ->where('business_id', $business->id)
                        ->get();
                    foreach ($ksList as $ks) {
                        if (! empty($ks->file_path)) {
                            $publicFiles[] = $ks->file_path;
                        }
                    }
                }

                // 7. Delete Baileys / WhatsApp session directory on disk if present
                $baileysSessionDir = storage_path("app/baileys_sessions/{$business->id}");
                if (is_dir($baileysSessionDir)) {
                    $directories[] = $baileysSessionDir;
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

            foreach ($localFiles as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            foreach (array_unique($publicFiles) as $file) {
                try {
                    if (Storage::disk('public')->exists($file)) {
                        Storage::disk('public')->delete($file);
                    }
                } catch (\Throwable $e) {
                    Log::warning("Purge of business {$id}: could not delete a stored file.", ['error' => $e->getMessage()]);
                }
            }
            foreach ($directories as $dir) {
                File::deleteDirectory($dir);
            }

            // CommercialAuditService rows reference the business and are cascade-deleted with it, so the trail of a purge
            // lives in the application log (who, what was left in the wallet, forced or not).
            // Commercial-model history is append-only (trigger) and has no foreign key: its rows outlive the purge by design. They are
            // counted here so the orphans are accounted for in the append-only lifecycle trail instead of silently left behind.
            $retention->event((string) $id, (string) $name, 'purge', 'completed', $actorId, $data['reason'], ['forced' => $force, 'wallet_balance_minor' => $balanceMinor, 'orphaned_model_history_rows' => $orphanedHistory]);
            Log::warning('Business purged by SuperAdmin', [
                'business_id' => $id,
                'business_name' => $name,
                'actor_id' => (string) $request->user()?->id,
                'forced' => $force,
                'wallet_balance_minor' => $balanceMinor,
                'active_holds' => $activeHolds,
            ]);

            return ApiResponse::success([
                'id' => $id,
                'message' => "Business '{$name}' and all associated database records, user accounts, WhatsApp voice notes, and media files have been permanently purged.",
            ]);
        } catch (\Throwable $e) {
            Log::error("Purge business error for business {$id}: ".$e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            // The exception class, file and line stay in the log; the response says only that the purge failed.
            return ApiResponse::error(
                'BUSINESS_PURGE_FAILED',
                "Failed to purge business '{$name}'.",
                500,
            );
        }
    }

    /** Fresh TOTP for a destructive tenant action; a refusal is written to the append-only lifecycle trail and returned as the response. */
    private function destructiveStepUp(Request $request, ?string $code, string $action, Business $business, string $reason): ?JsonResponse
    {
        $user = $request->user();
        $error = app(\App\Services\SuperAdminTwoFactorService::class)->stepUp($user, $code);
        if ($error === null) {
            return null;
        }
        app(TenantRetentionService::class)->event((string) $business->id, (string) $business->name, $action.'_step_up_refused', 'refused', (string) $user?->id, $reason, ['error' => $error]);
        $status = $error === 'STEP_UP_LOCKED' ? 429 : 403;

        return ApiResponse::error($error, 'A fresh authenticator code is required for this destructive action (field totp_code).', $status);
    }

    /**
     * Close and anonymise a business (P4d): deactivate, archive, remove or scrub personal and operational data, and keep the
     * immutable financial ledger and invoice/receipt snapshots. This is the only supported way to end a tenant that has
     * retained financial records. `dry_run` lists what would happen without changing anything.
     */
    public function anonymiseBusiness(Request $request, string $id): JsonResponse
    {
        $business = Business::withTrashed()->findOrFail($id);
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'dry_run' => 'sometimes|boolean',
            'confirm_name' => 'required_unless:dry_run,true,1|nullable|string|max:255',
            'totp_code' => 'nullable|string|max:32',
        ]);
        $dryRun = $request->boolean('dry_run');
        $retention = app(TenantRetentionService::class);

        if (! $dryRun && ($denied = $this->destructiveStepUp($request, $data['totp_code'] ?? null, 'anonymise', $business, $data['reason']))) {
            return $denied;
        }

        if (! $dryRun && ! $retention->isAnonymised($business) && trim(mb_strtolower((string) $data['confirm_name'])) !== trim(mb_strtolower((string) $business->name))) {
            return ApiResponse::error('CONFIRMATION_MISMATCH', 'Type the exact business name to confirm.', 422);
        }

        try {
            $result = $retention->anonymise($business, (string) $request->user()?->id, $data['reason'], $dryRun);
        } catch (\Throwable $e) {
            Log::error("Anonymise business error for business {$id}: ".$e->getMessage(), ['exception' => get_class($e)]);
            $retention->event((string) $id, (string) $business->name, 'anonymise', 'failed', (string) $request->user()?->id, $data['reason'], []);

            return ApiResponse::error('BUSINESS_ANONYMISE_FAILED', 'Failed to anonymise the business; nothing was changed.', 500);
        }

        return ApiResponse::success($result);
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
        ]);

        try {
            $result = DB::transaction(function () use ($validated, $request) {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => $validated['phone'] ?? null,
                    'password' => Hash::make($validated['password']),
                    'is_superadmin' => false,
                ]);

                $businessName = $validated['business_name'];
                $requestedPlan = strtolower($validated['plan_id'] ?? 'business');

                // Created as a pending registration; "activate immediately" is then exactly the registration approval
                // (BusinessApprovalService): same trial rules, same pricing, same compatibility subscription, same refusals.
                $business = Business::create([
                    'name' => $businessName,
                    'slug' => \App\Support\BusinessSlugGenerator::generate($businessName, $validated['city'] ?? null),
                    'type' => $validated['business_type'],
                    'phone' => $validated['phone'] ?? null,
                    'currency' => $validated['currency'] ?? 'PKR',
                    'timezone' => 'Asia/Karachi',
                    'is_active' => false,
                    'approval_status' => 'pending',
                    'requested_plan' => $requestedPlan,
                ]);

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

                if ($validated['activate_immediately'] ?? true) {
                    // A refusal (e.g. the restaurant cannot be priced) throws, which rolls back this whole creation.
                    $business = app(BusinessApprovalService::class)
                        ->approve((string) $business->id, ['plan_id' => $requestedPlan], (string) $request->user()?->id)->business;
                }

                return [
                    'user' => $user,
                    'business' => $business,
                ];
            });
        } catch (BusinessApprovalException $exception) {
            // Nothing was created (the transaction rolled back): no owner, business, hours, pricing, mode or subscription.
            Log::error('SuperAdmin business creation rolled back.', ['error' => $exception->errorCode]);

            return ApiResponse::error($exception->errorCode, 'The business was not created and nothing was saved. '.$exception->getMessage(), 409);
        }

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
        $owner = $business->ownerMember();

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
                    'analytics' => app(BusinessAccessPolicy::class)->featureEnabled($business, 'analytics'),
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
        return ApiResponse::success(app(BotHealthReport::class)->build((int) $request->query('hours', 24)));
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

        // 2. Gateway service check: the same address the app uses to reach the gateway (on ECS a separate service), and its real health route.
        $gatewayStatus = 'down';
        try {
            $res = Http::timeout(2)->get(rtrim((string) config('services.whatsapp_gateway.url'), '/').'/internal/health');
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
                    'name' => 'Baileys WhatsApp Gateway',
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
        $recentBusinesses = Business::with('users')->latest('created_at')
            ->take(20)
            ->get();

        foreach ($recentBusinesses as $b) {
            $activities->push([
                'id' => 'biz-'.$b->id,
                'created_at' => $b->created_at?->toIso8601String(),
                'timestamp' => $b->created_at?->diffForHumans(),
                'actorName' => $b->ownerMember()?->name ?? 'Store Owner',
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
            $search = LikeSearch::contains(strtolower($request->query('search')));
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$search]);
            });
        }

        $usersList = $query->latest()->get()->map(function ($u) {
            $biz = $u->businesses->first();
            $pivotRole = $biz?->pivot?->role;
            $memberRole = $pivotRole instanceof \BackedEnum ? $pivotRole->value : $pivotRole;

            return [
                'id' => (string) $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $biz?->phone ?? 'N/A',
                'role' => $u->isSuperAdmin() ? 'Super Admin' : match ($memberRole) {
                    'owner' => 'Owner',
                    'manager' => 'Manager',
                    default => 'Staff',
                },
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
        if ($dbPlans->isEmpty()) {
            (new PlanSeeder)->run();
            $dbPlans = Plan::where('is_active', true)->get();
        }

        $businesses = Business::with(['activeSubscription.plan', 'users'])->get();

        $plansList = $dbPlans->map(function ($p) use ($businesses) {
            $activeCount = $businesses->filter(function ($b) use ($p) {
                if ($b->activeSubscription && $b->activeSubscription->plan_id === $p->id) {
                    return true;
                }
                $metaPlan = $b->metadata['plan'] ?? 'Pro';

                return strtolower($metaPlan) === strtolower($p->name);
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
            $planName = $sub?->plan?->name ?? ($b->metadata['plan'] ?? 'Pro');
            $amount = (float) ($sub?->plan?->price_monthly ?? $sub?->amount ?? ($planName === 'Starter' ? 4999 : ($planName === 'Business' ? 24999 : 12999)));
            $orderCount = RestaurantOrder::where('business_id', $b->id)->count();
            $totalRevenue = (float) RestaurantOrder::where('business_id', $b->id)->where('status', '!=', 'cancelled')->sum('total');

            return [
                'id' => $sub?->id ?? ('sub-'.$b->id),
                'businessId' => (string) $b->id,
                'businessName' => $b->name,
                'planName' => $planName,
                'planId' => $sub?->plan_id ?? ('plan-'.strtolower($planName)),
                'billingCycle' => $sub?->billing_cycle ?? 'monthly',
                'status' => $sub?->status ?? ($b->is_active ? 'active' : 'suspended'),
                'amount' => $amount,
                'currency' => $sub?->currency ?? 'PKR',
                'nextBillingDate' => $sub?->current_period_ends_at?->format('M d, Y') ?? now()->addDays(15)->format('M d, Y'),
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
            'name' => 'sometimes|required|string',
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

        // Phase 2 hardening (spec §7.6): a known key, an explicit decision and a real reason, every time; each change is audited.
        $validated = $request->validate([
            'feature_key' => 'required|string|max:100',
            'admin_override' => 'present|nullable|boolean',
            // Setting an override needs a real reason; clearing one (back to the default) is audited with a default reason.
            'reason' => ($request->input('admin_override') === null ? 'nullable' : 'required').'|string|min:'.FeatureOverridePolicy::MIN_REASON_LENGTH.'|max:500',
        ]);
        $validated['reason'] ??= 'Override cleared';
        $key = $validated['feature_key'];

        $metadata = $business->metadata ?? [];
        $overrides = $metadata['feature_overrides'] ?? [];
        $previous = $overrides[$key] ?? null;

        // A stale key (stored before this check, no longer a feature) can be CLEARED but never written again.
        if (! FeatureOverridePolicy::allowed($key) && ! ($validated['admin_override'] === null && array_key_exists($key, $overrides))) {
            return ApiResponse::error('FEATURE_NOT_OVERRIDABLE', 'This is not a feature a restaurant override can change.', 422, ['allowed' => FeatureOverridePolicy::allowedKeys()]);
        }

        if ($validated['admin_override'] === null) {
            unset($overrides[$key]);
            $newValue = null;
        } else {
            $newValue = [
                'enabled' => (bool) $validated['admin_override'],
                'reason' => $validated['reason'],
                'updated_at' => now()->toIso8601String(),
            ];
            $overrides[$key] = $newValue;
        }

        $metadata['feature_overrides'] = $overrides;
        $business->metadata = $metadata;
        $business->save();

        // Immutable record of who changed what, when and why (old and new values).
        app(CommercialAuditService::class)->record(
            (string) $business->id, 'feature_override.'.($validated['admin_override'] === null ? 'cleared' : 'set'), $business, 'superadmin',
            (string) $request->user()?->id, $validated['reason'], $key, $previous === null ? null : (array) (is_array($previous) ? $previous : ['enabled' => (bool) $previous]), $newValue,
        );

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
            'enabled' => app(BusinessAccessPolicy::class)->featureEnabled($business, $validated['feature_key']),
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
                'supportWhatsapp' => '',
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
            'general' => 'nullable|array:platformName,supportEmail,supportWhatsapp,defaultCurrency,defaultTimezone,allowPublicSignups',
            'general.platformName' => 'nullable|string|max:100',
            'general.supportEmail' => 'nullable|email|max:150',
            'general.supportWhatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\\s()-]*$/'],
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

        $evalService = app(AiQualityEvaluationService::class);
        $result = $evalService->evaluate($businessId ? (string) $businessId : null, $days);

        return ApiResponse::success($result);
    }

    private function phaseOneDisabled(string $message): JsonResponse
    {
        return ApiResponse::error('FEATURE_DISABLED', $message, 410);
    }
}
