<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Services\ConversationService;
use Illuminate\Console\Command;

/**
 * Gives a chat back to the assistant when the restaurant team took it over and then said nothing for a while. While a chat is in
 * human mode the assistant stays silent, so a team that forgets to hand it back would leave the customer unanswered for hours.
 *
 * A chat the assistant handed over that nobody has opened yet (needs_attention) is NOT touched: it keeps waiting for a person.
 * Idempotent: a chat given back leaves human mode and is not picked up again. --dry-run only counts.
 */
class ReturnIdleConversationTakeoversCommand extends Command
{
    public const DEFAULT_MINUTES = 30;

    protected $signature = 'conversations:return-idle-takeovers {--minutes=30 : Minutes without a team reply after which the chat goes back to the assistant} {--dry-run : Count what would be given back, change nothing}';

    protected $description = 'Give chats the team took over and then left quiet back to the assistant';

    public function handle(ConversationService $conversations): int
    {
        $minutes = max(5, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);

        // A chat taken over before the timestamp existed has none: its last change stands in for it.
        $query = Conversation::withoutGlobalScopes()
            ->where('handling_mode', 'human')
            ->where(function ($q) {
                $q->whereNull('ai_status')->orWhere('ai_status', '!=', 'needs_attention');
            })
            ->whereRaw('COALESCE(human_last_activity_at, updated_at) <= ?', [$cutoff]);

        if ($this->option('dry-run')) {
            $this->info("Would give back {$query->count()} chat(s) quiet since before {$cutoff->toIso8601String()} ({$minutes} minutes).");

            return self::SUCCESS;
        }

        $given = 0;
        $query->orderBy('id')->chunkById(100, function ($chats) use ($conversations, $minutes, &$given) {
            foreach ($chats as $chat) {
                try {
                    $conversations->returnIdleTakeoverToAi($chat, $minutes);
                    $given++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });

        $this->info("Gave {$given} quiet chat(s) back to the assistant.");

        return self::SUCCESS;
    }
}
