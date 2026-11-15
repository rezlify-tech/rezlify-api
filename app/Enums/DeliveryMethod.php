<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum DeliveryMethod: string
{
    use HasLabel;

    case Meetup = 'meetup';
    case SellerDelivery = 'seller_delivery';
}
