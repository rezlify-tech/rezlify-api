<?php

namespace App\Services\Transcribe;

/** Turning a recording into text did not work. The message is safe to show to the person. */
class TranscribeFailed extends \RuntimeException {}
