<?php

namespace App\Enums;

enum ShopStatus: string
{
    case Pending = 'pending';     // waiting for an admin
    case Active = 'active';       // approved business account
    case Rejected = 'rejected';   // not approved (the reason is shown; they can fix and apply again)
    case Suspended = 'suspended'; // stopped by an admin
}
