<?php

namespace App\Services\AirQuality\Archive;

use App\Providers\AirQuality\Contracts\ParquetMeasurementReader;
use App\Providers\Archive\Contracts\ArchiveObjectStorage;
use App\Repositories\Contracts\ArchiveRepository;
use App\Repositories\Contracts\EeaIngestionRepository;
use App\Repositories\Contracts\MeasurementRepository;
use App\Services\AirQuality\Eea\EeaFileValidator;
use App\Services\AirQuality\Eea\EeaMeasurementNormalizer;
use RuntimeException;

final class RestoreArchivedEeaMeasurementsService
{
    private const BATCH_SIZE = 500;

    public function __construct(
        private readonly ArchiveRepository $archiveRepository,
        private readonly EeaIngestionRepository $ingestionRepository,
        private readonly MeasurementRepository $measurementRepository,
        private readonly ArchiveObjectStorage $objectStorage,
        private readonly ParquetMeasurementReader $parquetReader,
        private readonly EeaFileValidator $fileValidator,
        private readonly EeaMeasurementNormalizer $normalizer,
    ) {}

    public function restore(int $sourceFileId): int
    {
        $file = $this->archiveRepository->getArchivedSourceFile($sourceFileId);

        if (! $file) {
            throw new RuntimeException('The source file is not marked as archived and verified.');
        }

        $context = $this->ingestionRepository->getRestoreContextForSourceFile($sourceFileId);

        if (! $context) {
            throw new RuntimeException('Could not resolve the source file sampling point and EEA metadata.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'eea-restore-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Could not create a temporary file for the archived EEA source.');
        }

        try {
            $this->objectStorage->restoreToFile($file, $temporaryPath);

            if (! $this->fileValidator->isParquetFile($temporaryPath)) {
                throw new RuntimeException('The restored object is not a valid EEA Parquet file.');
            }

            $batch = [];
            $rowsSeen = 0;

            foreach ($this->parquetReader->readRows($temporaryPath) as $row) {
                $batch[] = $this->normalizer->normalize(
                    $row,
                    $rowsSeen,
                    $context->samplingPointId,
                    $context->expectedSamplingPoint,
                    $context->ingestionContext,
                );
                $rowsSeen++;

                if (count($batch) >= self::BATCH_SIZE) {
                    $this->measurementRepository->upsertSourceFileRows($sourceFileId, $batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->measurementRepository->upsertSourceFileRows($sourceFileId, $batch);
            }

            if ($rowsSeen !== $context->expectedRowCount) {
                throw new RuntimeException("Restored row count mismatch: expected {$context->expectedRowCount}, found {$rowsSeen}.");
            }

            $this->archiveRepository->markMeasurementsRestored($sourceFileId);

            return $rowsSeen;
        } finally {
            @unlink($temporaryPath);
        }
    }
}
