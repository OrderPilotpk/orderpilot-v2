<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The sign-up checks each step: an email or WhatsApp number already registered is said on its own step, with the same rules and words
 * as the sign-up, instead of on the last step.
 */
class SignupAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function check(array $body)
    {
        return $this->postJson('/api/v1/auth/signup/availability', $body);
    }

    public function test_a_registered_email_is_refused_in_any_case_and_a_new_one_is_free(): void
    {
        User::factory()->create(['email' => 'owner@burgerhouse.pk']);

        $this->check(['email' => 'Owner@BurgerHouse.pk '])->assertOk()
            ->assertJsonPath('data.email.available', false)
            ->assertJsonPath('data.email.message', 'This email address is already registered. Please log in or use another email.');
        $this->check(['email' => 'new@burgerhouse.pk'])->assertOk()->assertJsonPath('data.email.available', true);
    }

    public function test_a_registered_whatsapp_number_is_refused_in_any_written_form(): void
    {
        User::factory()->create(['phone' => '+923001234567']);

        foreach (['03001234567', '3001234567', '+92 300 1234567', '923001234567'] as $written) {
            $this->check(['phone' => $written])->assertOk()->assertJsonPath('data.phone.available', false);
        }
        $this->check(['phone' => '03119876543'])->assertOk()->assertJsonPath('data.phone.available', true);
        $this->check(['phone' => '12345'])->assertOk()->assertJsonPath('data.phone.available', false);
    }

    public function test_only_the_asked_field_is_answered_and_nothing_else_is_returned(): void
    {
        User::factory()->create(['email' => 'owner@burgerhouse.pk', 'phone' => '+923001234567']);

        $data = $this->check(['email' => 'owner@burgerhouse.pk'])->json('data');
        $this->assertSame(['email'], array_keys($data));
        $this->assertSame(['available', 'message'], array_keys($data['email']), 'never who owns it');
    }

    public function test_a_malformed_email_is_a_validation_error(): void
    {
        $this->check(['email' => 'not-an-email'])->assertStatus(422);
    }

    public function test_it_has_its_own_limit_per_address(): void
    {
        RateLimiter::clear('post-signup-availability');
        for ($i = 0; $i < 10; $i++) {
            $this->check(['email' => "a{$i}@x.pk"])->assertOk();
        }
        $this->check(['email' => 'b@x.pk'])->assertStatus(429);
    }
}
