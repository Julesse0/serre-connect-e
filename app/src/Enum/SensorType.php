<?php

namespace App\Enum;

enum SensorType: string
{
    case AirTemperature = 'air_temperature';
    case AirHumidity = 'air_humidity';
    case SoilHumidity = 'soil_humidity';
}
