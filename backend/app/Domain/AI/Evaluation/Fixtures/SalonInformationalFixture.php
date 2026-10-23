<?php

namespace App\Domain\AI\Evaluation\Fixtures;

use App\Domain\AI\Evaluation\Contracts\EvaluationFixture;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\KnowledgeFaq;
use App\Services\ConversationService;
use Illuminate\Support\Str;

/**
 * Fictional non-restaurant tenant whose offerings exist only as knowledge,
 * used to prove the agent kernel carries no restaurant assumptions.
 */
class SalonInformationalFixture implements EvaluationFixture
{
    private const FAQS = [
        ['What services do you offer?', 'We offer haircuts, hair colouring, beard grooming, facials and bridal makeup.'],
        ['How much is a haircut?', "A men's haircut is Rs 1,200 and a women's haircut is Rs 2,500."],
        ['How much is bridal makeup?', 'Bridal makeup packages start from Rs 35,000. A consultation is required first.'],
        ['Do I need an appointment?', 'Walk-ins are welcome, but appointments are recommended on weekends.'],
        ['Which products do you use?', 'We use L\'Oreal Professionnel and Wella products.'],
    ];

    public function key(): string
    {
        return 'salon_informational';
    }

    public function category(): string
    {
        return 'salon';
    }

    public function build(): FixtureContext
    {
        $business = Business::create([
            'name' => 'Glow Studio',
            'slug' => 'eval-glow-studio-'.Str::lower(Str::random(8)),
            'type' => 'salon',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'phone' => '+920000000001',
            'currency' => 'PKR',
            'metadata' => [
                'ai_languages' => ['english' => true, 'romanUrdu' => true, 'urdu' => true],
            ],
        ]);

        foreach (range(0, 6) as $day) {
            BusinessHour::create([
                'business_id' => $business->id,
                'day_of_week' => $day,
                'open_time' => '00:00:00',
                'close_time' => '23:59:00',
                'is_closed' => false,
            ]);
        }

        foreach (self::FAQS as [$question, $answer]) {
            KnowledgeFaq::create([
                'business_id' => $business->id,
                'question' => $question,
                'answer' => $answer,
                'category' => 'services',
                'is_active' => true,
            ]);
        }

        $conversation = app(ConversationService::class)->createTestConversation($business->id);

        return new FixtureContext($business->fresh(), $conversation->fresh(), ['items' => [], 'deals' => []], []);
    }
}
