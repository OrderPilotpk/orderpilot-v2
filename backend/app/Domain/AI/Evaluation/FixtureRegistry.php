<?php

namespace App\Domain\AI\Evaluation;

use App\Domain\AI\Evaluation\Contracts\EvaluationFixture;
use App\Domain\AI\Evaluation\Fixtures\RestaurantDefaultFixture;
use App\Domain\AI\Evaluation\Fixtures\RestaurantLargeMenuFixture;
use App\Domain\AI\Evaluation\Fixtures\RestaurantKnowledgeFixture;
use App\Domain\AI\Evaluation\Fixtures\RestaurantNoTakeawayFixture;
use App\Domain\AI\Evaluation\Fixtures\SalonInformationalFixture;
use App\Domain\AI\Evaluation\Fixtures\SalonKnowledgeFixture;
use InvalidArgumentException;

class FixtureRegistry
{
    /** @var array<string, class-string<EvaluationFixture>> */
    private array $fixtures = [
        'restaurant_default' => RestaurantDefaultFixture::class,
        'restaurant_large' => RestaurantLargeMenuFixture::class,
        'salon_informational' => SalonInformationalFixture::class,
        'restaurant_knowledge' => RestaurantKnowledgeFixture::class,
        'restaurant_no_takeaway' => RestaurantNoTakeawayFixture::class,
        'salon_knowledge' => SalonKnowledgeFixture::class,
    ];

    /** @param class-string<EvaluationFixture> $class */
    public function register(string $key, string $class): void
    {
        $this->fixtures[$key] = $class;
    }

    public function has(string $key): bool
    {
        return isset($this->fixtures[$key]);
    }

    public function make(string $key): EvaluationFixture
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Unknown evaluation fixture '{$key}'.");
        }

        return app($this->fixtures[$key]);
    }
}
