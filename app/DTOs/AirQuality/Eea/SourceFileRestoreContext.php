<?php

namespace App\DTOs\AirQuality\Eea;

final readonly class SourceFileRestoreContext
{
    public function __construct(
        public IngestionContext $ingestionContext,
        public int $samplingPointId,
        public string $expectedSamplingPoint,
        public int $expectedRowCount,
    ) {}
}
