<?php

namespace App\Console\Commands;

use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\ConversationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Local development only. Sends one customer message to the synthetic test restaurant through the real
 * bot (Agent Kernel on Bedrock) and prints the reply, with no WhatsApp, no ngrok and no Meta webhook.
 * It uses the restaurant's built-in test conversation, so nothing is ever sent to a real phone.
 */
class LocalChatCommand extends Command
{
    protected $signature = 'local:chat {text : What the customer writes} {--cart : Also print the current cart} {--fresh-notice : Forget earlier closed-hours notices so the next one is sent again}';

    protected $description = 'Local only: send one customer message to the test restaurant and print the bot reply';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Refusing to run: APP_ENV must be "local".');

            return self::FAILURE;
        }
        $connection = DB::connection();
        $path = str_replace('\\', '/', (string) $connection->getDatabaseName());
        if ($connection->getDriverName() !== 'sqlite' || ! str_contains($path, 'local-dev')) {
            $this->error('Refusing to run: use an isolated SQLite file whose path contains "local-dev".');

            return self::FAILURE;
        }

        $business = Business::where('slug', 'local-dev-karachi-grill')->first();
        if (! $business) {
            $this->error('The test restaurant does not exist yet. Run: php artisan local:whatsapp-test-tenant');

            return self::FAILURE;
        }

        $conversation = Conversation::where('business_id', $business->id)->get()->first(fn (Conversation $c) => $c->isTest());
        if (! $conversation) {
            $this->error('The test restaurant has no test conversation. Re-create it: delete backend/storage/local-dev/local-dev.sqlite, migrate and run local:whatsapp-test-tenant again.');

            return self::FAILURE;
        }
        AgentKernelRouting::pin($conversation);

        if ($this->option('fresh-notice')) {
            $forgotten = Message::where('conversation_id', $conversation->id)->where('metadata->error_type', 'closed_hours_notice')->delete();
            $this->line("(forgot {$forgotten} earlier closed-hours notice(s))");
        }

        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation->fresh(), (string) $this->argument('text'));
        $this->line('You:  '.$inbound->content);

        try {
            (new ProcessConversationMessage($conversation->id, $inbound->id))->handle(app(ChatbotEngine::class));
        } catch (\Throwable $e) {
            $this->error('The bot failed: '.class_basename($e).': '.$e->getMessage());

            return self::FAILURE;
        }

        $replies = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->oldest('created_at')->get();
        if ($replies->isEmpty()) {
            $this->warn('Bot: (no reply. Quiet on purpose, e.g. a closed-hours notice was already sent in the last hour, or handling_mode is not "ai".)');
        }
        foreach ($replies as $reply) {
            $tag = ! empty($reply->metadata['error_type']) ? " [{$reply->metadata['error_type']}]" : '';
            $this->line("Bot{$tag}: ".$reply->content);
        }

        if ($this->option('cart')) {
            $cart = Cart::where('conversation_id', $conversation->id)->where('status', 'active')->with('items')->first();
            $this->line('Cart: '.($cart && $cart->items->isNotEmpty()
                ? $cart->items->map(fn ($i) => "{$i->quantity} x {$i->item_name_snapshot}")->implode(', ')
                : '(empty)'));
        }

        return self::SUCCESS;
    }
}
