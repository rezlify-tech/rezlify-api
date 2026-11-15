<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum UserRole: string
{
    use HasLabel;

    case User = 'user';
    case Moderator = 'moderator';
    case Admin = 'admin';
}
