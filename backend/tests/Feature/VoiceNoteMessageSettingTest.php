<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VoiceNoteMessageSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_owner_can_set_read_and_clear_the_voice_note_message(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Voice Cafe', 'slug' => 'voice-'.uniqid(), 'type' => 'restaurant']);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $token = $user->createToken('t')->plainTextToken;
        $api = fn () => $this->withHeader('Authorization', "Bearer {$token}")->withHeader('X-Business-Id', $business->id);

        $this->assertNull($api()->getJson('/api/v1/workspace')->json('data.voice_note_message'));

        $api()->patchJson('/api/v1/workspace', ['voice_note_message' => '  Please type your order.  '])->assertOk();
        $this->assertSame('Please type your order.', $api()->getJson('/api/v1/workspace')->json('data.voice_note_message'));

        $api()->patchJson('/api/v1/workspace', ['voice_note_message' => ''])->assertOk();
        $this->assertNull($api()->getJson('/api/v1/workspace')->json('data.voice_note_message'));

        $api()->patchJson('/api/v1/workspace', ['voice_note_message' => str_repeat('x', 501)])->assertStatus(422);
    }
}
