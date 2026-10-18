<?php

namespace App\Domain\Chatbot\Services;

use App\Jobs\ProcessConversationMessage;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ConversationTurnClaimManager
{
    public const TURN_LEASE_SECONDS = 300;
    public const MAX_DEFER_COUNT = 5;

    /**
     * Claim only the next durable inbound turn. Legacy messages without a
     * sequence retain their previous behavior until the history migration path
     * can safely classify them.
     *
     * @return array{state: string, sequence?: int, token?: string, expected_sequence?: int}|null
     */
    public function claimInboundTurn(Conversation $conversation, Message $message, int $deferCount = 0): ?array
    {
        if ($message->direction !== 'inbound' || $message->turn_sequence === null) {
            return null;
        }

        return DB::transaction(function () use ($conversation, $message, $deferCount): array {
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $sequence = (int) $message->turn_sequence;
            $lastProcessed = (int) $locked->last_processed_inbound_sequence;

            if ($sequence <= $lastProcessed) {
                return ['state' => 'already_processed'];
            }

            if ($sequence !== $lastProcessed + 1) {
                $expectedSequence = $lastProcessed + 1;

                if ($deferCount >= self::MAX_DEFER_COUNT) {
                    Log::warning("ProcessConversationMessage: stalled sequence detected after {$deferCount} deferrals. Skipping sequence {$expectedSequence} to unblock turn {$sequence} for conversation {$conversation->id}.", [
                        'conversation_id' => $conversation->id,
                        'stalled_sequence' => $expectedSequence,
                        'current_sequence' => $sequence,
                    ]);

                    $stalledTurns = $locked->metadata['stalled_turns'] ?? [];
                    $stalledTurns[] = [
                        'sequence' => $expectedSequence,
                        'skipped_at' => now()->toIso8601String(),
                        'reason' => 'max_deferrals_exceeded',
                        'unblocked_by_sequence' => $sequence,
                    ];
                    $locked->metadata = array_merge($locked->metadata ?? [], ['stalled_turns' => $stalledTurns]);
                    $locked->last_processed_inbound_sequence = $expectedSequence;
                    $locked->processing_inbound_sequence = null;
                    $locked->inbound_turn_claim_token = null;
                    $locked->inbound_turn_lease_until = null;
                    $locked->save();

                    if ($sequence === $expectedSequence + 1) {
                        $token = (string) Str::uuid();
                        $locked->update([
                            'processing_inbound_sequence' => $sequence,
                            'inbound_turn_claim_token' => $token,
                            'inbound_turn_lease_until' => now()->addSeconds(self::TURN_LEASE_SECONDS),
                        ]);

                        return ['state' => 'claimed', 'sequence' => $sequence, 'token' => $token];
                    }

                    return ['state' => 'defer', 'expected_sequence' => $expectedSequence + 1];
                }

                return ['state' => 'defer', 'expected_sequence' => $expectedSequence];
            }

            if ($locked->processing_inbound_sequence === $sequence && $locked->inbound_turn_lease_until?->isFuture()) {
                return ['state' => 'defer'];
            }

            $token = (string) Str::uuid();
            $locked->update([
                'processing_inbound_sequence' => $sequence,
                'inbound_turn_claim_token' => $token,
                'inbound_turn_lease_until' => now()->addSeconds(self::TURN_LEASE_SECONDS),
            ]);

            return ['state' => 'claimed', 'sequence' => $sequence, 'token' => $token];
        });
    }

    /**
     * Mark a claimed turn as completed and advance the last processed sequence.
     *
     * @param array{state: string, sequence?: int, token?: string}|null $claim
     */
    public function completeInboundTurnClaim(string $conversationId, ?array $claim): void
    {
        if (($claim['state'] ?? null) !== 'claimed') {
            return;
        }

        Conversation::query()
            ->whereKey($conversationId)
            ->where('processing_inbound_sequence', $claim['sequence'])
            ->where('inbound_turn_claim_token', $claim['token'])
            ->update([
                'last_processed_inbound_sequence' => $claim['sequence'],
                'processing_inbound_sequence' => null,
                'inbound_turn_claim_token' => null,
                'inbound_turn_lease_until' => null,
            ]);
    }

    /**
     * Release an in-progress turn claim on early abort or transient failure.
     *
     * @param array{state: string, sequence?: int, token?: string}|null $claim
     */
    public function releaseInboundTurnClaim(string $conversationId, ?array $claim): void
    {
        if (($claim['state'] ?? null) !== 'claimed') {
            return;
        }

        Conversation::query()
            ->whereKey($conversationId)
            ->where('processing_inbound_sequence', $claim['sequence'])
            ->where('inbound_turn_claim_token', $claim['token'])
            ->update([
                'processing_inbound_sequence' => null,
                'inbound_turn_claim_token' => null,
                'inbound_turn_lease_until' => null,
            ]);
    }

    /**
     * Handle permanent job failure by releasing lease and advancing sequence to unblock pipeline.
     */
    public function failInboundTurnClaim(string $conversationId, string $messageId, ?\Throwable $exception = null): void
    {
        Log::error("ProcessConversationMessage permanently failed for message {$messageId} in conversation {$conversationId}", [
            'exception' => $exception?->getMessage(),
        ]);

        try {
            DB::transaction(function () use ($conversationId, $messageId, $exception) {
                $conversation = Conversation::whereKey($conversationId)->lockForUpdate()->first();
                $message = Message::find($messageId);
                if ($conversation && $message && $message->turn_sequence !== null) {
                    $seq = (int) $message->turn_sequence;
                    if ($seq > (int) $conversation->last_processed_inbound_sequence) {
                        $failedTurns = $conversation->metadata['failed_turns'] ?? [];
                        $failedTurns[] = [
                            'sequence' => $seq,
                            'message_id' => $message->id,
                            'failed_at' => now()->toIso8601String(),
                            'error' => $exception?->getMessage(),
                        ];
                        $conversation->metadata = array_merge($conversation->metadata ?? [], ['failed_turns' => $failedTurns]);
                        $conversation->last_processed_inbound_sequence = $seq;
                        $conversation->processing_inbound_sequence = null;
                        $conversation->inbound_turn_claim_token = null;
                        $conversation->inbound_turn_lease_until = null;
                        $conversation->save();
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error('Failed to cleanup stalled turn state in ProcessConversationMessage::failed: ' . $e->getMessage());
        }
    }

    /**
     * Re-dispatch out-of-order turn with delay and requeue any missing earlier turns.
     */
    public function deferTurn(string $conversationId, string $messageId, int $deferCount, ?int $expectedSequence = null): void
    {
        if ($expectedSequence !== null) {
            $currentSequence = Message::query()->whereKey($messageId)->value('turn_sequence');
            if ($currentSequence !== null && $expectedSequence < (int) $currentSequence) {
                $missingMessageId = Message::query()
                    ->where('conversation_id', $conversationId)
                    ->where('direction', 'inbound')
                    ->where('turn_sequence', $expectedSequence)
                    ->value('id');

                if ($missingMessageId !== null) {
                    ProcessConversationMessage::dispatch($conversationId, (string) $missingMessageId);
                }
            }
        }

        ProcessConversationMessage::dispatch($conversationId, $messageId, $deferCount + 1)
            ->delay(now()->addSeconds(5));
    }

    /**
     * Determine if non-sequenced turn has been superseded by a newer message.
     */
    public function isStaleTurn(Conversation $conversation, Message $message): bool
    {
        if ($message->turn_sequence !== null) {
            return (int) Conversation::query()
                ->whereKey($conversation->id)
                ->value('last_processed_inbound_sequence') >= (int) $message->turn_sequence;
        }

        return Message::where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->where('id', '!=', $message->id)
            ->where(function ($q) use ($message) {
                $q->where('created_at', '>', $message->created_at)
                    ->orWhere(function ($q2) use ($message) {
                        $q2->where('created_at', '=', $message->created_at)
                            ->where('id', '>', $message->id);
                    });
            })
            ->exists();
    }
}
