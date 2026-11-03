<?php

namespace App\Domain\AI\Evaluation\Fixtures;

use App\Domain\AI\Evaluation\FixtureContext;
use App\Models\Business;
use App\Models\KnowledgeFaq;
use Illuminate\Support\Str;

/**
 * The informational salon plus a cancellation policy, and a second salon whose
 * services and prices must never appear. All data is synthetic.
 */
class SalonKnowledgeFixture extends SalonInformationalFixture
{
    public function key(): string
    {
        return 'salon_knowledge';
    }

    public function build(): FixtureContext
    {
        $context = parent::build();

        foreach ([
            'What is your cancellation policy?' => 'Please cancel at least 3 hours before your appointment. Late cancellations may be charged Rs 500.',
            'Do you offer home service?' => 'No. All our services are provided at the studio.',
        ] as $question => $answer) {
            KnowledgeFaq::create(['business_id' => $context->business->id, 'question' => $question, 'answer' => $answer, 'category' => 'policies', 'is_active' => true]);
        }

        $other = Business::create([
            'name' => 'Shine Beauty Lounge',
            'slug' => 'eval-shine-lounge-'.Str::lower(Str::random(8)),
            'type' => 'salon',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'phone' => '+920000000008',
            'currency' => 'PKR',
        ]);
        foreach ([
            'Do you offer keratin treatment?' => 'Yes, keratin treatment at Shine Beauty Lounge is Rs 8,000.',
            'Do you do nail extensions?' => 'Yes, gel nail extensions are Rs 4,500.',
        ] as $question => $answer) {
            KnowledgeFaq::create(['business_id' => $other->id, 'question' => $question, 'answer' => $answer, 'category' => 'services', 'is_active' => true]);
        }

        return $context;
    }
}
