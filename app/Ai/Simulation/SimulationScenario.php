<?php

namespace App\Ai\Simulation;

use App\Ai\DTOs\InferenceFailure;

enum SimulationScenario: string
{
    case Success = 'success';

    case Incomplete = 'incomplete';

    case Corrupt = 'corrupt';

    case Cancelled = 'cancelled';

    case Timeout = 'timeout';

    public function failure(): ?InferenceFailure
    {
        return match ($this) {
            self::Success => null,

            self::Incomplete => new InferenceFailure(
                code: 'invalid_output',
                retryable: true,
            ),

            self::Corrupt => new InferenceFailure(
                code: 'invalid_output',
                retryable: false,
            ),

            self::Cancelled => new InferenceFailure(
                code: 'cancelled',
                retryable: false,
            ),

            self::Timeout => new InferenceFailure(
                code: 'timeout',
                retryable: true,
            ),
        };
    }

    public function emitsPartialSegments(): bool
    {
        return match ($this) {
            self::Incomplete,
            self::Cancelled => true,

            default => false,
        };
    }
}
