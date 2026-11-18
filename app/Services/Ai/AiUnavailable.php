<?php

namespace App\Services\Ai;

use RuntimeException;

/** The AI provider is out of credit or over its limit; AI features are paused for a while. */
class AiUnavailable extends RuntimeException {}
