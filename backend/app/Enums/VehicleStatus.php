<?php

namespace App\Enums;

enum VehicleStatus: string
{
    case Available = 'AVAILABLE';
    case Reserved = 'RESERVED';
    case Sold = 'SOLD';
}
