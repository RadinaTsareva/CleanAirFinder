<?php

namespace Tests\Unit;

use App\Services\AirQuality\Eea\EeaFileValidator;
use RuntimeException;
use Tests\TestCase;

class EeaFileValidatorTest extends TestCase
{
    private EeaFileValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.eea.download_host_suffix' => 'blob.core.windows.net']);
        $this->validator = new EeaFileValidator;
    }

    public function test_it_extracts_the_expected_sampling_point_from_a_secure_eea_blob_url(): void
    {
        $file = $this->validator->fromUrl(
            'https://airquality-p-e1a.blob.core.windows.net/archive/SPO-BG0075A_06001_100.parquet',
        );

        $this->assertSame('SPO-BG0075A_06001_100.parquet', $file->filename);
        $this->assertSame('SPO-BG0075A', $file->samplingPointId);
        $this->assertSame('SPO-BG0075A_06001_100', $file->expectedSamplingPoint);
    }

    public function test_it_rejects_non_https_hosts_suffix_spoofs_and_unexpected_filenames(): void
    {
        $invalidUrls = [
            'http://airquality-p-e1a.blob.core.windows.net/SPO-BG0075A_06001_100.parquet',
            'https://blob.core.windows.net.evil.example/SPO-BG0075A_06001_100.parquet',
            'https://evilblob.core.windows.net/SPO-BG0075A_06001_100.parquet',
            'https://airquality-p-e1a.blob.core.windows.net/SPO-BG0075A_06001_100.csv',
            'https://airquality-p-e1a.blob.core.windows.net/not-a-sampling-point.parquet',
        ];

        foreach ($invalidUrls as $url) {
            try {
                $this->validator->fromUrl($url);
                $this->fail('Expected URL validation to reject '.$url);
            } catch (RuntimeException $exception) {
                $this->assertSame(
                    'The EEA API returned a URL outside the expected Parquet download format.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function test_it_accepts_a_parquet_file_with_both_magic_bytes(): void
    {
        $path = $this->temporaryFile('PAR1fixture-dataPAR1');

        try {
            $this->assertTrue($this->validator->isParquetFile($path));
        } finally {
            unlink($path);
        }
    }

    public function test_it_rejects_short_empty_and_wrong_magic_files(): void
    {
        foreach (['', 'PAR1', 'PARXpayloadPAR1', 'PAR1payloadPARX'] as $contents) {
            $path = $this->temporaryFile($contents);

            try {
                $this->assertFalse($this->validator->isParquetFile($path));
            } finally {
                unlink($path);
            }
        }
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eea-validator-');

        if ($path === false) {
            self::fail('Could not create a temporary test fixture.');
        }

        file_put_contents($path, $contents);

        return $path;
    }
}
