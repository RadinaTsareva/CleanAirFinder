<?php

namespace App\Services\AirQuality\Eea;

use App\DTOs\AirQuality\Eea\IngestionContext;
use App\DTOs\AirQuality\Eea\MeasurementRecord;
use DateTimeInterface;
use Stringable;

final class EeaMeasurementNormalizer
{
    private const VALIDITY_ACCEPTED = 1;

    private const VERIFICATION_ACCEPTED = 1;

    public function normalize(
        array $row,
        int $sourceRowIndex,
        int $samplingPointId,
        string $expectedSamplingPoint,
        IngestionContext $context,
    ): MeasurementRecord {
        $sourceSamplingPoint = $this->valueAsString($row['Samplingpoint'] ?? null);
        $sourcePollutantCode = $this->valueAsString($row['Pollutant'] ?? null);
        $sourceStart = $this->valueAsString($row['Start'] ?? null);
        $sourceEnd = $this->valueAsString($row['End'] ?? null);
        $sourceValue = $this->valueAsString($row['Value'] ?? null);
        $sourceUnit = $this->valueAsString($row['Unit'] ?? null);
        $aggregationType = $this->valueAsString($row['AggType'] ?? null);
        $validity = $this->integerValue($row['Validity'] ?? null);
        $verification = $this->integerValue($row['Verification'] ?? null);
        $resultTime = $this->valueAsString($row['ResultTime'] ?? null);
        $dataCapture = $this->valueAsString($row['DataCapture'] ?? null);
        $measurementValue = is_numeric($sourceValue) ? $sourceValue : null;
        $startAt = $this->timestampValue($row['Start'] ?? null);
        $endAt = $this->timestampValue($row['End'] ?? null);
        $measurementDate = $startAt === null ? null : substr($startAt, 0, 10);
        $samplingPointMatches = $this->samplingPointMatches($sourceSamplingPoint, $expectedSamplingPoint);
        $expectedAggregation = $context->datasetCode === 'e1a' ? 'day' : 'hour';

        $qualityEligible = $validity === self::VALIDITY_ACCEPTED
            && $verification === self::VERIFICATION_ACCEPTED
            && $sourcePollutantCode === $context->externalPollutantCode
            && $sourceUnit === $context->preferredUnit
            && $aggregationType === $expectedAggregation
            && $measurementValue !== null
            && $startAt !== null
            && $endAt !== null
            && $samplingPointMatches;

        $payload = [];

        foreach ($row as $key => $value) {
            $payload[$key] = $this->valueAsString($value);
        }

        return new MeasurementRecord(
            sourceRowIndex: $sourceRowIndex,
            samplingPointId: $samplingPointMatches ? $samplingPointId : null,
            pollutantId: $context->pollutantId,
            sourceSamplingPoint: $sourceSamplingPoint,
            sourcePollutantCode: $sourcePollutantCode,
            sourceRecordId: $this->valueAsString($row['FkObservationLog'] ?? null),
            sourceStart: $sourceStart,
            sourceEnd: $sourceEnd,
            startAt: $startAt,
            endAt: $endAt,
            measurementDate: $measurementDate,
            measurementValue: $measurementValue,
            sourceValue: $sourceValue,
            sourceUnit: $sourceUnit,
            aggregationType: $aggregationType,
            validity: $validity,
            verification: $verification,
            resultTime: $this->timestampValue($row['ResultTime'] ?? null),
            dataCapture: $dataCapture,
            qualityEligible: $qualityEligible,
            rawPayload: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function valueAsString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            // EEA INT96 values are kept as source wall-clock values; no zone conversion is applied.
            return $value->format('Y-m-d H:i:s.u');
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function timestampValue(mixed $value): ?string
    {
        $string = $this->valueAsString($value);

        if ($string === null || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?$/', $string)) {
            return null;
        }

        return $string;
    }

    private function integerValue(mixed $value): ?int
    {
        $string = $this->valueAsString($value);

        return $string !== null && preg_match('/^-?\d+$/', $string) ? (int) $string : null;
    }

    private function samplingPointMatches(?string $sourceSamplingPoint, string $expectedSamplingPoint): bool
    {
        if ($sourceSamplingPoint === null) {
            return false;
        }

        $sourcePoint = strtoupper(substr($sourceSamplingPoint, strrpos($sourceSamplingPoint, '/') !== false
            ? strrpos($sourceSamplingPoint, '/') + 1
            : 0));

        return $sourcePoint === strtoupper($expectedSamplingPoint);
    }
}
