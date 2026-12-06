<?php

namespace Tests\Feature\Notifications;

use App\Mail\ResetPasswordMail;
use App\Mail\SecurityNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Security e-mails: password changed (to that person) and WhatsApp disconnected from the dashboard (to the owners). Required mails, off by default. */
class SecurityNoticesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['commercial_notifications.email_enabled' => true, 'commercial_notifications.security.enabled' => true]);
    }

    private function changePassword(User $user): void
    {
        $this->app['auth']->forgetGuards();   // a second request in one test must not reuse the first person
        $this->withToken($user->createToken('test')->plainTextToken)->patchJson('/api/v1/auth/me', ['current_password' => 'OldPassword123!', 'new_password' => 'NewPassword456!'])->assertOk();
    }

    private function person(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['password' => Hash::make('OldPassword123!'), 'email_verified_at' => now(), 'name' => 'Sam Khan']);
    }

    public function test_it_is_off_by_default(): void
    {
        config(['commercial_notifications.security.enabled' => false]);

        $this->changePassword($this->person());

        Mail::assertNothingQueued();
    }

    public function test_changing_the_password_tells_that_person(): void
    {
        $user = $this->person();

        $this->changePassword($user);

        Mail::assertQueued(SecurityNoticeMail::class, function (SecurityNoticeMail $mail) use ($user) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo($user->email));
            $this->assertSame('Your OrderPilot password was changed', $mail->envelope()->subject);
            $this->assertStringContainsString('<strong style="color: #18181b;">Sam Khan</strong>', $html);
            $this->assertMatchesRegularExpression('#<a href="[^"]+/forgot-password"[^>]*>Reset my password</a>#', $html);
            $this->assertStringContainsString('cannot be switched off', $html);
            $this->assertStringNotContainsString('Unsubscribe', $html);

            return true;
        });
        Mail::assertQueued(SecurityNoticeMail::class, 1);
    }

    public function test_a_failed_password_change_sends_nothing(): void
    {
        $user = $this->person();

        $token = $user->createToken('test')->plainTextToken;
        $this->withToken($token)->patchJson('/api/v1/auth/me', ['current_password' => 'WrongPassword1!', 'new_password' => 'NewPassword456!'])->assertStatus(422);
        $this->withToken($token)->patchJson('/api/v1/auth/me', ['name' => 'New Name'])->assertOk();

        Mail::assertNothingQueued();
    }

    public function test_resetting_a_forgotten_password_tells_that_person_too(): void
    {
        $user = $this->person(['email' => 'tariq@example.com']);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'tariq@example.com'])->assertOk();
        $code = null;
        Mail::assertQueued(ResetPasswordMail::class, function ($mail) use (&$code) {
            $code = $mail->resetCode;

            return true;
        });

        $this->postJson('/api/v1/auth/reset-password', ['email' => 'tariq@example.com', 'token' => $code, 'password' => 'NewSecurePassword123!'])->assertOk();

        Mail::assertQueued(SecurityNoticeMail::class, fn (SecurityNoticeMail $mail) => $mail->hasTo('tariq@example.com') && $mail->kind === SecurityNoticeMail::PASSWORD_CHANGED);
    }

    public function test_an_unverified_or_suppressed_address_gets_nothing(): void
    {
        $this->changePassword($this->person(['email_verified_at' => null]));
        $suppressed = $this->person(['email' => 'bounced@example.com']);
        EmailSuppression::remember('bounced@example.com', 'hard_bounce', null);

        $this->changePassword($suppressed);

        Mail::assertNothingQueued();
    }

    public function test_disconnecting_whatsapp_tells_every_owner_who_did_it_and_never_a_staff_member(): void
    {
        $business = Business::create(['name' => 'Burger Hub', 'slug' => 'burger-hub', 'type' => 'restaurant', 'phone' => '+923001234567', 'is_active' => true, 'approval_status' => 'approved', 'timezone' => 'Asia/Karachi']);
        $actor = $this->person(['name' => 'Ali Raza', 'email' => 'ali@example.com']);
        $other = $this->person(['name' => 'Sara Raza', 'email' => 'sara@example.com']);
        $staff = $this->person(['email' => 'staff@example.com']);
        foreach ([[$actor, 'owner'], [$other, 'owner'], [$staff, 'operator']] as [$u, $role]) {
            BusinessMember::create(['business_id' => $business->id, 'user_id' => $u->id, 'role' => $role, 'is_active' => true]);
        }

        $this->actingAs($actor)->withHeaders(['X-Business-Id' => $business->id])->deleteJson('/api/v1/whatsapp/connection')->assertOk();

        Mail::assertQueued(SecurityNoticeMail::class, 2);
        Mail::assertQueued(SecurityNoticeMail::class, function (SecurityNoticeMail $mail) {
            if (! $mail->hasTo('sara@example.com')) {
                return false;
            }
            $html = $mail->render();
            $this->assertSame('Burger Hub: WhatsApp was disconnected', $mail->envelope()->subject);
            $this->assertStringContainsString('<strong style="color: #18181b;">Ali Raza</strong> disconnected the WhatsApp number of <strong style="color: #18181b;">Burger Hub</strong>', $html);
            $this->assertStringContainsString('/settings', $html);

            return true;
        });
        Mail::assertNotQueued(SecurityNoticeMail::class, fn (SecurityNoticeMail $mail) => $mail->hasTo('staff@example.com'));
    }
}
