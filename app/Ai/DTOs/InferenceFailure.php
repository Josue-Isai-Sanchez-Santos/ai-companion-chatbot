<?php

namespace App\Ai\DTOs;

use InvalidArgumentException;
use JsonSerializable;

final readonly class InferenceFailure implements JsonSerializable
{
    public const CODES = [
        'timeout',
        'invalid_output',
        'unavailable',
        'cancelled',
        'internal_error',
        'budget_exhausted',
        'configuration',
    ];

    public function __construct(
        public string $code,
        public bool $retryable,
    ) {
        if (! in_array($code, self::CODES, true)) {
            throw new InvalidArgumentException(
                'Invalid inference failure code.'
            );
        }
    }

    public static function normalized(
        string $code,
        ?bool $retryable = null,
    ): self {
        $allowsRetry = in_array(
            $code,
            ['timeout', 'unavailable'],
            true
        );

        return new self(
            code: $code,
            retryable: $allowsRetry
                && ($retryable ?? true),
        );
    }

    public function normalize(): self
    {
        return self::normalized(
            $this->code,
            $this->retryable
        );
    }

    public function jsonSerialize(): array
    {
        return [
            'code' => $this->code,
            'retryable' => $this->retryable,
        ];
    }
}
