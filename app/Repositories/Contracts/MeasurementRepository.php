<?php

namespace App\Repositories\Contracts;

use App\DTOs\AirQuality\Eea\MeasurementRecord;
use App\DTOs\AirQuality\StationDailyValue;
use DateTimeImmutable;

interface MeasurementRepository
{
    /** @param list<MeasurementRecord> $records */
    public function upsertSourceFileRows(int $sourceFileId, array $records): void;

    /** @return list<StationDailyValue> */
    public function getE1aStationDailyValues(DateTimeImmutable $from, DateTimeImmutable $to): array;
}
