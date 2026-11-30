<?php

declare(strict_types=1);

namespace App\Ai\Transports;

use App\Ai\Contracts\NarrativeTransport;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\Exceptions\NarrativeTransportException;
use App\Ai\Narrative\NarrativeAgent;
use JsonException;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use LogicException;
use Throwable;

final class LaravelAiNarrativeTransport implements NarrativeTransport
{
    /*
     * Real inference remains disabled until
     * an explicit future execution-boundary review.
     */
    private const REAL_INFERENCE_ENABLED = false;

    public function __construct(
        private readonly NarrativeAgent $agent,
    ) {}

    public function send(
        string $requestJson,
        AIModelDescriptor $model,
    ): string {
        $this->assertExecutionAllowed(
            $model
        );
        $options = $model->generationOptions();
        try {
            $response = $this->agent->prompt(
                $requestJson,
                provider: $model->provider,
                model: $model->model,
                timeout: $model->timeout,
            );
        } catch (Throwable) {
            throw new NarrativeTransportException(
                'unavailable'
            );
        }

        if (! $response instanceof StructuredAgentResponse) {
            throw new NarrativeTransportException(
                'invalid_output'
            );
        }

        try {
            return $response->toJson(
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new NarrativeTransportException(
                'invalid_output'
            );
        }
    }

    public function stream(
        string $requestJson,
        AIModelDescriptor $model,
    ): iterable {
        $this->assertExecutionAllowed(
            $model
        );

        if (! $model->supportsStreaming) {
            throw new LogicException(
                'Narrative model does not support streaming.'
            );
        }

        return $this->readStream(
            $requestJson,
            $model
        );

    }

    /**
     * @return iterable<string>
     */
    private function readStream(
        string $requestJson,
        AIModelDescriptor $model,
    ): iterable {
        /*
         * Revalidate when the lazy generator
         * actually starts executing.
         */
        $this->assertExecutionAllowed(
            $model
        );
        $options = $model->generationOptions();
        $ended = false;
        $messageId = null;

        try {
            $stream = $this->agent->stream(
                $requestJson,
                provider: $model->provider,
                model: $model->model,
                timeout: $model->timeout,
            );

            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    if (
                        $ended
                        || (
                            $messageId !== null
                            && $messageId !== $event->messageId
                        )
                    ) {
                        throw new NarrativeTransportException(
                            'invalid_output'
                        );
                    }

                    $messageId = $event->messageId;

                    yield $event->delta;

                    continue;
                }

                if ($event instanceof StreamEnd) {
                    if ($ended) {
                        throw new NarrativeTransportException(
                            'invalid_output'
                        );
                    }

                    $ended = true;
                }
            }
        } catch (NarrativeTransportException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new NarrativeTransportException(
                'unavailable'
            );
        }

        if (! $ended) {
            throw new NarrativeTransportException(
                'invalid_output'
            );
        }
    }

    private function assertExecutionAllowed(
        AIModelDescriptor $model
    ): void {
        if (! self::REAL_INFERENCE_ENABLED) {
            throw new LogicException(
                'Real narrative inference is disabled during development.'
            );
        }

        if (
            config('ai_roles.enabled') !== true
            || config('ai_roles.external_requests_allowed') !== true
        ) {
            throw new LogicException(
                'External narrative inference is not authorized.'
            );
        }

        if (
            $model->role !== 'narrator'
            || $model->driver !== 'laravel'
            || $model->status !== AIModelDescriptor::CONFIGURED
            || $model->provider === null
            || trim($model->provider) === ''
            || $model->model === null
            || trim($model->model) === ''
            || $model->timeout < 1
            || ! $model->supportsStructuredOutput
            || $model->outputFormat !== 'segments'
        ) {
            throw new LogicException(
                'Invalid model descriptor for Laravel AI narrative transport.'
            );
        }
    }
}
