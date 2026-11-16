<?php

namespace App\Services\Payments;

use RuntimeException;

/** The payment provider is down or returned an error. */
class PaymentUnavailable extends RuntimeException {}
