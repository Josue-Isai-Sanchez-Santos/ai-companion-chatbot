<?php

declare(strict_types=1);

namespace App\Ai\Exceptions;

use App\Ai\DTOs\InferenceFailure;
use InvalidArgumentException;

final class NarrativeTransportException extends AiProviderException
{
    public readonly InferenceFailure $failure;

    public function __construct(
        string $failureCode
    ) {
        $retryable = match ($failureCode) {
            'timeout',
            'unavailable' => true,

            'cancelled',
            'invalid_output' => false,

            default => throw new InvalidArgumentException(
                'Unsupported narrative transport failure.'
            ),
        };

        $this->failure = new InferenceFailure(
            code: $failureCode,
            retryable: $retryable,
        );

        parent::__construct(
            'Narrative transport failed.'
        );
    }
}
