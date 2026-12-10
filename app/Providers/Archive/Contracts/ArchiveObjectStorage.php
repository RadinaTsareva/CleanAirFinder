<?php

namespace App\Providers\Archive\Contracts;

use App\DTOs\AirQuality\Archive\ArchivableSourceFile;

interface ArchiveObjectStorage
{
    public function copyAndVerify(ArchivableSourceFile $file, string $sourcePath): void;

    public function restoreToFile(ArchivableSourceFile $file, string $targetPath): void;
}
