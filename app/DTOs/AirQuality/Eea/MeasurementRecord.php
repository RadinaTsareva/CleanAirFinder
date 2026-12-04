<?php

namespace App\DTOs\AirQuality\Eea;

final readonly class MeasurementRecord
{
    public function __construct(
        public int $sourceRowIndex,
        public ?int $samplingPointId,
        public int $pollutantId,
        public ?string $sourceSamplingPoint,
        public ?string $sourcePollutantCode,
        public ?string $sourceRecordId,
        public ?string $sourceStart,
        public ?string $sourceEnd,
        public ?string $startAt,
        public ?string $endAt,
        public ?string $measurementDate,
        public ?string $measurementValue,
        public ?string $sourceValue,
        public ?string $sourceUnit,
        public ?string $aggregationType,
        public ?int $validity,
        public ?int $verification,
        public ?string $resultTime,
        public ?string $dataCapture,
        public bool $qualityEligible,
        public string $rawPayload,
    ) {}

    /** @return array<string, int|string|bool|null> */
    public function toDatabaseRow(int $sourceFileId): array
    {
        return [
            'source_file_id' => $sourceFileId,
            'sampling_point_id' => $this->samplingPointId,
            'pollutant_id' => $this->pollutantId,
            'source_sampling_point' => $this->sourceSamplingPoint,
            'source_pollutant_code' => $this->sourcePollutantCode,
            'source_record_id' => $this->sourceRecordId,
            'source_row_index' => $this->sourceRowIndex,
            'source_start' => $this->sourceStart,
            'source_end' => $this->sourceEnd,
            'start_at' => $this->startAt,
            'end_at' => $this->endAt,
            'measurement_date' => $this->measurementDate,
            'measurement_value' => $this->measurementValue,
            'source_value' => $this->sourceValue,
            'source_unit' => $this->sourceUnit,
            'aggregation_type' => $this->aggregationType,
            'validity' => $this->validity,
            'verification' => $this->verification,
            'quality_eligible' => $this->qualityEligible,
            'result_time' => $this->resultTime,
            'data_capture' => $this->dataCapture,
            'raw_payload' => $this->rawPayload,
        ];
    }
}
