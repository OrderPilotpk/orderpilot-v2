<?php

namespace App\Domain\Agent\Integration;

use App\Domain\Agent\ConversationLanguage;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * Cost guards for the managed bot, applied before any model call:
 * - a cap on how much of one customer message the model reads,
 * - a per-conversation message rate limit,
 * - an optional per-business daily budget of bot turns (off unless configured).
 */
class AgentUsageLimits
{
    public const NOTICE_RATE = 'rate_limited';

    public const NOTICE_BUDGET = 'daily_budget_reached';

    /** Longest customer text the model reads, in characters. */
    public function maxInboundChars(): int
    {
        return max(200, (int) Config::get('agent.limits.max_inbound_chars', 2000));
    }

    public function cap(string $text): string
    {
        $max = $this->maxInboundChars();

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)) : $text;
    }

    /** True when this conversation received more customer messages than allowed in the window. */
    public function conversationRateExceeded(Conversation $conversation, Message $inbound): bool
    {
        $limit = (int) Config::get('agent.limits.conversation_messages', 20);
        $window = max(1, (int) Config::get('agent.limits.conversation_window_minutes', 10));
        if ($limit <= 0) {
            return false;
        }

        $count = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->where('created_at', '>', $inbound->created_at->copy()->subMinutes($window))
            ->where('created_at', '<=', $inbound->created_at)
            ->count();

        return $count > $limit;
    }

    /** True when the business already used its configured number of bot turns today (business time zone). */
    public function businessBudgetReached(Business $business): bool
    {
        $budget = (int) Config::get('agent.limits.business_daily_turns', 0);
        if ($budget <= 0) {
            return false;
        }

        $zone = $business->timezone ?: 'Asia/Karachi';
        try {
            $startOfDay = Carbon::now($zone)->startOfDay()->utc();
        } catch (\Throwable) {
            $startOfDay = Carbon::now('Asia/Karachi')->startOfDay()->utc();
        }

        return AiRun::where('business_id', $business->id)->where('created_at', '>=', $startOfDay)->count() >= $budget;
    }

    /** Whether a notice of this kind was already sent to the conversation within the last window. */
    public function noticeAlreadySent(Conversation $conversation, string $type, int $minutes): bool
    {
        return Message::where('conversation_id', $conversation->id)
            ->where('sender_type', 'ai')
            ->where('metadata->error_type', $type)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    public function noticeText(Conversation $conversation, string $type, ?string $ownerMessage = null): string
    {
        if ($type === self::NOTICE_BUDGET && filled(trim((string) $ownerMessage))) {
            return trim((string) $ownerMessage);
        }

        $language = (string) ConversationLanguage::storedFor($conversation);

        return match ($type) {
            self::NOTICE_RATE => match ($language) {
                'english' => 'You are sending messages very quickly. Please wait a few minutes and we will reply.',
                'urdu' => 'آپ بہت تیزی سے پیغامات بھیج رہے ہیں۔ براہ کرم چند منٹ انتظار کریں۔',
                default => 'Aap bohat tezi se messages bhej rahe hain. Meharbani karke kuch minute intezar karein, phir hum jawab denge.',
            },
            default => match ($language) {
                'english' => 'Our automated assistant is not available right now. Our team will get back to you shortly.',
                'urdu' => 'ہمارا خودکار اسسٹنٹ اس وقت دستیاب نہیں۔ ہماری ٹیم جلد آپ سے رابطہ کرے گی۔',
                default => 'Hamara automated assistant abhi available nahi hai. Hamari team jald aap se rabta karegi.',
            },
        };
    }
}
