<?php

declare(strict_types=1);

namespace App\Ai\Gateways;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\NarrativeTransport;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\Exceptions\AiProviderException;
use App\Ai\Exceptions\NarrativeTransportException;
use App\Ai\Narrative\NarrativeJsonCodec;
use InvalidArgumentException;
use JsonException;
use LogicException;

final class LaravelAiNarrativeGateway implements NarrativeGateway
{
    public function __construct(
        private readonly AIRoleRouterContract $router,
        private readonly NarrativeTransport $transport,
        private readonly NarrativeJsonCodec $codec,
    ) {}

    public function generate(
        NarrativeRequest $request
    ): NarrativeResponse {
        return $this->execute(
            $request,
            streaming: false
        );
    }

    /**
     * @param  callable(NarrativeSegment): void  $onSegment
     */
    public function stream(
        NarrativeRequest $request,
        callable $onSegment,
    ): NarrativeResponse {
        $response = $this->execute(
            $request,
            streaming: true
        );

        if ($response->error !== null) {
            return $response;
        }

        /*
         * Emit validated segments only after
         * the entire response has been checked.
         *
         * Callback exceptions are consumer failures,
         * not provider failures.
         */
        foreach ($response->segments as $segment) {
            $onSegment($segment);
        }

        return $response;
    }

    private function execute(
        NarrativeRequest $request,
        bool $streaming,
    ): NarrativeResponse {
        $descriptor = $this->router->forRole(
            'narrator'
        );

        $this->validateDescriptor(
            $descriptor,
            $streaming
        );

        $options = $descriptor->generationOptions();

        $metadata = new ProviderMetadata(
            driver: 'laravel',
            provider: $descriptor->provider,
            model: $descriptor->model,
        );

        $requestJson = $this->codec->encode(
            $request
        );

        try {
            $responseJson = $streaming
                ? $this->codec->collectDeltas(
                    $this->transport->stream(
                        $requestJson,
                        $descriptor
                    ),
                    $options->maxResponseBytes
                )
                : $this->transport->send(
                    $requestJson,
                    $descriptor
                );

            return $this->codec->decode(
                $responseJson,
                $request,
                $metadata,
                $options->maxResponseBytes
            );
        } catch (NarrativeTransportException $exception) {
            return $this->failure(
                $request,
                $metadata,
                $exception->failure
            );
        } catch (AiProviderException) {
            return $this->failure(
                $request,
                $metadata,
                new InferenceFailure(
                    code: 'unavailable',
                    retryable: true,
                )
            );
        } catch (InvalidArgumentException|JsonException) {
            return $this->failure(
                $request,
                $metadata,
                new InferenceFailure(
                    code: 'invalid_output',
                    retryable: false,
                )
            );
        }
    }

    private function validateDescriptor(
        AIModelDescriptor $descriptor,
        bool $streaming,
    ): void {
        if (
            $descriptor->role !== 'narrator'
            || $descriptor->driver !== 'laravel'
            || $descriptor->status !== AIModelDescriptor::CONFIGURED
            || $descriptor->provider === null
            || trim($descriptor->provider) === ''
            || $descriptor->model === null
            || trim($descriptor->model) === ''
            || $descriptor->timeout < 1
            || ! $descriptor->supportsStructuredOutput
            || $descriptor->outputFormat !== 'segments'
        ) {
            throw new LogicException(
                'Laravel AI narrator requires a configured structured model.'
            );
        }

        if (
            $streaming
            && ! $descriptor->supportsStreaming
        ) {
            throw new LogicException(
                'Narrative model does not support streaming.'
            );
        }
    }

    private function failure(
        NarrativeRequest $request,
        ProviderMetadata $metadata,
        InferenceFailure $error,
    ): NarrativeResponse {
        return new NarrativeResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            speakerProfileId: $request->speakerProfileId,
            segments: [],
            metadata: $metadata,
            error: $error,
        );
    }
}
