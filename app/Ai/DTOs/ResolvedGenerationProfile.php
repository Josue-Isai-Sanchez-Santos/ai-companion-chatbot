<?php

declare(strict_types=1);

namespace App\Ai\DTOs;

use LogicException;

final readonly class ResolvedGenerationProfile
{
    private function __construct(
        public GenerationProfile $requested,
        public string $driver,
        public ?int $timeout,
        public ?int $maxResponseBytes,
        public ?int $maxOutputTokens,
        public ?float $temperature,
        public string $outputFormat,
        public array $fallbacks,
    ) {}

    public static function resolve(
        GenerationProfile $profile,
        AIModelDescriptor $descriptor,
    ): self {
        if (
            $profile->role !== $descriptor->role
            || $profile->timeout !== $descriptor->timeout
            || $profile->outputFormat !== $descriptor->outputFormat
        ) {
            throw new LogicException(
                'Generation profile does not match the model descriptor.'
            );
        }

        if (! $descriptor->supportsStructuredOutput) {
            throw new LogicException(
                'Generation profile requires structured output support.'
            );
        }

        $fallbacks = [];

        if (
            $descriptor->driver === 'simulated'
            && $descriptor->status === AIModelDescriptor::SIMULATED
        ) {
            $timeout = null;
            $responseBytes = null;

            $fallbacks['timeout'] =
                'simulator_has_no_real_timeout';

            $fallbacks['max_response_bytes'] =
                'simulator_returns_typed_dtos';

            if ($profile->maxOutputTokens !== null) {
                $fallbacks['max_output_tokens'] =
                    'simulator_has_no_token_generation';
            }

            if ($profile->temperature !== null) {
                $fallbacks['temperature'] =
                    'simulator_is_deterministic';
            }
        } elseif (
            $descriptor->driver === 'laravel'
            && $descriptor->status === AIModelDescriptor::CONFIGURED
            && $descriptor->provider !== null
            && trim($descriptor->provider) !== ''
            && $descriptor->model !== null
            && trim($descriptor->model) !== ''
        ) {
            $timeout = $profile->timeout;

            $responseBytes = $profile->maxResponseBytes;

            if ($profile->maxOutputTokens !== null) {
                $fallbacks['max_output_tokens'] =
                    'provider_capability_not_verified';
            }

            if ($profile->temperature !== null) {
                $fallbacks['temperature'] =
                    'provider_capability_not_verified';
            }
        } else {
            throw new LogicException(
                'Generation profile requires a supported configured gateway.'
            );
        }

        return new self(
            requested: $profile,
            driver: $descriptor->driver,
            timeout: $timeout,
            maxResponseBytes: $responseBytes,
            maxOutputTokens: null,
            temperature: null,
            outputFormat: $profile->outputFormat,
            fallbacks: $fallbacks,
        );
    }

    /**
     * Only options currently prepared for application
     * by the selected gateway are included.
     */
    public function effectiveOptions(): array
    {
        $options = [
            'timeout' => $this->timeout,
            'max_response_bytes' => $this->maxResponseBytes,
            'max_output_tokens' => $this->maxOutputTokens,
            'temperature' => $this->temperature,
            'output_format' => $this->outputFormat,
        ];

        return array_filter(
            $options,
            static fn (mixed $value): bool => $value !== null
        );
    }
}
