<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Events\WhatsAppConnectionUpdated;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** DB-007: realtime events raised inside a transaction must not fire for work that is rolled back. */
class BroadcastAfterCommitTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_broadcast_event_waits_for_the_commit(): void
    {
        foreach ([MessageCreated::class, ConversationUpdated::class, WhatsAppConnectionUpdated::class] as $event) {
            $this->assertContains(ShouldDispatchAfterCommit::class, class_implements($event), $event);
        }
    }

    public function test_a_rolled_back_transaction_broadcasts_nothing_and_a_committed_one_does(): void
    {
        config(['queue.default' => 'database', 'broadcasting.default' => 'log']);
        $business = Business::create(['name' => 'B', 'slug' => 'bc-'.uniqid(), 'type' => 'restaurant']);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'C', 'phone' => '+923001110000']);
        $conv = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'status' => 'open', 'handling_mode' => 'human']);
        $make = fn () => Message::create(['business_id' => $business->id, 'conversation_id' => $conv->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'x', 'status' => 'received']);
        DB::table('jobs')->delete();

        try {
            DB::transaction(function () use ($make) {
                event(new MessageCreated($make()));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is broadcast for a rolled-back transaction');

        DB::transaction(function () use ($make) {
            event(new MessageCreated($make()));
            $this->assertSame(0, DB::table('jobs')->count(), 'nothing before the commit');
        });
        $this->assertSame(1, DB::table('jobs')->count());
    }
}
