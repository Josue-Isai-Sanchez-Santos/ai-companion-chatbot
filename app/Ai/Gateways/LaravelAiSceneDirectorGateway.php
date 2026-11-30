<?php

declare(strict_types=1);

namespace App\Ai\Gateways;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\DirectorTransport;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\Director\SceneDirectorJsonCodec;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Exceptions\AiProviderException;
use InvalidArgumentException;
use JsonException;
use LogicException;

final class LaravelAiSceneDirectorGateway implements SceneDirectorGateway
{
    public function __construct(
        private readonly AIRoleRouterContract $router,
        private readonly DirectorTransport $transport,
        private readonly SceneDirectorJsonCodec $codec,
    ) {}

    public function decide(
        SceneDirectorRequest $request
    ): SceneDirectorResponse {
        $descriptor = $this->router->forRole(
            'director'
        );

        $this->validateDescriptor(
            $descriptor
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
            $responseJson = $this->transport->send(
                $requestJson,
                $descriptor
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
        } catch (JsonException) {
            return $this->failure(
                $request,
                $metadata,
                new InferenceFailure(
                    code: 'invalid_output',
                    retryable: false,
                )
            );
        }

        try {
            return $this->codec->decode(
                $responseJson,
                $request,
                $metadata,
                $options->maxResponseBytes
            );
        } catch (InvalidArgumentException) {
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
        AIModelDescriptor $descriptor
    ): void {
        if (
            $descriptor->role !== 'director'
            || $descriptor->driver !== 'laravel'
            || $descriptor->status !== AIModelDescriptor::CONFIGURED
            || $descriptor->provider === null
            || trim($descriptor->provider) === ''
            || $descriptor->model === null
            || trim($descriptor->model) === ''
            || $descriptor->timeout < 1
            || ! $descriptor->supportsStructuredOutput
            || $descriptor->outputFormat !== 'json'
        ) {
            throw new LogicException(
                'Laravel AI director requires a configured structured model.'
            );
        }
    }

    private function failure(
        SceneDirectorRequest $request,
        ProviderMetadata $metadata,
        InferenceFailure $error,
    ): SceneDirectorResponse {
        return new SceneDirectorResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            nextSpeakerProfileId: null,
            reason: null,
            continueScene: false,
            requiresUserInput: false,
            metadata: $metadata,
            error: $error,
        );
    }
}
