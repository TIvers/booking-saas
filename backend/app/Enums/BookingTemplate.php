<?php

declare(strict_types=1);

namespace App\Enums;

enum BookingTemplate: string
{
    case ServiceFirst = 'service_first';
    case SpecialistFirst = 'specialist_first';
    case AnyAvailable = 'any_available';
    case ResourceFirst = 'resource_first';
    case Restaurant = 'restaurant';
}
