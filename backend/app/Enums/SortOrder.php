<?php

namespace App\Enums;

enum SortOrder: string
{
    case AgeDesc = 'age_desc';
    case AgeAsc = 'age_asc';
    case PriceDesc = 'price_desc';
    case PriceAsc = 'price_asc';
}
