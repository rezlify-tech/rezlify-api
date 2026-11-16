<?php

namespace App\Services\Identity;

/** Is the selfie a real, live person in front of the camera (not a printed photo or a screen)? */
final class LivenessResult
{
    public function __construct(
        public readonly bool $faceDetected,
        public readonly bool $passed,  // the provider's own decision
        public readonly float $score,  // 0–100
    ) {}
}
