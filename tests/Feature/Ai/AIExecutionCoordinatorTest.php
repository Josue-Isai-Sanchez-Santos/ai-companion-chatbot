<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\DTOs\ExecutionReport;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Execution\AIExecutionCoordinator;
use App\Ai\Execution\FileExecutionStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\Ai\ExecutionHarness;
use Tests\TestCase;

final class AIExecutionCoordinatorTest extends TestCase
{
    private string $directory = '';

    /**
     * @var list<Process>
     */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir()
            .'/ai-execution-test-'
            .bin2hex(random_bytes(16));

        config()->set([
            'ai_execution.directory' => $this->directory,
            'ai_execution.max_concurrent_turns' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop(0);
                }
            }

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

    private function store(
        int $capacity = 2
    ): FileExecutionStore {
        return new FileExecutionStore(
            $this->directory,
            $capacity
        );
    }

    private function runTurn(
        AIExecutionCoordinator $coordinator,
        int $sceneId = 11,
        int $turnId = 20,
        int $budget = 3,
        ?string $requestId = null,
    ): ExecutionReport {
        return $coordinator->execute(
            $requestId
                ?? AIExecutionCoordinator::newRequestId(),

            ExecutionHarness::request(
                sceneId: $sceneId,
                turnId: $turnId,
                budget: $budget,
            ),

            ExecutionHarness::buildNarrativeRequest(...),
        );
    }

    private function startWorker(
        int $sceneId,
        string $requestId,
        int $capacity = 2,
    ): Process {
        $worker = new Process(
            [
                PHP_BINARY,
                base_path(
                    'tests/Fixtures/Ai/execution-worker.php'
                ),
                $this->directory,
                (string) $capacity,
                (string) $sceneId,
                $requestId,
            ],
            base_path(),
            null,
            null,
            25,
        );

        $this->workers[] = $worker;

        $worker->start();

        $readyFile = $this->directory
            ."/ready-{$requestId}";

        $deadline = hrtime(true)
            + 8_000_000_000;

        while (true) {
            clearstatcache(
                true,
                $readyFile
            );

            if (is_file($readyFile)) {
                return $worker;
            }

            if (! $worker->isRunning()) {
                $this->fail(
                    'Worker terminated before acquiring locks: '
                    .$worker->getErrorOutput()
                );
            }

            if (hrtime(true) >= $deadline) {
                $this->fail(
                    'Worker did not signal readiness.'
                );
            }

            usleep(10000);
        }
    }

    private function finishWorker(
        Process $worker,
        string $requestId,
    ): array {
        $this->assertSame(
            7,
            file_put_contents(
                $this->directory
                    ."/release-{$requestId}",
                'release'
            )
        );

        $worker->wait();

        $this->assertSame(
            0,
            $worker->getExitCode(),
            $worker->getErrorOutput()
        );

        return json_decode(
            $worker->getOutput(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    public function test_container_resolves_coordinator_with_simulated_gateways(): void
    {
        Http::fake();

        config()->set(
            'ai_roles.enabled',
            true
        );

        $coordinator = app(
            AIExecutionCoordinator::class
        );

        $report = $this->runTurn(
            $coordinator,
            budget: 1
        );

        $this->assertSame(
            'budget_exhausted',
            $report->status
        );

        $this->assertSame(
            1,
            $report->attemptsUsed
        );

        $this->assertCount(
            1,
            $report->interventions
        );

        $this->assertSame(
            'simulated',
            $report->interventions[0]->metadata->driver
        );

        Http::assertNothingSent();
    }

    public function test_disabled_v2_does_not_consume_budget(): void
    {
        config()->set(
            'ai_roles.enabled',
            false
        );

        $coordinator = app(
            AIExecutionCoordinator::class
        );

        $report = $this->runTurn(
            $coordinator
        );

        $this->assertSame(
            'failed',
            $report->status
        );

        $this->assertSame(
            'configuration',
            $report->error->code
        );

        $this->assertFalse(
            $report->error->retryable
        );

        $this->assertSame(
            0,
            $report->attemptsUsed
        );

        $this->assertSame(
            [],
            $report->interventions
        );

        $this->assertSame(
            [],
            glob(
                $this->directory.'/budget-*.state'
            )
        );
    }

    public function test_budget_bounds_director_and_narrator_invocations(): void
    {
        $directorBudgets = [];
        $narratorBudgets = [];

        $coordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: static function (
                SceneDirectorRequest $request
            ) use (&$directorBudgets): SceneDirectorResponse {
                $directorBudgets[] =
                    $request->remainingInterventions;

                return ExecutionHarness::decision(
                    $request
                );
            },

            narratorCallback: static function (
                NarrativeRequest $request
            ) use (&$narratorBudgets): NarrativeResponse {
                $narratorBudgets[] =
                    $request->remainingInterventions;

                return ExecutionHarness::narrative(
                    $request
                );
            },
        );

        $report = $this->runTurn(
            $coordinator
        );

        $this->assertSame(
            [3, 2, 1],
            $directorBudgets
        );

        $this->assertSame(
            [3, 2, 1],
            $narratorBudgets
        );

        $this->assertSame(
            3,
            $report->attemptsUsed
        );

        $this->assertSame(
            0,
            $report->remainingInterventions
        );

        $this->assertCount(
            3,
            $report->interventions
        );

        $this->assertSame(
            'budget_exhausted',
            $report->status
        );
    }

    public function test_budget_survives_pause_and_cannot_be_refilled(): void
    {
        $firstCoordinator = ExecutionHarness::make(
            $this->store(),
            directorCallback: ExecutionHarness::pause(...),
        );

        $first = $this->runTurn(
            $firstCoordinator
        );

        $this->assertSame(
            'waiting_for_user',
            $first->status
        );

        $this->assertSame(
            1,
            $first->attemptsUsed
        );

        $this->assertSame(
            2,
            $first->remainingInterventions
        );

        $this->assertSame(
            [],
            $first->interventions
        );

        /*
         * A new coordinator and a larger requested
         * budget must not refill the original turn.
         */
        $secondCoordinator = ExecutionHarness::make(
            $this->store()
        );

        $second = $this->runTurn(
            $secondCoordinator,
            budget: 6
        );

        $this->assertSame(
            2,
            $second->attemptsUsed
        );

        $this->assertCount(
            2,
            $second->interventions
        );

        $this->assertSame(
            0,
            $second->remainingInterventions
        );

        $third = $this->runTurn(
            $secondCoordinator,
            budget: 6
        );

        $this->assertSame(
            'budget_exhausted',
            $third->status
        );

        $this->assertSame(
            0,
            $third->attemptsUsed
        );

        $this->assertSame(
            [],
            $third->interventions
        );
    }

    public function test_request_ids_cannot_be_replayed(): void
    {
        $coordinator = ExecutionHarness::make(
            $this->store()
        );

        $id = AIExecutionCoordinator::newRequestId();

        $first = $this->runTurn(
            $coordinator,
            budget: 1,
            requestId: $id,
        );

        $this->assertSame(
            $id,
            $first->requestId
        );

        foreach ([11, 12] as $sceneId) {
            $repeated = $this->runTurn(
                $coordinator,
                sceneId: $sceneId,
                requestId: $id,
            );

            $this->assertSame(
                'duplicate_request',
                $repeated->status
            );

            $this->assertSame(
                0,
                $repeated->attemptsUsed
            );
        }
    }

    public function test_cancellation_before_execution_consumes_no_budget(): void
    {
        $coordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: function (): SceneDirectorResponse {
                $this->fail(
                    'Cancelled request called director.'
                );
            },
        );

        $id = AIExecutionCoordinator::newRequestId();

        $coordinator->cancel($id);
        $coordinator->cancel($id);

        $report = $this->runTurn(
            $coordinator,
            requestId: $id,
        );

        $this->assertSame(
            'cancelled',
            $report->status
        );

        $this->assertSame(
            0,
            $report->attemptsUsed
        );

        $this->assertSame(
            'cancelled',
            $report->error->code
        );

        $this->assertSame(
            [],
            $report->interventions
        );

        $this->assertSame(
            [],
            glob(
                $this->directory.'/budget-*.state'
            )
        );
    }

    public function test_cancellation_during_narration_discards_response(): void
    {
        $store = $this->store();

        $id = AIExecutionCoordinator::newRequestId();

        $coordinator = ExecutionHarness::make(
            $store,

            narratorCallback: static function (
                NarrativeRequest $request
            ) use ($store, $id): NarrativeResponse {
                $store->cancel($id);

                return ExecutionHarness::narrative(
                    $request
                );
            }
        );

        $report = $this->runTurn(
            $coordinator,
            requestId: $id,
        );

        $this->assertSame(
            'cancelled',
            $report->status
        );

        $this->assertSame(
            1,
            $report->attemptsUsed
        );

        $this->assertSame(
            2,
            $report->remainingInterventions
        );

        $this->assertSame(
            [],
            $report->interventions
        );
    }

    public function test_recursive_invocation_is_rejected_across_instances(): void
    {
        $store = $this->store();

        $otherCoordinator = ExecutionHarness::make(
            $store
        );

        $nested = null;

        $coordinator = ExecutionHarness::make(
            $store,

            directorCallback: function (
                SceneDirectorRequest $request
            ) use (
                $otherCoordinator,
                &$nested,
            ): SceneDirectorResponse {
                $nested = $this->runTurn(
                    $otherCoordinator,
                    sceneId: 12,
                    budget: 1,
                );

                return ExecutionHarness::decision(
                    $request
                );
            }
        );

        $outer = $this->runTurn(
            $coordinator,
            budget: 1
        );

        $this->assertSame(
            'reentrant',
            $nested->status
        );

        $this->assertSame(
            0,
            $nested->attemptsUsed
        );

        $this->assertCount(
            1,
            $outer->interventions
        );

        $later = $this->runTurn(
            $otherCoordinator,
            sceneId: 12,
            budget: 1,
        );

        $this->assertCount(
            1,
            $later->interventions
        );
    }

    public function test_invalid_director_and_narrator_responses_are_rejected(): void
    {
        $director = ExecutionHarness::make(
            $this->store(),

            directorCallback: static fn (
                SceneDirectorRequest $request
            ): SceneDirectorResponse => ExecutionHarness::decision(
                $request,
                speakerId: 3
            ),

            narratorCallback: function (): NarrativeResponse {
                $this->fail(
                    'Invalid director decision reached narrator.'
                );
            },
        );

        $first = $this->runTurn(
            $director
        );

        $this->assertSame(
            'failed',
            $first->status
        );

        $this->assertSame(
            'invalid_output',
            $first->error->code
        );

        $this->assertSame(
            [],
            $first->interventions
        );

        $narrator = ExecutionHarness::make(
            $this->store(),

            narratorCallback: static fn (
                NarrativeRequest $request
            ): NarrativeResponse => ExecutionHarness::narrative(
                $request,
                speakerId: 3
            ),
        );

        $second = $this->runTurn(
            $narrator,
            turnId: 21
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
            [],
            $second->interventions
        );
    }

    public function test_request_builder_cannot_change_selected_speaker(): void
    {
        $coordinator = ExecutionHarness::make(
            $this->store(),

            narratorCallback: function (): NarrativeResponse {
                $this->fail(
                    'Invalid narrative request reached narrator.'
                );
            },
        );

        $report = $coordinator->execute(
            AIExecutionCoordinator::newRequestId(),

            ExecutionHarness::request(),

            static function (
                SceneDirectorRequest $request,
                SceneDirectorResponse $decision,
                array $completed,
            ): NarrativeRequest {
                return ExecutionHarness::buildNarrativeRequest(
                    $request,
                    ExecutionHarness::decision(
                        $request,
                        speakerId: 3
                    ),
                    $completed
                );
            },
        );

        $this->assertSame(
            'failed',
            $report->status
        );

        $this->assertSame(
            'internal_error',
            $report->error->code
        );

        $this->assertSame(
            [],
            $report->interventions
        );
    }

    public function test_typed_gateway_failure_stops_execution(): void
    {
        $coordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: static function (
                SceneDirectorRequest $request
            ): SceneDirectorResponse {
                return new SceneDirectorResponse(
                    sceneId: $request->sceneId,
                    turnId: $request->turnId,
                    nextSpeakerProfileId: null,
                    reason: null,
                    continueScene: false,
                    requiresUserInput: false,
                    metadata: new ProviderMetadata(
                        'simulated'
                    ),
                    error: new InferenceFailure(
                        'timeout',
                        true
                    ),
                );
            },

            narratorCallback: function (): NarrativeResponse {
                $this->fail(
                    'Failed director called narrator.'
                );
            },
        );

        $report = $this->runTurn(
            $coordinator
        );

        $this->assertSame(
            'failed',
            $report->status
        );

        $this->assertSame(
            'timeout',
            $report->error->code
        );

        $this->assertTrue(
            $report->error->retryable
        );

        $this->assertSame(
            1,
            $report->attemptsUsed
        );

        $this->assertSame(
            2,
            $report->remainingInterventions
        );

        $this->assertSame(
            [],
            $report->interventions
        );
    }

    public function test_unexpected_exception_releases_locks_without_refilling_budget(): void
    {
        $coordinator = ExecutionHarness::make(
            $this->store(),

            directorCallback: static function (): SceneDirectorResponse {
                throw new RuntimeException(
                    'Synthetic unexpected failure.'
                );
            },
        );

        try {
            $this->runTurn(
                $coordinator
            );

            $this->fail(
                'Unexpected failure was hidden.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Synthetic unexpected failure.',
                $exception->getMessage()
            );
        }

        $newCoordinator = ExecutionHarness::make(
            $this->store()
        );

        $report = $this->runTurn(
            $newCoordinator
        );

        $this->assertSame(
            'budget_exhausted',
            $report->status
        );

        $this->assertSame(
            2,
            $report->attemptsUsed
        );

        $this->assertCount(
            2,
            $report->interventions
        );
    }

    public function test_execution_trace_contains_ids_but_not_private_content(): void
    {
        $events = [];

        $logger = $this->createMock(
            LoggerInterface::class
        );

        $logger->expects($this->exactly(5))
            ->method('info')
            ->willReturnCallback(
                static function (
                    $message,
                    array $context = [],
                ) use (&$events): void {
                    $events[] = [
                        'message' => (string) $message,
                        'context' => $context,
                    ];
                }
            );

        $coordinator = ExecutionHarness::make(
            $this->store(),
            logger: $logger
        );

        $report = $this->runTurn(
            $coordinator,
            budget: 1
        );

        $this->assertMatchesRegularExpression(
            '/\A[a-f0-9]{32}\z/',
            $report->requestId
        );

        $this->assertSame(
            [
                'ai.execution.requested',
                'ai.execution.budget_reserved',
                'ai.execution.director_decided',
                'ai.execution.narrative_completed',
                'ai.execution.finished',
            ],
            array_column(
                $events,
                'message'
            )
        );

        foreach ($events as $event) {
            $this->assertSame(
                $report->requestId,
                $event['context']['request_id']
            );

            $this->assertSame(
                11,
                $event['context']['scene_id']
            );

            $this->assertSame(
                20,
                $event['context']['turn_id']
            );
        }

        $serialized = json_encode(
            $events,
            JSON_THROW_ON_ERROR
        );

        $this->assertStringNotContainsString(
            'Synthetic private',
            $serialized
        );

        $this->assertStringNotContainsString(
            'Synthetic narrative response',
            $serialized
        );
    }

    public function test_parallel_workers_respect_scene_exclusion_and_global_capacity(): void
    {
        $firstId = AIExecutionCoordinator::newRequestId();

        $secondId = AIExecutionCoordinator::newRequestId();

        $thirdId = AIExecutionCoordinator::newRequestId();

        $firstWorker = $this->startWorker(
            11,
            $firstId,
            capacity: 2,
        );

        $secondWorker = $this->startWorker(
            12,
            $secondId,
            capacity: 2,
        );

        $coordinator = ExecutionHarness::make(
            $this->store(2)
        );

        /*
         * A different turn in the same scene
         * is also excluded.
         */
        $sameScene = $this->runTurn(
            $coordinator,
            sceneId: 11,
            turnId: 21,
        );

        $this->assertSame(
            'scene_busy',
            $sameScene->status
        );

        $this->assertSame(
            0,
            $sameScene->attemptsUsed
        );

        $otherScene = $this->runTurn(
            $coordinator,
            sceneId: 13,
            budget: 1,
            requestId: $thirdId,
        );

        $this->assertSame(
            'capacity_exhausted',
            $otherScene->status
        );

        $this->assertSame(
            0,
            $otherScene->attemptsUsed
        );

        $firstReport = $this->finishWorker(
            $firstWorker,
            $firstId
        );

        $this->assertSame(
            'budget_exhausted',
            $firstReport['status']
        );

        $replayed = $this->runTurn(
            $coordinator,
            sceneId: 11,
            budget: 1,
            requestId: $firstId,
        );

        $this->assertSame(
            $firstReport,
            json_decode(
                json_encode(
                    $replayed,
                    JSON_THROW_ON_ERROR
                ),
                true,
                512,
                JSON_THROW_ON_ERROR
            )
        );

        /*
         * Capacity rejection does not claim an ID.
         * Once a slot is freed, the same request can run.
         */
        $accepted = $this->runTurn(
            $coordinator,
            sceneId: 13,
            budget: 1,
            requestId: $thirdId,
        );

        $this->assertSame(
            'budget_exhausted',
            $accepted->status
        );

        $this->assertCount(
            1,
            $accepted->interventions
        );

        $secondReport = $this->finishWorker(
            $secondWorker,
            $secondId
        );

        $this->assertSame(
            'budget_exhausted',
            $secondReport['status']
        );
    }

    public function test_parallel_cancellation_stops_worker_before_narration(): void
    {
        $id = AIExecutionCoordinator::newRequestId();

        $worker = $this->startWorker(
            11,
            $id,
            capacity: 1,
        );

        $coordinator = ExecutionHarness::make(
            $this->store(1)
        );

        /*
         * Cancel from the PHPUnit process while
         * the worker is still inside its director.
         */
        $coordinator->cancel(
            $id
        );

        $report = $this->finishWorker(
            $worker,
            $id
        );

        $this->assertFileDoesNotExist(
            $this->directory."/narrator-{$id}"
        );

        $this->assertSame(
            $id,
            $report['request_id']
        );

        $this->assertSame(
            'cancelled',
            $report['status']
        );

        $this->assertSame(
            'cancelled',
            $report['error']['code']
        );

        $this->assertSame(
            1,
            $report['attempts_used']
        );

        $this->assertSame(
            [],
            $report['interventions']
        );

        $later = $this->runTurn(
            $coordinator,
            sceneId: 11,
            turnId: 21,
            budget: 1,
        );

        $this->assertCount(
            1,
            $later->interventions
        );
    }

    public function test_terminated_worker_releases_locks_and_preserves_reserved_budget(): void
    {
        $id = AIExecutionCoordinator::newRequestId();

        $worker = $this->startWorker(
            11,
            $id,
            capacity: 1,
        );

        /*
         * Stop the worker before it can return
         * its director response.
         */
        $worker->stop(0);

        $this->assertFalse(
            $worker->isRunning()
        );

        $coordinator = ExecutionHarness::make(
            $this->store(1)
        );

        $sameTurn = $this->runTurn(
            $coordinator,
            sceneId: 11,
            turnId: 20,
            budget: 1,
        );

        $this->assertSame(
            'budget_exhausted',
            $sameTurn->status
        );

        $this->assertSame(
            0,
            $sameTurn->attemptsUsed
        );

        $nextTurn = $this->runTurn(
            $coordinator,
            sceneId: 11,
            turnId: 21,
            budget: 1,
        );

        $this->assertCount(
            1,
            $nextTurn->interventions
        );
    }

    public function test_corrupted_budget_is_rejected_instead_of_reset(): void
    {
        $store = $this->store();

        file_put_contents(
            $this->directory.'/budget-11-20.state',
            'corrupted'
        );

        $coordinator = ExecutionHarness::make(
            $store
        );

        try {
            $this->runTurn(
                $coordinator
            );

            $this->fail(
                'Corrupted budget was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'AI execution budget is invalid or corrupted.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            'corrupted',
            file_get_contents(
                $this->directory.'/budget-11-20.state'
            )
        );

        $next = $this->runTurn(
            $coordinator,
            turnId: 21,
            budget: 1,
        );

        $this->assertCount(
            1,
            $next->interventions
        );
    }

    public function test_invalid_capacity_and_request_ids_are_rejected(): void
    {
        foreach ([0, 17, true, 'invalid'] as $capacity) {
            try {
                new FileExecutionStore(
                    $this->directory,
                    $capacity
                );

                $this->fail(
                    'Invalid capacity was accepted.'
                );
            } catch (LogicException $exception) {
                $this->assertSame(
                    'AI execution capacity must be between 1 and 16.',
                    $exception->getMessage()
                );
            }
        }

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Invalid AI execution request ID.'
        );

        FileExecutionStore::validateRequestId(
            '../invalid-request'
        );
    }
}
