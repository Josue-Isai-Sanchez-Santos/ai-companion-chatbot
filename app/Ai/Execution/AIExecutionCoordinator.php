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
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Exceptions\AiProviderException;
use App\Ai\Exceptions\NarrativeTransportException;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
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

        $requestHash = TurnExecutionJournal::fingerprint(
            $initialRequest
        );

        $sceneLock = null;
        $slotLock = null;

        $journal = null;
        $claimed = false;

        $attempts = 0;
        $remaining = null;
        $start = 0;

        $finish = function (
            string $status,
            ?InferenceFailure $error = null,
        ) use (
            $requestId,
            $requestHash,
            $initialRequest,
            &$journal,
            &$claimed,
            &$attempts,
            &$remaining,
            &$start,
        ): ExecutionReport {
            $error = $error?->normalize();

            if ($claimed && $journal !== null) {
                $report = $journal->record(
                    requestId: $requestId,
                    requestHash: $requestHash,
                    status: $status,
                    attempts: $attempts,
                    remaining: $remaining,
                    start: $start,
                    error: $error,
                );
            } else {
                $report = new ExecutionReport(
                    requestId: $requestId,
                    sceneId: $initialRequest->sceneId,
                    turnId: $initialRequest->turnId,
                    status: $status,
                    attemptsUsed: $attempts,
                    remainingInterventions: $remaining,
                    interventions: [],
                    error: $error,
                );
            }

            $this->trace(
                'finished',
                $requestId,
                $initialRequest,
                [
                    'status' => $status,
                    'attempts_used' => $attempts,
                    'remaining_interventions' => $remaining,
                    'completed_interventions' => count(
                        $report->interventions
                    ),
                    'error_code' => $error?->code,
                ]
            );

            return $report;
        };

        $finishFailure = static function (
            InferenceFailure $failure
        ) use ($finish): ExecutionReport {
            $failure = $failure->normalize();

            $status = match ($failure->code) {
                'cancelled' => 'cancelled',
                'budget_exhausted' => 'budget_exhausted',
                default => 'failed',
            };

            return $finish(
                $status,
                $failure
            );
        };

        $cancelled = fn (): bool => $this->store
            ->isCancelled($requestId);

        $finishCancelled = fn (): ExecutionReport => $finishFailure(
            InferenceFailure::normalized('cancelled')
        );

        $finishConfiguration = fn (): ExecutionReport => $finishFailure(
            InferenceFailure::normalized('configuration')
        );

        if (self::$active) {
            return $finish('reentrant');
        }

        self::$active = true;

        try {
            try {
                $routeHash = $this->validateExecution();
            } catch (LogicException) {
                return $finishConfiguration();
            }

            $this->trace(
                'requested',
                $requestId,
                $initialRequest
            );

            $sceneLock = $this->store->tryScene(
                $initialRequest->sceneId
            );

            if ($sceneLock === null) {
                return $finish('scene_busy');
            }

            /*
             * Load recovery state before taking a global
             * inference slot.
             */
            try {
                $journal = TurnExecutionJournal::open(
                    $this->store,
                    $initialRequest,
                    $routeHash
                );
            } catch (LogicException) {
                return $finishConfiguration();
            }

            /*
             * A completed request can be replayed
             * without occupying an inference slot.
             */
            if ($journal->hasReceipt($requestId)) {
                $replayed = $journal->replay(
                    $requestId,
                    $requestHash
                );

                if ($replayed === null) {
                    return $finish('duplicate_request');
                }

                $this->trace(
                    'replayed',
                    $requestId,
                    $initialRequest,
                    [
                        'status' => $replayed->status,
                    ]
                );

                return $replayed;
            }

            $slotLock = $this->store->trySlot();

            if ($slotLock === null) {
                return $finish('capacity_exhausted');
            }

            if (
                ! $this->store->claimRequest(
                    $requestId
                )
            ) {
                return $finish('duplicate_request');
            }

            $journal->start();

            $start = $journal->confirmedCount();

            $claimed = true;

            if ($cancelled()) {
                return $finishCancelled();
            }

            $remaining = $this->store->initializeBudget(
                $initialRequest->sceneId,
                $initialRequest->turnId,
                $initialRequest->remainingInterventions
            );

            $blocked = $journal->blockedFailure();

            if ($blocked !== null) {
                return $finishFailure($blocked);
            }

            if ($remaining === 0) {
                return $finishFailure(
                    InferenceFailure::normalized(
                        'budget_exhausted'
                    )
                );
            }

            while ($remaining > 0) {
                if ($cancelled()) {
                    return $finishCancelled();
                }

                /*
                 * Configuration may change in a long-lived
                 * worker. Never silently switch routes.
                 */
                try {
                    $this->assertRouteUnchanged(
                        $routeHash
                    );
                } catch (LogicException) {
                    return $finishConfiguration();
                }

                $directorRequest = $this->directorRequest(
                    $initialRequest,
                    $remaining
                );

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

                /*
                 * A pending selection survives failures
                 * and process termination.
                 */
                $decision = $journal->pendingDecision();

                $recovering = $decision !== null;

                try {
                    if ($decision === null) {
                        $decision = $this->director->decide(
                            $directorRequest
                        );
                    }

                    $decision->assertMatches(
                        $directorRequest
                    );

                    $this->validateDecision(
                        $directorRequest,
                        $decision
                    );

                    $this->validateResponseMetadata(
                        $decision->metadata
                    );
                } catch (InvalidArgumentException) {
                    return $finishFailure(
                        InferenceFailure::normalized(
                            'invalid_output'
                        )
                    );
                } catch (NarrativeTransportException $exception) {
                    return $finishFailure(
                        $exception->failure
                    );
                } catch (AiProviderException) {
                    return $finishFailure(
                        InferenceFailure::normalized(
                            'unavailable'
                        )
                    );
                } catch (LogicException) {
                    return $finishConfiguration();
                }

                if ($cancelled()) {
                    return $finishCancelled();
                }

                if ($decision->error !== null) {
                    return $finishFailure(
                        $decision->error
                    );
                }

                if ($decision->nextSpeakerProfileId === null) {
                    return $finish('waiting_for_user');
                }

                if (! $recovering) {
                    /*
                     * Persist the selected speaker
                     * before invoking the narrator.
                     */
                    $journal->select($decision);
                }

                $this->trace(
                    $recovering
                        ? 'director_recovered'
                        : 'director_decided',
                    $requestId,
                    $initialRequest,
                    [
                        'attempt' => $attempts,
                        'speaker_profile_id' => $decision->nextSpeakerProfileId,
                    ]
                );

                if ($cancelled()) {
                    return $finishCancelled();
                }

                /*
                 * Context builders receive all previously
                 * confirmed interventions, including those
                 * recovered from earlier requests.
                 */
                $narrativeRequest = $buildNarrativeRequest(
                    $directorRequest,
                    $decision,
                    $journal->responses()
                );

                if (
                    ! $narrativeRequest instanceof NarrativeRequest
                    || ! $this->matchesDecision(
                        $directorRequest,
                        $decision,
                        $narrativeRequest
                    )
                ) {
                    return $finishFailure(
                        InferenceFailure::normalized(
                            'internal_error'
                        )
                    );
                }

                try {
                    $journal->pinNarrative(
                        $narrativeRequest
                    );

                    $this->assertRouteUnchanged(
                        $routeHash
                    );
                } catch (LogicException) {
                    return $finishConfiguration();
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

                    $this->validateResponseMetadata(
                        $narrative->metadata
                    );
                } catch (InvalidArgumentException) {
                    return $finishFailure(
                        InferenceFailure::normalized(
                            'invalid_output'
                        )
                    );
                } catch (NarrativeTransportException $exception) {
                    return $finishFailure(
                        $exception->failure
                    );
                } catch (AiProviderException) {
                    return $finishFailure(
                        InferenceFailure::normalized(
                            'unavailable'
                        )
                    );
                } catch (LogicException) {
                    return $finishConfiguration();
                }

                if ($cancelled()) {
                    return $finishCancelled();
                }

                if ($narrative->error !== null) {
                    return $finishFailure(
                        $narrative->error
                    );
                }

                /*
                 * Reject a result if configuration changed
                 * while generation was running.
                 */
                try {
                    $this->assertRouteUnchanged(
                        $routeHash
                    );
                } catch (LogicException) {
                    return $finishConfiguration();
                }

                if ($cancelled()) {
                    return $finishCancelled();
                }

                /*
                 * This is the local confirmation boundary.
                 * A confirmed response is never regenerated
                 * as part of recovery.
                 */
                $journal->confirm(
                    $narrative
                );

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
             * Infrastructure failures and unexpected
             * programming errors must still fail visibly.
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

    private function validateExecution(): string
    {
        $descriptors = [];

        foreach (['director', 'narrator'] as $role) {
            $descriptor = $this->router->forRole(
                $role
            );

            if (
                $descriptor->role !== $role
                || $descriptor->driver !== 'simulated'
                || $descriptor->status !== AIModelDescriptor::SIMULATED
                || $descriptor->provider !== null
                || $descriptor->model !== null
            ) {
                throw new LogicException(
                    'AI execution requires simulation-only roles.'
                );
            }

            $descriptor->generationOptions();

            $descriptors[$role] = $descriptor;
        }

        return TurnExecutionJournal::fingerprint([
            'descriptors' => $descriptors,
            'director_gateway' => $this->gatewayIdentity(
                $this->director
            ),
            'narrator_gateway' => $this->gatewayIdentity(
                $this->narrator
            ),
        ]);
    }

    private function assertRouteUnchanged(
        string $expectedHash
    ): void {
        if (
            $this->validateExecution()
            !== $expectedHash
        ) {
            throw new LogicException(
                'AI execution route changed during recovery.'
            );
        }
    }

    private function gatewayIdentity(
        object $gateway
    ): string {
        $reflection = new ReflectionClass(
            $gateway
        );

        /*
         * Anonymous classes are used by our fixtures.
         * Use a stable source identity rather than a
         * runtime-generated anonymous class suffix.
         */
        if ($reflection->isAnonymous()) {
            return 'anonymous:'
                .$reflection->getFileName()
                .':'
                .$reflection->getStartLine();
        }

        return $gateway::class;
    }

    private function validateResponseMetadata(
        ProviderMetadata $metadata
    ): void {
        if (
            $metadata->driver !== 'simulated'
            || $metadata->provider !== null
            || $metadata->model !== null
        ) {
            throw new InvalidArgumentException(
                'AI response provider does not match the execution route.'
            );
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
