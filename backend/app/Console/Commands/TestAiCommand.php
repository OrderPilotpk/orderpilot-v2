<?php

namespace App\Console\Commands;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\AiToolTokenService;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Services\N8nChatbotEngine;
use App\Models\AiRun;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

class TestAiCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'orderpilot:test-ai 
                            {conversation_id : The ID of the conversation} 
                            {--engine= : Force specific engine (native or n8n)}
                            {--text= : Optional incoming customer message text to simulate}
                            {--persist : Persist test messages in real conversation history (default: false, isolated diagnostic mode)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Diagnostic command to test Native or n8n AI engine on a real conversation without sending to WhatsApp';

    /**
     * Execute the console command.
     */
    public function handle(AiToolTokenService $tokenService): int
    {
        $conversationId = $this->argument('conversation_id');
        $customText = $this->option('text');
        $engineOption = $this->option('engine');

        $this->info("==================================================");
        $this->info(" OrderPilot AI Diagnostic Test");
        $this->info("==================================================");

        // 1. Resolve Engine
        $selectedEngine = strtolower((string) ($engineOption ?: Config::get('ai.engine', 'native')));
        if ($selectedEngine === 'native') {
            /** @var ChatbotEngine $engine */
            $engine = app(NativeChatbotEngine::class);
            $engineLabel = 'NativeChatbotEngine (Direct Gemini Function Calling)';
        } elseif ($selectedEngine === 'n8n') {
            /** @var ChatbotEngine $engine */
            $engine = app(N8nChatbotEngine::class);
            $engineLabel = 'N8nChatbotEngine (n8n Cloud Webhook)';
        } else {
            /** @var ChatbotEngine $engine */
            $engine = app(ChatbotEngine::class);
            $engineLabel = get_class($engine);
        }

        // 2. Load Conversation
        $conversation = Conversation::with(['business', 'customer'])->find($conversationId);

        if (!$conversation) {
            $this->error("Conversation with ID '{$conversationId}' not found.");
            return Command::FAILURE;
        }

        // 3. Load Business & Customer
        $business = $conversation->business;
        $customer = $conversation->customer;

        $this->line("<comment>Active Engine:</comment> {$engineLabel}");
        $this->line("<comment>Conversation ID:</comment> {$conversation->id} (handling_mode: {$conversation->handling_mode}, ai_status: {$conversation->ai_status})");
        $businessType = $business->type instanceof \App\Enums\BusinessType ? $business->type->value : (string) $business->type;
        $this->line("<comment>Business:</comment> {$business->name} (ID: {$business->id}, Type: {$businessType}, AI Enabled: " . ($business->isAiEnabled() ? 'YES' : 'NO') . ")");
        $this->line("<comment>Customer:</comment> " . ($customer ? "{$customer->name} ({$customer->phone})" : 'None'));

        $isPersist = (bool) $this->option('persist');
        $this->line("<comment>Diagnostic Isolation:</comment> " . ($isPersist ? '<comment>PERSIST (History will be saved)</comment>' : '<info>ISOLATED (History excluded from production)</info>'));

        // 4. Resolve or Create Incoming Message
        if (!empty($customText)) {
            $incomingMessage = Message::create([
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => $customText,
                'status' => 'received',
                'metadata' => ['is_diagnostic' => true],
            ]);
            $this->line("<comment>Incoming Message (New):</comment> {$incomingMessage->content} [ID: {$incomingMessage->id}]");
        } else {
            $incomingMessage = $conversation->messages()
                ->where('direction', 'inbound')
                ->latest('created_at')
                ->first();

            if (!$incomingMessage) {
                $incomingMessage = Message::create([
                    'business_id' => $business->id,
                    'conversation_id' => $conversation->id,
                    'direction' => 'inbound',
                    'sender_type' => 'customer',
                    'content' => 'Zinger h?',
                    'status' => 'received',
                    'metadata' => ['is_diagnostic' => true],
                ]);
                $this->line("<comment>Incoming Message (Created Default):</comment> {$incomingMessage->content} [ID: {$incomingMessage->id}]");
            } else {
                $this->line("<comment>Incoming Message (Latest Existing):</comment> {$incomingMessage->content} [ID: {$incomingMessage->id}]");
            }
        }

        // 5. Config Information
        if ($selectedEngine === 'n8n') {
            $token = $tokenService->generateToken($business->id, $conversation->id);
            $n8nUrl = Config::get('services.n8n.chatbot_url', 'https://ebadkhan.app.n8n.cloud/webhook/orderpilot-chat');
            $baseUrl = Config::get('app.url', 'http://localhost:8000');
            $toolBaseUrl = rtrim($baseUrl, '/') . '/api/internal/v1/ai/tools';

            $this->line("<comment>N8N Chatbot URL:</comment> {$n8nUrl}");
            $this->line("<comment>Tool Base URL:</comment> {$toolBaseUrl}");
            $this->line("<comment>Generated Tool Token:</comment> " . substr($token, 0, 20) . "..." . substr($token, -10));
        } else {
            $this->line("<comment>Native Model:</comment> " . Config::get('ai.gemini.model', 'gemini-2.0-flash'));
            $this->line("<comment>Tool Execution:</comment> Direct In-Memory (Zero HTTP Loopback)");
            $toolsList = array_keys(app(\App\Domain\AI\Tools\AiToolRegistry::class)->all());
            $this->line("<comment>Available Native Tools:</comment> [" . implode(', ', $toolsList) . "]");
        }

        $this->newLine();
        $this->info("Dispatching to {$engineLabel}...");

        // 6. Call Engine
        $startTime = microtime(true);
        $result = $engine->respond($conversation, $incomingMessage);
        $durationMs = (int) ((microtime(true) - $startTime) * 1000);

        $this->newLine();
        $this->info("------------------- Execution Result -------------------");

        // 7. Print Diagnostic Information
        $statusCode = $result['status_code'] ?? 'N/A';
        $provider = $result['provider'] ?? ($selectedEngine === 'native' ? 'Gemini' : 'n8n');
        $model = $result['model'] ?? Config::get('ai.gemini.model', 'gemini-2.0-flash');

        $this->line("<comment>Provider:</comment> {$provider}");
        $this->line("<comment>Model Used:</comment> {$model}");
        $this->line("<comment>Real HTTP Status:</comment> {$statusCode}");
        $this->line("<comment>Execution Duration:</comment> {$durationMs} ms");
        $this->line("<comment>Success:</comment> " . ($result['success'] ? '<info>YES</info>' : '<error>NO</error>'));

        if (!empty($result['error'])) {
            $this->line("<comment>Error Code / Message:</comment> <error>{$result['error']}</error>");
        }

        if (!empty($result['tool_traces'])) {
            $this->newLine();
            $this->info("--- Live Native Function Calls & Tool Results ---");
            foreach ($result['tool_traces'] as $idx => $trace) {
                $callNum = $idx + 1;
                $toolName = $trace['tool'] ?? 'Unknown';
                $argsJson = json_encode($trace['args'] ?? [], JSON_UNESCAPED_UNICODE);
                $resultJson = json_encode($trace['result'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

                $this->line("<comment>[Call #{$callNum}] FunctionCall Name:</comment> <info>{$toolName}</info>");
                $this->line("<comment>Arguments:</comment> {$argsJson}");
                $this->line("<comment>Tool Execution Result:</comment>\n{$resultJson}");
            }
        }

        $this->newLine();
        $this->info("--- Final Model Output ---");
        $this->line("<comment>Reply:</comment> " . ($result['reply'] ?? '<none>'));
        $this->line("<comment>Intent:</comment> " . ($result['intent'] ?? '<none>'));
        $this->line("<comment>Confidence:</comment> " . ($result['confidence'] ?? '<none>'));
        $this->line("<comment>Handoff Required:</comment> " . (!empty($result['handoff_required']) ? 'YES' : 'NO'));
        $this->line("<comment>Used Tools:</comment> " . json_encode($result['used_tools'] ?? []));

        // In isolated mode (!persist), cleanup the incoming test message so no test footprint remains
        if (!$isPersist && !empty($incomingMessage)) {
            $incomingMessage->delete();
        } elseif ($isPersist && $result['success'] && !empty($result['reply'])) {
            Message::create([
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'direction' => 'outbound',
                'sender_type' => 'business',
                'content' => $result['reply'],
                'status' => 'sent',
            ]);
        }

        // 8. Verify AiRun & AiToolCall recorded in DB
        $latestAiRun = AiRun::where('conversation_id', $conversation->id)
            ->latest('created_at')
            ->first();

        if ($latestAiRun) {
            $this->newLine();
            $this->info("--- Database Audit (AiRun & AiToolCall) ---");
            $this->line("<comment>AiRun ID:</comment> {$latestAiRun->id}");
            $this->line("<comment>Status:</comment> {$latestAiRun->status}");
            $this->line("<comment>Request ID:</comment> {$latestAiRun->request_id}");
            $this->line("<comment>Latency:</comment> {$latestAiRun->latency_ms} ms");
            $this->line("<comment>Used Tools in DB:</comment> " . json_encode($latestAiRun->used_tools));
            $this->line("<comment>Error in DB:</comment> " . ($latestAiRun->error_message ?? '<none>'));

            $toolCalls = \App\Models\AiToolCall::where('ai_run_id', $latestAiRun->id)->get();
            foreach ($toolCalls as $tc) {
                $this->line("<comment>AiToolCall Row:</comment> ID {$tc->id} | Tool: {$tc->tool_name} | Status: {$tc->status}");
            }
        }

        $this->info("==================================================");

        return $result['success'] ? Command::SUCCESS : Command::FAILURE;
    }
}
