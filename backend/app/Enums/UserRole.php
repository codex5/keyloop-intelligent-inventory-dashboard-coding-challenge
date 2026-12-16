<?php

namespace App\Enums;

enum UserRole: string
{
    case Manager = 'MANAGER';        // sees only the dealerships assigned to them
    case GroupAdmin = 'GROUP_ADMIN'; // sees every dealership in the group
}
