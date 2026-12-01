<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\ExecutionReport;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Exceptions\AiProviderException;
use App\Ai\Exceptions\NarrativeTransportException;
use App\Ai\Execution\AIExecutionCoordinator;
use App\Ai\Execution\FileExecutionStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Support\Ai\ExecutionHarness;
use Tests\TestCase;

final class ExecutionRecoveryTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir()
            .'/ai-recovery-test-'
            .bin2hex(random_bytes(16));

        config()->set([
            'ai_execution.directory' => $this->directory,
            'ai_execution.max_concurrent_turns' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (
                $this->directory !== ''
                && is_dir($this->directory)
            ) {
                (new Filesystem)->deleteDirectory(
                    $this->directory
                );
            }
        } finally {
            parent::tearDown();
        }
    }

    private function store(): FileExecutionStore
    {
        return new FileExecutionStore(
            $this->directory,
            2
        );
    }

    private function makeRequest(
        int $budget = 3
    ): SceneDirectorRequest {
        $base = ExecutionHarness::request(
            budget: $budget
        );

        /*
         * Both characters may be selected explicitly.
         */
        return new SceneDirectorRequest(
            sceneId: $base->sceneId,
            turnId: $base->turnId,
            userMessage: $base->userMessage,
            participants: $base->participants,
            explicitRecipientProfileIds: [2, 3],
            context: $base->context,
            maxInterventions: $base->maxInterventions,
            remainingInterventions: $base->remainingInterventions,
        );
    }

    private function encodeJson(
        mixed $value
    ): string {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    private function executeTurn(
        AIExecutionCoordinator $coordinator,
        ?SceneDirectorRequest $request = null,
        ?string $requestId = null,
    ): ExecutionReport {
        return $coordinator->execute(
            $requestId
                ?? AIExecutionCoordinator::newRequestId(),

            $request ?? $this->makeRequest(),

            ExecutionHarness::buildNarrativeRequest(...),
        );
    }

    public function test_failure_codes_follow_normalized_retry_policy(): void
    {
        foreach (InferenceFailure::CODES as $code) {
            $failure = InferenceFailure::normalized(
                $code
            );

            $this->assertSame(
                $code,
                $failure->code
            );

            $this->assertSame(
                in_array(
                    $code,
                    ['timeout', 'unavailable'],
                    true
                ),
                $failure->retryable
            );
        }

        $this->assertFalse(
            (new InferenceFailure(
                'invalid_output',
                true
            ))->normalize()->retryable
        );

        $this->assertFalse(
            InferenceFailure::normalized(
                'timeout',
                false
            )->retryable
        );
    }

    public function test_completed_request_replays_without_gateway_invocations(): void
    {
        $id = AIExecutionCoordinator::newRequestId();

        $request = $this->makeRequest(
            budget: 1
        );

        $first = $this->executeTurn(
            ExecutionHarness::make($this->store()),
            $request,
            $id
        );

        $retry = ExecutionHarness::make(
            $this->store(),

            directorCallback: function (): SceneDirectorResponse {
                $this->fail(
                    'Replayed request called director.'
                );
            },

            narratorCallback: function (): NarrativeResponse {
                $this->fail(
                    'Replayed request called narrator.'
                );
            },
        );

        $second = $this->executeTurn(
            $retry,
            $request,
            $id
        );

        $this->assertSame(
            $this->encodeJson($first),
            $this->encodeJson($second)
        );

        $this->assertSame(
            '11:20:1',
            $second->confirmedInterventions[0]['intervention_id']
        );

        $this->assertCount(
            1,
            $second->confirmedInterventions
        );

        $this->assertSame(
            '0',
            file_get_contents(
                $this->directory.'/budget-11-20.state'
            )
        );

        /*
         * Reusing the same ID with another requested
         * budget is not an identical request.
         */
        $different = $this->executeTurn(
            $retry,
            $this->makeRequest(budget: 6),
            $id
        );

        $this->assertSame(
            'duplicate_request',
            $different->status
        );

        $this->assertSame(
            [],
            $different->confirmedInterventions
        );
    }

    public function test_timeout_recovers_pending_speaker_without_regenerating_confirmed_content(): void
    {
        $directorCalls = 0;
        $speakers = [];

        $firstId = AIExecutionCoordinator::newRequestId();

        $request = $this->makeRequest();

        $firstCoordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: static function (
                SceneDirectorRequest $request
            ) use (&$directorCalls): SceneDirectorResponse {
                $directorCalls++;

                return ExecutionHarness::decision(
                    $request,
                    speakerId: $directorCalls === 1
                        ? 2
                        : 3
                );
            },

            narratorCallback: static function (
                NarrativeRequest $request
            ) use (&$speakers): NarrativeResponse {
                $speakers[] = $request->speakerProfileId;

                if ($request->speakerProfileId === 3) {
                    throw new NarrativeTransportException(
                        'timeout'
                    );
                }

                return ExecutionHarness::narrative(
                    $request
                );
            },
        );

        $first = $this->executeTurn(
            $firstCoordinator,
            $request,
            $firstId
        );

        $this->assertSame(
            'failed',
            $first->status
        );

        $this->assertSame(
            'timeout',
            $first->error->code
        );

        $this->assertTrue(
            $first->error->retryable
        );

        $this->assertSame(
            2,
            $first->attemptsUsed
        );

        $this->assertSame(
            1,
            $first->remainingInterventions
        );

        $this->assertSame(
            [2, 3],
            $speakers
        );

        $this->assertCount(
            1,
            $first->confirmedInterventions
        );

        $this->assertSame(
            2,
            $first->confirmedInterventions[0]['response']->speakerProfileId
        );

        $recoveredSpeakers = [];

        $secondCoordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: function (): SceneDirectorResponse {
                $this->fail(
                    'Recovery selected another speaker.'
                );
            },

            narratorCallback: static function (
                NarrativeRequest $request
            ) use (
                &$recoveredSpeakers
            ): NarrativeResponse {
                $recoveredSpeakers[] =
                    $request->speakerProfileId;

                return ExecutionHarness::narrative(
                    $request
                );
            },
        );

        $second = $secondCoordinator->execute(
            AIExecutionCoordinator::newRequestId(),
            $request,

            function (
                SceneDirectorRequest $request,
                SceneDirectorResponse $decision,
                array $completed,
            ): NarrativeRequest {
                $this->assertCount(
                    1,
                    $completed
                );

                $this->assertSame(
                    2,
                    $completed[0]->speakerProfileId
                );

                $this->assertSame(
                    3,
                    $decision->nextSpeakerProfileId
                );

                return ExecutionHarness::buildNarrativeRequest(
                    $request,
                    $decision,
                    $completed
                );
            }
        );

        $this->assertSame(
            [3],
            $recoveredSpeakers
        );

        $this->assertSame(
            2,
            $directorCalls
        );

        $this->assertSame(
            'budget_exhausted',
            $second->status
        );

        $this->assertNull(
            $second->error
        );

        $this->assertSame(
            1,
            $second->attemptsUsed
        );

        $this->assertCount(
            1,
            $second->interventions
        );

        $this->assertCount(
            2,
            $second->confirmedInterventions
        );

        $this->assertSame(
            ['11:20:1', '11:20:2'],
            array_column(
                $second->confirmedInterventions,
                'intervention_id'
            )
        );

        $this->assertSame(
            $this->encodeJson(
                $first->confirmedInterventions[0]
            ),
            $this->encodeJson(
                $second->confirmedInterventions[0]
            )
        );

        /*
         * The old receipt remains a snapshot of its
         * original result, not the newer turn state.
         */
        $replayed = $this->executeTurn(
            $secondCoordinator,
            $request,
            $firstId
        );

        $this->assertSame(
            $this->encodeJson($first),
            $this->encodeJson($replayed)
        );
    }

    public function test_unavailable_director_can_be_retried_before_speaker_selection(): void
    {
        $first = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                directorCallback: static function (): SceneDirectorResponse {
                    throw new AiProviderException(
                        'Synthetic private provider secret.'
                    );
                },
            ),
            $this->makeRequest(budget: 2)
        );

        $this->assertSame(
            'unavailable',
            $first->error->code
        );

        $this->assertTrue(
            $first->error->retryable
        );

        $this->assertSame(
            1,
            $first->remainingInterventions
        );

        $this->assertStringNotContainsString(
            'Synthetic private provider secret.',
            $this->encodeJson($first)
        );

        $second = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                directorCallback: static fn (
                    SceneDirectorRequest $request
                ): SceneDirectorResponse => ExecutionHarness::decision(
                    $request,
                    speakerId: 3
                ),
            ),
            $this->makeRequest(budget: 2)
        );

        $this->assertCount(
            1,
            $second->interventions
        );

        $this->assertSame(
            3,
            $second->interventions[0]->speakerProfileId
        );

        $this->assertSame(
            0,
            $second->remainingInterventions
        );
    }

    public function test_non_retryable_failure_blocks_further_turn_execution(): void
    {
        $first = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                narratorCallback: static function (
                    NarrativeRequest $request
                ): NarrativeResponse {
                    return new NarrativeResponse(
                        sceneId: $request->sceneId,
                        turnId: $request->turnId,
                        speakerProfileId: $request->speakerProfileId,
                        segments: [],
                        metadata: new ProviderMetadata(
                            'simulated'
                        ),
                        error: new InferenceFailure(
                            'invalid_output',
                            true
                        ),
                    );
                },
            )
        );

        $this->assertSame(
            'invalid_output',
            $first->error->code
        );

        $this->assertFalse(
            $first->error->retryable
        );

        $this->assertSame(
            2,
            $first->remainingInterventions
        );

        $second = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                directorCallback: function (): SceneDirectorResponse {
                    $this->fail(
                        'Blocked turn called director.'
                    );
                },

                narratorCallback: function (): NarrativeResponse {
                    $this->fail(
                        'Blocked turn called narrator.'
                    );
                },
            )
        );

        $this->assertSame(
            'failed',
            $second->status
        );

        $this->assertSame(
            'invalid_output',
            $second->error->code
        );

        $this->assertSame(
            0,
            $second->attemptsUsed
        );

        $this->assertSame(
            2,
            $second->remainingInterventions
        );
    }

    public function test_cancellation_preserves_confirmed_interventions(): void
    {
        $store = $this->store();

        $id = AIExecutionCoordinator::newRequestId();

        $calls = 0;

        $coordinator = ExecutionHarness::make(
            $store,

            narratorCallback: static function (
                NarrativeRequest $request
            ) use (
                $store,
                $id,
                &$calls,
            ): NarrativeResponse {
                $calls++;

                if ($calls === 2) {
                    $store->cancel($id);
                }

                return ExecutionHarness::narrative(
                    $request
                );
            },
        );

        $first = $this->executeTurn(
            $coordinator,
            requestId: $id
        );

        $this->assertSame(
            'cancelled',
            $first->status
        );

        $this->assertSame(
            2,
            $first->attemptsUsed
        );

        $this->assertCount(
            1,
            $first->interventions
        );

        $this->assertCount(
            1,
            $first->confirmedInterventions
        );

        $second = $this->executeTurn(
            ExecutionHarness::make($this->store())
        );

        $this->assertSame(
            'cancelled',
            $second->status
        );

        $this->assertSame(
            0,
            $second->attemptsUsed
        );

        $this->assertSame(
            [],
            $second->interventions
        );

        $this->assertSame(
            $this->encodeJson(
                $first->confirmedInterventions
            ),
            $this->encodeJson(
                $second->confirmedInterventions
            )
        );
    }

    public function test_retry_without_budget_cannot_refill_or_invoke_gateways(): void
    {
        $first = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                narratorCallback: static function (): NarrativeResponse {
                    throw new NarrativeTransportException(
                        'timeout'
                    );
                },
            ),
            $this->makeRequest(budget: 1)
        );

        $this->assertSame(
            'timeout',
            $first->error->code
        );

        $this->assertSame(
            0,
            $first->remainingInterventions
        );

        $second = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                directorCallback: function (): SceneDirectorResponse {
                    $this->fail(
                        'Exhausted budget called director.'
                    );
                },

                narratorCallback: function (): NarrativeResponse {
                    $this->fail(
                        'Exhausted budget called narrator.'
                    );
                },
            ),
            $this->makeRequest(budget: 6)
        );

        $this->assertSame(
            'budget_exhausted',
            $second->status
        );

        $this->assertSame(
            'budget_exhausted',
            $second->error->code
        );

        $this->assertFalse(
            $second->error->retryable
        );

        $this->assertSame(
            0,
            $second->attemptsUsed
        );
    }

    public function test_changed_role_configuration_prevents_turn_recovery(): void
    {
        Http::fake();

        config()->set(
            'ai_roles.enabled',
            true
        );

        $request = $this->makeRequest(
            budget: 1
        );

        $first = $this->executeTurn(
            app(AIExecutionCoordinator::class),
            $request
        );

        $this->assertCount(
            1,
            $first->interventions
        );

        config()->set(
            'ai_roles.narrator.timeout',
            121
        );

        $second = $this->executeTurn(
            app(AIExecutionCoordinator::class),
            $request
        );

        $this->assertSame(
            'failed',
            $second->status
        );

        $this->assertSame(
            'configuration',
            $second->error->code
        );

        $this->assertSame(
            0,
            $second->attemptsUsed
        );

        $this->assertSame(
            [],
            $second->interventions
        );

        Http::assertNothingSent();
    }

    public function test_pending_narrative_context_cannot_change_during_retry(): void
    {
        $first = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                narratorCallback: static function (): NarrativeResponse {
                    throw new NarrativeTransportException(
                        'timeout'
                    );
                },
            )
        );

        $this->assertSame(
            'timeout',
            $first->error->code
        );

        $retry = ExecutionHarness::make(
            $this->store(),

            directorCallback: function (): SceneDirectorResponse {
                $this->fail(
                    'Recovery called director.'
                );
            },

            narratorCallback: function (): NarrativeResponse {
                $this->fail(
                    'Changed context reached narrator.'
                );
            },
        );

        $second = $retry->execute(
            AIExecutionCoordinator::newRequestId(),

            $this->makeRequest(),

            static function (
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
                        ['Unexpected changed context.']
                    ),
                    remainingInterventions: $request->remainingInterventions,
                );
            },
        );

        $this->assertSame(
            'configuration',
            $second->error->code
        );

        $this->assertSame(
            [],
            $second->interventions
        );

        $this->assertSame(
            1,
            $second->remainingInterventions
        );

        /*
         * Restoring the authorized original request
         * permits an explicit recovery.
         */
        $third = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                directorCallback: function (): SceneDirectorResponse {
                    $this->fail(
                        'Recovery replaced pending speaker.'
                    );
                },
            )
        );

        $this->assertNull(
            $third->error
        );

        $this->assertCount(
            1,
            $third->interventions
        );

        $this->assertSame(
            2,
            $third->interventions[0]->speakerProfileId
        );
    }

    public function test_recovery_preserves_confirmation_after_unexpected_abort(): void
    {
        $logger = $this->createMock(
            LoggerInterface::class
        );

        $logger->expects($this->atLeastOnce())
            ->method('info')
            ->willReturnCallback(
                static function (
                    $message,
                    array $context = [],
                ): void {
                    if (
                        $message === 'ai.execution.narrative_completed'
                    ) {
                        throw new RuntimeException(
                            'Synthetic abort after confirmation.'
                        );
                    }
                }
            );

        $id = AIExecutionCoordinator::newRequestId();

        $request = $this->makeRequest();

        $coordinator = ExecutionHarness::make(
            $this->store(),

            narratorCallback: static function (
                NarrativeRequest $request
            ): NarrativeResponse {
                return new NarrativeResponse(
                    sceneId: $request->sceneId,
                    turnId: $request->turnId,
                    speakerProfileId: $request->speakerProfileId,
                    segments: [
                        new NarrativeSegment(
                            'dialogue',
                            'Previously confirmed unique message.'
                        ),
                    ],
                    metadata: new ProviderMetadata(
                        'simulated'
                    ),
                );
            },

            logger: $logger,
        );

        try {
            $this->executeTurn(
                $coordinator,
                $request,
                $id
            );

            $this->fail(
                'Unexpected abort was hidden.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Synthetic abort after confirmation.',
                $exception->getMessage()
            );
        }

        $recovery = ExecutionHarness::make(
            $this->store()
        );

        /*
         * The aborted request has no final receipt.
         * Its ID remains claimed.
         */
        $repeated = $this->executeTurn(
            $recovery,
            $request,
            $id
        );

        $this->assertSame(
            'duplicate_request',
            $repeated->status
        );

        $recovered = $this->executeTurn(
            $recovery,
            $request
        );

        $this->assertSame(
            2,
            $recovered->attemptsUsed
        );

        $this->assertCount(
            2,
            $recovered->interventions
        );

        $this->assertCount(
            3,
            $recovered->confirmedInterventions
        );

        $this->assertSame(
            ['11:20:1', '11:20:2', '11:20:3'],
            array_column(
                $recovered->confirmedInterventions,
                'intervention_id'
            )
        );

        $this->assertSame(
            'Previously confirmed unique message.',
            $recovered->confirmedInterventions[0]['response']->segments[0]->text
        );

        $this->assertSame(
            0,
            $recovered->remainingInterventions
        );
    }

    public function test_unexpected_provider_metadata_is_rejected(): void
    {
        $report = $this->executeTurn(
            ExecutionHarness::make(
                $this->store(),

                narratorCallback: static function (
                    NarrativeRequest $request
                ): NarrativeResponse {
                    return new NarrativeResponse(
                        sceneId: $request->sceneId,
                        turnId: $request->turnId,
                        speakerProfileId: $request->speakerProfileId,
                        segments: [
                            new NarrativeSegment(
                                'dialogue',
                                'Unexpected provider response.'
                            ),
                        ],
                        metadata: new ProviderMetadata(
                            driver: 'laravel',
                            provider: 'fixture-provider',
                            model: 'fixture/other-model',
                        ),
                    );
                },
            )
        );

        $this->assertSame(
            'invalid_output',
            $report->error->code
        );

        $this->assertSame(
            [],
            $report->interventions
        );

        $this->assertSame(
            [],
            $report->confirmedInterventions
        );
    }

    public function test_corrupted_journal_is_not_reset_or_regenerated(): void
    {
        $request = $this->makeRequest(
            budget: 1
        );

        $first = $this->executeTurn(
            ExecutionHarness::make($this->store()),
            $request
        );

        $this->assertCount(
            1,
            $first->confirmedInterventions
        );

        $path = $this->directory
            .'/journal-11-20.json';

        file_put_contents(
            $path,
            '{"corrupted":'
        );

        $retry = ExecutionHarness::make(
            $this->store(),

            directorCallback: function (): SceneDirectorResponse {
                $this->fail(
                    'Corrupted journal called director.'
                );
            },
        );

        try {
            $this->executeTurn(
                $retry,
                $request
            );

            $this->fail(
                'Corrupted journal was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'AI execution journal is corrupted.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            '{"corrupted":',
            file_get_contents($path)
        );
    }
}
