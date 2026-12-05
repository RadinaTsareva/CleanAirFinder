<?php

namespace App\DTOs\AirQuality\Comparison;

enum StationSelectionScenario: string
{
    case UrbanOnly = 'urban_only';
    case UrbanSuburbanAndUnknown = 'urban_suburban_unknown';
    case AllStations = 'all_stations';

    public function label(): string
    {
        return match ($this) {
            self::UrbanOnly => 'Само urban станции',
            self::UrbanSuburbanAndUnknown => 'Urban, suburban и без тип',
            self::AllStations => 'Всички налични станции',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::UrbanOnly => 'Включва само станции с EEA класификация urban.',
            self::UrbanSuburbanAndUnknown => 'Включва urban, suburban и станции без потвърден тип. Варна участва тук.',
            self::AllStations => 'Включва всички налични станции, включително rural-nearcity и тези без тип.',
        };
    }

    public function includes(?string $stationArea): bool
    {
        return match ($this) {
            self::UrbanOnly => $stationArea === 'urban',
            self::UrbanSuburbanAndUnknown => in_array($stationArea, ['urban', 'suburban', null], true),
            self::AllStations => true,
        };
    }
}
