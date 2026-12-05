<?php

namespace App\DTOs\AirQuality\Comparison;

use DateTimeImmutable;

final readonly class ComparisonPeriod
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {}

    public function expectedDays(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }
}
