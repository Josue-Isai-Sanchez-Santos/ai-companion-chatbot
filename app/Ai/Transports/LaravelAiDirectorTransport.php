<?php

declare(strict_types=1);

namespace App\Ai\Transports;

use App\Ai\Contracts\DirectorTransport;
use App\Ai\Director\SceneDirectorAgent;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\Exceptions\AiProviderException;
use Laravel\Ai\Responses\StructuredAgentResponse;
use LogicException;
use Throwable;

final class LaravelAiDirectorTransport implements DirectorTransport
{
    /*
     * Real inference is intentionally unavailable
     * during simulation-only development.
     *
     * Enabling this requires an explicit future
     * code change and execution-boundary review.
     */
    private const REAL_INFERENCE_ENABLED = false;

    public function __construct(
        private readonly SceneDirectorAgent $agent,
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
                timeout: $options->timeout,
            );
        } catch (Throwable) {
            /*
             * Do not propagate raw provider exceptions,
             * response bodies, credentials or headers.
             */
            throw new AiProviderException(
                'Director provider request failed.'
            );
        }

        if (! $response instanceof StructuredAgentResponse) {
            /*
             * The adapter will reject this as
             * invalid structured output.
             */
            return '';
        }

        return $response->toJson(
            JSON_THROW_ON_ERROR
        );
    }

    private function assertExecutionAllowed(
        AIModelDescriptor $model
    ): void {
        if (! self::REAL_INFERENCE_ENABLED) {
            throw new LogicException(
                'Real director inference is disabled during development.'
            );
        }

        if (
            config('ai_roles.enabled') !== true
            || config('ai_roles.external_requests_allowed') !== true
        ) {
            throw new LogicException(
                'External director inference is not authorized.'
            );
        }

        if (
            $model->role !== 'director'
            || $model->driver !== 'laravel'
            || $model->status !== AIModelDescriptor::CONFIGURED
            || $model->provider === null
            || $model->model === null
            || $model->timeout < 1
            || ! $model->supportsStructuredOutput
            || $model->outputFormat !== 'json'
        ) {
            throw new LogicException(
                'Invalid model descriptor for Laravel AI director transport.'
            );
        }
    }
}
