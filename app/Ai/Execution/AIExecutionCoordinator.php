<?php

declare(strict_types=1);

namespace App\Ai\Execution;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\ExecutionReport;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Exceptions\AiProviderException;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

final class AIExecutionCoordinator
{
    /*
     * Prevent nested executions even if a caller
     * creates a different coordinator instance.
     */
    private static bool $active = false;

    public function __construct(
        private readonly FileExecutionStore $store,
        private readonly AIRoleRouterContract $router,
        private readonly SceneDirectorGateway $director,
        private readonly NarrativeGateway $narrator,
        private readonly LoggerInterface $logger,
    ) {}

    public static function newRequestId(): string
    {
        return bin2hex(
            random_bytes(16)
        );
    }

    public function cancel(
        string $requestId
    ): void {
        $this->store->cancel(
            $requestId
        );

        $this->logger->info(
            'ai.execution.cancel_requested',
            [
                'request_id' => $requestId,
            ]
        );
    }

    /**
     * Execute one bounded narrative turn.
     *
     * The request builder must supply authorized context
     * for the selected speaker.
     *
     * @param callable(
     *     SceneDirectorRequest,
     *     SceneDirectorResponse,
     *     array
     * ): NarrativeRequest $buildNarrativeRequest
     */
    public function execute(
        string $requestId,
        SceneDirectorRequest $initialRequest,
        callable $buildNarrativeRequest,
    ): ExecutionReport {
        FileExecutionStore::validateRequestId(
            $requestId
        );

        $sceneLock = null;
        $slotLock = null;

        $attempts = 0;
        $remaining = null;
        $interventions = [];

        /*
         * Build consistent reports for every normal
         * termination path.
         */
        $finish = function (
            string $status,
            ?InferenceFailure $error = null,
        ) use (
            $requestId,
            $initialRequest,
            &$attempts,
            &$remaining,
            &$interventions,
        ): ExecutionReport {
            $this->trace(
                'finished',
                $requestId,
                $initialRequest,
                [
                    'status' => $status,
                    'attempts_used' => $attempts,
                    'remaining_interventions' => $remaining,
                    'completed_interventions' => count(
                        $interventions
                    ),
                    'error_code' => $error?->code,
                ]
            );

            return new ExecutionReport(
                requestId: $requestId,
                sceneId: $initialRequest->sceneId,
                turnId: $initialRequest->turnId,
                status: $status,
                attemptsUsed: $attempts,
                remainingInterventions: $remaining,
                interventions: $interventions,
                error: $error,
            );
        };

        $cancelled = fn (): bool => $this->store
            ->isCancelled($requestId);

        $finishCancelled = fn (): ExecutionReport => $finish(
            'cancelled',
            new InferenceFailure(
                code: 'cancelled',
                retryable: false,
            )
        );

        if (self::$active) {
            return $finish(
                'reentrant'
            );
        }

        self::$active = true;

        try {
            /*
             * Check simulation authorization before
             * acquiring locks or consuming budget.
             */
            $this->validateExecution();

            $this->trace(
                'requested',
                $requestId,
                $initialRequest
            );

            $sceneLock = $this->store->tryScene(
                $initialRequest->sceneId
            );

            if ($sceneLock === null) {
                return $finish(
                    'scene_busy'
                );
            }

            $slotLock = $this->store->trySlot();

            if ($slotLock === null) {
                return $finish(
                    'capacity_exhausted'
                );
            }

            if (
                ! $this->store->claimRequest(
                    $requestId
                )
            ) {
                return $finish(
                    'duplicate_request'
                );
            }

            if ($cancelled()) {
                return $finishCancelled();
            }

            $remaining = $this->store->initializeBudget(
                $initialRequest->sceneId,
                $initialRequest->turnId,
                $initialRequest->remainingInterventions,
            );

            /*
             * The loop has a persistent, monotonically
             * decreasing budget.
             */
            while ($remaining > 0) {
                if ($cancelled()) {
                    return $finishCancelled();
                }

                $directorRequest = $this->directorRequest(
                    $initialRequest,
                    $remaining
                );

                /*
                 * Reserve before performing any
                 * potentially failing gateway operation.
                 */
                $remaining = $this->store->reserve(
                    $initialRequest->sceneId,
                    $initialRequest->turnId,
                    $remaining
                );

                $attempts++;

                $this->trace(
                    'budget_reserved',
                    $requestId,
                    $initialRequest,
                    [
                        'attempt' => $attempts,
                        'remaining_interventions' => $remaining,
                    ]
                );

                if ($cancelled()) {
                    return $finishCancelled();
                }

                try {
                    $decision = $this->director->decide(
                        $directorRequest
                    );

                    $decision->assertMatches(
                        $directorRequest
                    );

                    $this->validateDecision(
                        $directorRequest,
                        $decision
                    );
                } catch (InvalidArgumentException) {
                    return $finish(
                        'failed',
                        new InferenceFailure(
                            code: 'invalid_output',
                            retryable: false,
                        )
                    );
                } catch (AiProviderException) {
                    return $finish(
                        'failed',
                        new InferenceFailure(
                            code: 'unavailable',
                            retryable: true,
                        )
                    );
                }

                if ($cancelled()) {
                    return $finishCancelled();
                }

                if ($decision->error !== null) {
                    return $finish(
                        $decision->error->code === 'cancelled'
                            ? 'cancelled'
                            : 'failed',
                        $decision->error
                    );
                }

                if ($decision->nextSpeakerProfileId === null) {
                    return $finish(
                        'waiting_for_user'
                    );
                }

                $this->trace(
                    'director_decided',
                    $requestId,
                    $initialRequest,
                    [
                        'attempt' => $attempts,
                        'speaker_profile_id' => $decision->nextSpeakerProfileId,
                    ]
                );

                $narrativeRequest = $buildNarrativeRequest(
                    $directorRequest,
                    $decision,
                    $interventions
                );

                if (
                    ! $narrativeRequest instanceof NarrativeRequest
                    || ! $this->matchesDecision(
                        $directorRequest,
                        $decision,
                        $narrativeRequest
                    )
                ) {
                    return $finish(
                        'failed',
                        new InferenceFailure(
                            code: 'internal_error',
                            retryable: false,
                        )
                    );
                }

                if ($cancelled()) {
                    return $finishCancelled();
                }

                try {
                    $narrative = $this->narrator->generate(
                        $narrativeRequest
                    );

                    $narrative->assertMatches(
                        $narrativeRequest
                    );
                } catch (InvalidArgumentException) {
                    return $finish(
                        'failed',
                        new InferenceFailure(
                            code: 'invalid_output',
                            retryable: false,
                        )
                    );
                } catch (AiProviderException) {
                    return $finish(
                        'failed',
                        new InferenceFailure(
                            code: 'unavailable',
                            retryable: true,
                        )
                    );
                }

                /*
                 * A cancellation requested while the narrator
                 * was running prevents accepting that response.
                 */
                if ($cancelled()) {
                    return $finishCancelled();
                }

                if ($narrative->error !== null) {
                    return $finish(
                        $narrative->error->code === 'cancelled'
                            ? 'cancelled'
                            : 'failed',
                        $narrative->error
                    );
                }

                $interventions[] = $narrative;

                $this->trace(
                    'narrative_completed',
                    $requestId,
                    $initialRequest,
                    [
                        'attempt' => $attempts,
                        'speaker_profile_id' => $narrative->speakerProfileId,
                        'segment_count' => count(
                            $narrative->segments
                        ),
                    ]
                );
            }

            if ($cancelled()) {
                return $finishCancelled();
            }

            return $finish(
                'budget_exhausted'
            );
        } catch (Throwable $exception) {
            /*
             * Infrastructure and programming failures
             * are not disguised as successful inference.
             *
             * Do not log exception messages or request text.
             */
            $this->trace(
                'aborted',
                $requestId,
                $initialRequest
            );

            throw $exception;
        } finally {
            try {
                $this->store->release(
                    $slotLock
                );
            } finally {
                try {
                    $this->store->release(
                        $sceneLock
                    );
                } finally {
                    self::$active = false;
                }
            }
        }
    }

    private function validateExecution(): void
    {
        foreach (['director', 'narrator'] as $role) {
            $descriptor = $this->router->forRole(
                $role
            );

            if (
                $descriptor->role !== $role
                || $descriptor->driver !== 'simulated'
                || $descriptor->status !== AIModelDescriptor::SIMULATED
            ) {
                throw new LogicException(
                    'AI execution requires simulation-only roles.'
                );
            }
        }
    }

    private function directorRequest(
        SceneDirectorRequest $initial,
        int $remaining,
    ): SceneDirectorRequest {
        return new SceneDirectorRequest(
            sceneId: $initial->sceneId,
            turnId: $initial->turnId,
            userMessage: $initial->userMessage,
            participants: $initial->participants,
            explicitRecipientProfileIds: $initial->explicitRecipientProfileIds,
            context: $initial->context,
            maxInterventions: $initial->maxInterventions,
            remainingInterventions: $remaining,
        );
    }

    private function validateDecision(
        SceneDirectorRequest $request,
        SceneDirectorResponse $decision,
    ): void {
        $speakerId = $decision->nextSpeakerProfileId;

        if ($speakerId === null) {
            return;
        }

        $recipients = $request->explicitRecipientProfileIds;

        if ($recipients !== []) {
            if (
                ! in_array(
                    $speakerId,
                    $recipients,
                    true
                )
                || $decision->reason !== 'explicit_address'
            ) {
                throw new InvalidArgumentException(
                    'Director selected an unauthorized recipient.'
                );
            }

            return;
        }

        if ($decision->reason === 'explicit_address') {
            throw new InvalidArgumentException(
                'Director invented an explicit recipient.'
            );
        }
    }

    private function matchesDecision(
        SceneDirectorRequest $directorRequest,
        SceneDirectorResponse $decision,
        NarrativeRequest $narrativeRequest,
    ): bool {
        return
            $narrativeRequest->sceneId === $directorRequest->sceneId
            && $narrativeRequest->turnId === $directorRequest->turnId
            && $narrativeRequest->speakerProfileId
                === $decision->nextSpeakerProfileId
            && $narrativeRequest->remainingInterventions
                === $directorRequest->remainingInterventions
            && $narrativeRequest->userMessage
                === $directorRequest->userMessage
            && $narrativeRequest->participants
                == $directorRequest->participants;
    }

    private function trace(
        string $event,
        string $requestId,
        SceneDirectorRequest $request,
        array $details = [],
    ): void {
        $this->logger->info(
            "ai.execution.{$event}",
            [
                'request_id' => $requestId,
                'scene_id' => $request->sceneId,
                'turn_id' => $request->turnId,
                ...$details,
            ]
        );
    }
}
