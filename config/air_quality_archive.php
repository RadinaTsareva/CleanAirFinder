<?php

return [
    'enabled' => (bool) env('AIR_QUALITY_ARCHIVE_ENABLED', false),
    'disk' => env('AIR_QUALITY_ARCHIVE_DISK', 's3'),
    'retention_months' => (int) env('AIR_QUALITY_ARCHIVE_RETENTION_MONTHS', 36),
    'batch_size' => (int) env('AIR_QUALITY_ARCHIVE_BATCH_SIZE', 100),
];
