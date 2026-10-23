<?php

namespace App\Domain\AI\Evaluation\Contracts;

use App\Domain\AI\Evaluation\FixtureContext;

/**
 * Builds an isolated tenant for one business category. A new category is added
 * by implementing this interface and registering it in FixtureRegistry; the
 * runner, driver and scorer stay unchanged.
 */
interface EvaluationFixture
{
    public function key(): string;

    public function category(): string;

    public function build(): FixtureContext;
}
