<?php

namespace App\Services\Identity;

use RuntimeException;

/** The verification provider is down or returned an error: tell the user to try again later. */
class ProviderUnavailable extends RuntimeException {}
