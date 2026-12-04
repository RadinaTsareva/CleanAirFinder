<?php

namespace App\Repositories\Contracts;

use App\DTOs\AirQuality\Eea\MeasurementRecord;

interface MeasurementRepository
{
    /** @param list<MeasurementRecord> $records */
    public function upsertSourceFileRows(int $sourceFileId, array $records): void;
}
