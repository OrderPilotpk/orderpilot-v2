<?php

namespace Tests\Feature\MonthlyPhase6\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\MonthlyPhase3\Notifications\NoticeFixtures;
use Tests\TestCase;

class NoticeLanguageApiTest extends TestCase
{
    use NoticeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function as($user, $business)
    {
        return $this->actingAs($user)->withHeaders(['X-Business-Id' => $business->id]);
    }

    public function test_the_owner_chooses_the_language_and_the_manager_can_only_read_it(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->makeMember($business, 'owner');
        $manager = $this->makeMember($business, 'manager');
        $url = '/api/v1/billing/subscription/notice-language';

        $this->as($manager, $business)->getJson($url)->assertOk()->assertJsonPath('data.language', 'en')->assertJsonPath('data.available', ['en', 'ur']);
        $this->as($owner, $business)->putJson($url, ['language' => 'ur'])->assertOk()->assertJsonPath('data.language', 'ur');
        $this->as($manager, $business)->getJson($url)->assertOk()->assertJsonPath('data.language', 'ur');
        $this->as($manager, $business)->putJson($url, ['language' => 'en'])->assertStatus(403);
        $this->as($owner, $business)->putJson($url, ['language' => 'fr'])->assertStatus(422);
        $this->assertSame('ur', SubscriptionNoticeLocale::forBusiness($business->fresh()));
    }

    public function test_another_restaurants_choice_is_untouched_and_a_stranger_is_refused(): void
    {
        $a = $this->makeBusiness();
        $b = $this->makeBusiness();
        $ownerA = $this->makeMember($a, 'owner');
        $ownerB = $this->makeMember($b, 'owner');
        $url = '/api/v1/billing/subscription/notice-language';

        $this->as($ownerA, $a)->putJson($url, ['language' => 'ur'])->assertOk();
        $this->as($ownerB, $b)->getJson($url)->assertOk()->assertJsonPath('data.language', 'en');
        $this->as($ownerA, $b)->getJson($url)->assertStatus(403);
        $this->as($ownerA, $b)->putJson($url, ['language' => 'ur'])->assertStatus(403);
        $this->assertSame('en', SubscriptionNoticeLocale::forBusiness($b->fresh()));
    }
}
