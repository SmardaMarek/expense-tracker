<?php

declare(strict_types=1);

namespace App\Categorization;

final readonly class CategorizationResult
{
    public function __construct(
        public int $remembered,
        public int $byAi,
        public int $remaining,
        public ?string $failure = null,
    ) {}

    public function summary(): string
    {
        return __('Categorized from earlier payments: :remembered, by AI: :ai, left for you: :remaining.', [
            'remembered' => $this->remembered,
            'ai' => $this->byAi,
            'remaining' => $this->remaining,
        ]);
    }
}
