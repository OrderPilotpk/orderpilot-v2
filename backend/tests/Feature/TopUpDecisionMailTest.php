<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Wallet\TopUpDecisionNotifier;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Mail\TopUpDecisionMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Phase 2d: owners are told the result of a wallet top-up (received, or not accepted with the reason). */
class TopUpDecisionMailTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['commercial_notifications.email_enabled' => true]);
        $this->business = Business::create(['name' => 'Turkish Hub', 'slug' => 'turkish-hub', 'type' => 'restaurant', 'phone' => '+923001234567', 'is_active' => true]);
        $this->owner = User::factory()->create(['email_verified_at' => now(), 'email' => 'owner@example.com']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function topUp(string $status = WalletTopUp::STATUS_PENDING): WalletTopUp
    {
        $u = uniqid();

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $this->business->id, 'amount_minor' => 150_000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'REF-'.$u,
            'reference_key' => 'bank_transfer:REF'.$u, 'status' => $status, 'idempotency_key' => 'k-'.$u, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local',
            'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1, 'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u),
            'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $this->owner->id,
        ]);
    }

    public function test_a_rejected_top_up_mails_the_owner_the_reason(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $topUp = $this->topUp();

        app(WalletTopUpService::class)->reject((string) $topUp->id, 'The transfer is not in our bank statement', (string) $admin->id);

        Mail::assertQueued(TopUpDecisionMail::class, function (TopUpDecisionMail $m) {
            $html = $m->render();

            return $m->hasTo('owner@example.com') && $m->decision === 'rejected'
                && str_contains($html, 'The transfer is not in our bank statement') && str_contains($html, 'PKR 1,500')
                && str_contains($m->envelope()->subject, 'was not accepted');
        });
    }

    public function test_a_received_top_up_mail_says_so_and_never_shows_the_balance(): void
    {
        (new TopUpDecisionNotifier)->notify($this->topUp(WalletTopUp::STATUS_VERIFIED), 'verified');

        Mail::assertQueued(TopUpDecisionMail::class, function (TopUpDecisionMail $m) {
            $html = $m->render();

            return $m->decision === 'verified' && str_contains($m->envelope()->subject, 'was received') && str_contains($html, 'PKR 1,500')
                && ! str_contains(strtolower($html), 'balance');
        });
    }

    public function test_nothing_is_sent_while_the_email_channel_is_off_or_to_an_unverified_owner(): void
    {
        config(['commercial_notifications.email_enabled' => false]);
        (new TopUpDecisionNotifier)->notify($this->topUp(WalletTopUp::STATUS_VERIFIED), 'verified');
        Mail::assertNothingQueued();

        config(['commercial_notifications.email_enabled' => true]);
        $this->owner->forceFill(['email_verified_at' => null])->save();
        (new TopUpDecisionNotifier)->notify($this->topUp(WalletTopUp::STATUS_VERIFIED), 'verified');
        Mail::assertNothingQueued();
    }

    public function test_every_owner_mail_can_be_answered_at_the_support_address(): void
    {
        config(['commercial_notifications.support_email' => 'contact@orderpilot.pk']);
        $mails = [
            new TopUpDecisionMail('verified', 'K', 'PKR 500', 'R'),
            new \App\Mail\ResetPasswordMail('123456', 'K', 'k@example.com'),
            new \App\Mail\VerifyEmailMail(new User(['name' => 'K', 'email' => 'k@example.com']), 'https://x.test/v'),
            new \App\Mail\PaygNoticeMail(\App\Domain\CommercialBilling\Notifications\WalletNoticeDetector::INSUFFICIENT, ['timezone' => 'Asia/Karachi'], 'K', 'd1'),
        ];
        foreach ($mails as $mail) {
            $this->assertSame('contact@orderpilot.pk', $mail->envelope()->replyTo[0]->address, get_class($mail));
        }
    }

    public function test_an_address_brevo_told_us_to_stop_writing_to_gets_no_top_up_mail(): void
    {
        \App\Models\EmailSuppression::remember('owner@example.com', 'hard_bounce', 'mailbox does not exist');
        (new TopUpDecisionNotifier)->notify($this->topUp(WalletTopUp::STATUS_VERIFIED), 'verified');
        Mail::assertNothingQueued();
    }

    public function test_the_amount_text(): void
    {
        $this->assertSame('PKR 500', TopUpDecisionNotifier::amountText(50_000, 'PKR'));
        $this->assertSame('PKR 1,500.50', TopUpDecisionNotifier::amountText(150_050, 'PKR'));
    }
}
