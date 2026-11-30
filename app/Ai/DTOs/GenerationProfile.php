<?php

declare(strict_types=1);

namespace App\Ai\DTOs;

use LogicException;

final readonly class GenerationProfile
{
    public const DIRECTOR_MAX_RESPONSE_BYTES = 8192;

    public const NARRATOR_MAX_RESPONSE_BYTES = 131072;

    private function __construct(
        public string $role,
        public int $timeout,
        public int $maxResponseBytes,
        public ?int $maxOutputTokens,
        public ?float $temperature,
        public string $outputFormat,
    ) {}

    public static function fromConfiguration(
        string $role,
        array $configuration,
    ): self {
        $expectedFormat = match ($role) {
            'director' => 'json',
            'narrator' => 'segments',

            default => throw new LogicException(
                "Generation profiles do not support role [{$role}]."
            ),
        };

        $maximumBytes = match ($role) {
            'director' => self::DIRECTOR_MAX_RESPONSE_BYTES,
            'narrator' => self::NARRATOR_MAX_RESPONSE_BYTES,
        };

        $timeout = self::positiveInteger(
            $configuration['timeout'] ?? null,
            $role,
            'timeout'
        );

        $responseBytes = self::positiveInteger(
            array_key_exists('max_response_bytes', $configuration)
                ? $configuration['max_response_bytes']
                : $maximumBytes,
            $role,
            'max_response_bytes'
        );

        if ($responseBytes > $maximumBytes) {
            throw new LogicException(
                "AI role [{$role}] exceeds its response size safety limit."
            );
        }

        $rawTokens = $configuration['max_output_tokens']
            ?? null;

        $maxOutputTokens = (
            $rawTokens === null
            || $rawTokens === ''
        )
            ? null
            : self::positiveInteger(
                $rawTokens,
                $role,
                'max_output_tokens'
            );

        $temperature = self::parseTemperature(
            $configuration['temperature'] ?? null,
            $role
        );

        $outputFormat = $configuration['output_format']
            ?? null;

        if ($outputFormat !== $expectedFormat) {
            throw new LogicException(
                "AI role [{$role}] requires output format [{$expectedFormat}]."
            );
        }

        return new self(
            role: $role,
            timeout: $timeout,
            maxResponseBytes: $responseBytes,
            maxOutputTokens: $maxOutputTokens,
            temperature: $temperature,
            outputFormat: $outputFormat,
        );
    }

    /**
     * Normalize integer environment variables without
     * silently truncating malformed values.
     */
    public static function normalizeInteger(
        mixed $value
    ): mixed {
        if (
            is_string($value)
            && ctype_digit($value)
        ) {
            return filter_var(
                $value,
                FILTER_VALIDATE_INT
            );
        }

        return $value;
    }

    private static function positiveInteger(
        mixed $value,
        string $role,
        string $option,
    ): int {
        $value = self::normalizeInteger(
            $value
        );

        if (
            ! is_int($value)
            || $value < 1
        ) {
            throw new LogicException(
                "AI role [{$role}] requires a positive integer [{$option}]."
            );
        }

        return $value;
    }

    private static function parseTemperature(
        mixed $value,
        string $role,
    ): ?float {
        if (
            $value === null
            || $value === ''
        ) {
            return null;
        }

        if (
            is_string($value)
            && preg_match(
                '/\A[0-9]+(?:\.[0-9]+)?\z/',
                $value
            ) === 1
        ) {
            $value = (float) $value;
        }

        if (
            ! is_int($value)
            && ! is_float($value)
        ) {
            throw new LogicException(
                "AI role [{$role}] has an invalid temperature."
            );
        }

        $temperature = (float) $value;

        if (
            ! is_finite($temperature)
            || $temperature < 0.0
            || $temperature > 2.0
        ) {
            throw new LogicException(
                "AI role [{$role}] temperature must be between 0 and 2."
            );
        }

        return $temperature;
    }
}
