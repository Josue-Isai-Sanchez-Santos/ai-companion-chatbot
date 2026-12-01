<?php

declare(strict_types=1);

namespace Tests\Support\Ai;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\DTOs\SceneParticipant;
use App\Ai\Execution\AIExecutionCoordinator;
use App\Ai\Execution\FileExecutionStore;
use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ExecutionHarness
{
    public static function request(
        int $sceneId = 11,
        int $turnId = 20,
        int $budget = 3,
    ): SceneDirectorRequest {
        return new SceneDirectorRequest(
            sceneId: $sceneId,
            turnId: $turnId,
            userMessage: 'Synthetic private user message.',
            participants: [
                new SceneParticipant(
                    2,
                    'Mónica',
                    true
                ),
                new SceneParticipant(
                    3,
                    'Vanesa',
                    true
                ),
            ],
            explicitRecipientProfileIds: [2],
            context: new AuthorizedSceneContext(
                $sceneId,
                'director',
                null,
                ['Synthetic private director context.']
            ),
            maxInterventions: $budget,
            remainingInterventions: $budget,
        );
    }

    public static function decision(
        SceneDirectorRequest $request,
        int $speakerId = 2,
    ): SceneDirectorResponse {
        return new SceneDirectorResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            nextSpeakerProfileId: $speakerId,
            reason: 'explicit_address',
            continueScene: true,
            requiresUserInput: false,
            metadata: new ProviderMetadata(
                'simulated'
            ),
        );
    }

    public static function pause(
        SceneDirectorRequest $request
    ): SceneDirectorResponse {
        return new SceneDirectorResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            nextSpeakerProfileId: null,
            reason: 'waiting_for_user',
            continueScene: false,
            requiresUserInput: true,
            metadata: new ProviderMetadata(
                'simulated'
            ),
        );
    }

    public static function buildNarrativeRequest(
        SceneDirectorRequest $request,
        SceneDirectorResponse $decision,
        array $completed,
    ): NarrativeRequest {
        return new NarrativeRequest(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            speakerProfileId: $decision->nextSpeakerProfileId,
            userMessage: $request->userMessage,
            participants: $request->participants,
            recipientProfileIds: [],
            context: new AuthorizedSceneContext(
                $request->sceneId,
                'participant',
                $decision->nextSpeakerProfileId,
                ['Synthetic private participant context.']
            ),
            remainingInterventions: $request->remainingInterventions,
        );
    }

    public static function narrative(
        NarrativeRequest $request,
        ?int $speakerId = null,
    ): NarrativeResponse {
        return new NarrativeResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            speakerProfileId: $speakerId ?? $request->speakerProfileId,
            segments: [
                new NarrativeSegment(
                    'thought',
                    'Synthetic private thought.'
                ),
                new NarrativeSegment(
                    'dialogue',
                    'Synthetic narrative response.'
                ),
            ],
            metadata: new ProviderMetadata(
                'simulated'
            ),
        );
    }

    public static function make(
        FileExecutionStore $store,
        ?Closure $directorCallback = null,
        ?Closure $narratorCallback = null,
        ?LoggerInterface $logger = null,
    ): AIExecutionCoordinator {
        $router = new class implements AIRoleRouterContract
        {
            public function forRole(
                string $role
            ): AIModelDescriptor {
                if (
                    ! in_array(
                        $role,
                        ['director', 'narrator'],
                        true
                    )
                ) {
                    throw new LogicException(
                        'Unsupported fixture role.'
                    );
                }

                return new AIModelDescriptor(
                    role: $role,
                    driver: 'simulated',
                    provider: null,
                    model: null,
                    timeout: $role === 'director'
                        ? 60
                        : 120,
                    contextWindow: null,
                    supportsStreaming: $role === 'narrator',
                    supportsStructuredOutput: true,
                    outputFormat: $role === 'director'
                        ? 'json'
                        : 'segments',
                    supportsCancellation: false,
                    status: AIModelDescriptor::SIMULATED,
                );
            }

            public function forTask(
                string $task
            ): AIModelDescriptor {
                throw new LogicException(
                    'Fixture does not route tasks.'
                );
            }
        };

        $director = new class($directorCallback ?? self::decision(...)) implements SceneDirectorGateway
        {
            public function __construct(
                private readonly Closure $callback,
            ) {}

            public function decide(
                SceneDirectorRequest $request
            ): SceneDirectorResponse {
                return ($this->callback)(
                    $request
                );
            }
        };

        $narrator = new class($narratorCallback ?? self::narrative(...)) implements NarrativeGateway
        {
            public function __construct(
                private readonly Closure $callback,
            ) {}

            public function generate(
                NarrativeRequest $request
            ): NarrativeResponse {
                return ($this->callback)(
                    $request
                );
            }

            public function stream(
                NarrativeRequest $request,
                callable $onSegment,
            ): NarrativeResponse {
                throw new LogicException(
                    'Streaming is not used by this execution fixture.'
                );
            }
        };

        return new AIExecutionCoordinator(
            store: $store,
            router: $router,
            director: $director,
            narrator: $narrator,
            logger: $logger ?? new NullLogger,
        );
    }
}
