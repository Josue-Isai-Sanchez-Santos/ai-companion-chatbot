<?php

namespace Tests\Feature\Ai;

use App\Ai\Contracts\EmbeddingGateway;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneParticipant;
use App\Ai\Gateways\SimulatedEmbeddingGateway;
use App\Ai\Gateways\SimulatedNarrativeGateway;
use App\Ai\Gateways\SimulatedSceneDirectorGateway;
use App\Ai\Simulation\SimulationFixture;
use App\Ai\Simulation\SimulationScenario;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class SimulatedGatewaysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set(
            'ai_roles.enabled',
            true
        );
    }

    private function participants(): array
    {
        return [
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

            new SceneParticipant(
                4,
                'Elena',
                false
            ),
        ];
    }

    private function directorRequest(
        array $explicit = [],
        int $remaining = 3,
        ?array $participants = null
    ): SceneDirectorRequest {
        return new SceneDirectorRequest(
            sceneId: 11,
            turnId: 20,
            userMessage: 'Quiero escuchar sus opiniones.',
            participants: $participants ?? $this->participants(),
            explicitRecipientProfileIds: $explicit,
            context: new AuthorizedSceneContext(
                11,
                'director',
                null,
                ['Los personajes están reunidos.']
            ),
            maxInterventions: 3,
            remainingInterventions: $remaining,
        );
    }

    private function narrativeRequest(
        int $profileId = 2
    ): NarrativeRequest {
        return new NarrativeRequest(
            sceneId: 11,
            turnId: 20,
            speakerProfileId: $profileId,
            userMessage: '¿Qué opinas?',
            participants: $this->participants(),
            recipientProfileIds: [],
            context: new AuthorizedSceneContext(
                11,
                'participant',
                $profileId,
                []
            ),
            remainingInterventions: 3,
        );
    }

    private function useFixture(
        SimulationFixture $fixture
    ): void {
        $this->app->instance(
            SimulationFixture::class,
            $fixture
        );
    }

    /**
     * @return list<array{SimulationScenario, string, bool, int}>
     */
    private function failureCases(): array
    {
        return [
            [
                SimulationScenario::Incomplete,
                'invalid_output',
                true,
                1,
            ],
            [
                SimulationScenario::Corrupt,
                'invalid_output',
                false,
                0,
            ],
            [
                SimulationScenario::Cancelled,
                'cancelled',
                false,
                1,
            ],
            [
                SimulationScenario::Timeout,
                'timeout',
                true,
                0,
            ],
        ];
    }

    public function test_container_resolves_simulated_gateways(): void
    {
        $this->assertInstanceOf(
            SimulatedSceneDirectorGateway::class,
            app(SceneDirectorGateway::class)
        );

        $this->assertInstanceOf(
            SimulatedNarrativeGateway::class,
            app(NarrativeGateway::class)
        );

        $this->assertInstanceOf(
            SimulatedEmbeddingGateway::class,
            app(EmbeddingGateway::class)
        );
    }

    public function test_director_is_deterministic_with_same_fixture(): void
    {
        $this->useFixture(
            new SimulationFixture(
                speakerOrder: [3, 2]
            )
        );

        $request = $this->directorRequest();

        $director = app(
            SceneDirectorGateway::class
        );

        $first = $director->decide($request);
        $second = $director->decide($request);

        $this->assertSame(
            3,
            $first->nextSpeakerProfileId
        );

        $this->assertSame(
            'scene_flow',
            $first->reason
        );

        $this->assertSame(
            json_encode($first, JSON_THROW_ON_ERROR),
            json_encode($second, JSON_THROW_ON_ERROR)
        );

        $this->assertSame(
            'simulated',
            $first->metadata->driver
        );
    }

    public function test_explicit_recipient_overrides_fixture_order(): void
    {
        $this->useFixture(
            new SimulationFixture(
                speakerOrder: [3, 2]
            )
        );

        $response = app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest(
                    explicit: [2]
                )
            );

        $this->assertSame(
            2,
            $response->nextSpeakerProfileId
        );

        $this->assertSame(
            'explicit_address',
            $response->reason
        );
    }

    public function test_absent_explicit_recipient_does_not_redirect(): void
    {
        $response = app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest(
                    explicit: [4]
                )
            );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertFalse(
            $response->continueScene
        );

        $this->assertTrue(
            $response->requiresUserInput
        );

        $this->assertSame(
            'no_available_speaker',
            $response->reason
        );
    }

    public function test_director_pauses_when_budget_is_exhausted(): void
    {
        $response = app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest(
                    remaining: 0
                )
            );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertTrue(
            $response->requiresUserInput
        );

        $this->assertSame(
            'waiting_for_user',
            $response->reason
        );
    }

    public function test_director_pauses_when_nobody_is_present(): void
    {
        $response = app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest(
                    participants: [
                        new SceneParticipant(
                            2,
                            'Mónica',
                            false
                        ),

                        new SceneParticipant(
                            3,
                            'Vanesa',
                            false
                        ),
                    ]
                )
            );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertSame(
            'no_available_speaker',
            $response->reason
        );
    }

    public function test_default_selection_is_independent_of_participant_order(): void
    {
        $director = app(
            SceneDirectorGateway::class
        );

        $first = $director->decide(
            $this->directorRequest()
        );

        $second = $director->decide(
            $this->directorRequest(
                participants: array_reverse(
                    $this->participants()
                )
            )
        );

        $this->assertSame(
            2,
            $first->nextSpeakerProfileId
        );

        $this->assertSame(
            $first->nextSpeakerProfileId,
            $second->nextSpeakerProfileId
        );
    }

    public function test_director_supports_deterministic_failure_scenarios(): void
    {
        foreach ($this->failureCases() as $case) {
            [$scenario, $code, $retryable] = $case;

            $this->useFixture(
                new SimulationFixture(
                    directorScenario: $scenario
                )
            );

            $director = app(
                SceneDirectorGateway::class
            );

            $request = $this->directorRequest();

            $response = $director->decide($request);
            $repeated = $director->decide($request);

            $this->assertNotNull(
                $response->error
            );

            $this->assertSame(
                $code,
                $response->error->code
            );

            $this->assertSame(
                $retryable,
                $response->error->retryable
            );

            $this->assertNull(
                $response->nextSpeakerProfileId
            );

            $this->assertFalse(
                $response->continueScene
            );

            $this->assertSame(
                json_encode($response, JSON_THROW_ON_ERROR),
                json_encode($repeated, JSON_THROW_ON_ERROR)
            );
        }
    }

    public function test_narrator_returns_identical_output_for_same_input(): void
    {
        $narrator = app(
            NarrativeGateway::class
        );

        $request = $this->narrativeRequest();

        $first = $narrator->generate($request);
        $second = $narrator->generate($request);

        $this->assertCount(
            3,
            $first->segments
        );

        $this->assertSame(
            json_encode($first, JSON_THROW_ON_ERROR),
            json_encode($second, JSON_THROW_ON_ERROR)
        );

        $this->assertSame(
            'simulated',
            $first->metadata->driver
        );

        $this->assertNull(
            $first->error
        );
    }

    public function test_narrator_uses_independent_participant_fixtures(): void
    {
        $this->useFixture(
            new SimulationFixture(
                narratives: [
                    2 => [
                        new NarrativeSegment(
                            'dialogue',
                            'Respuesta de Mónica.'
                        ),
                    ],

                    3 => [
                        new NarrativeSegment(
                            'dialogue',
                            'Respuesta de Vanesa.'
                        ),
                    ],
                ]
            )
        );

        $narrator = app(
            NarrativeGateway::class
        );

        $monica = $narrator->generate(
            $this->narrativeRequest(2)
        );

        $vanesa = $narrator->generate(
            $this->narrativeRequest(3)
        );

        $this->assertSame(
            2,
            $monica->speakerProfileId
        );

        $this->assertSame(
            3,
            $vanesa->speakerProfileId
        );

        $this->assertSame(
            'Respuesta de Mónica.',
            $monica->segments[0]->text
        );

        $this->assertSame(
            'Respuesta de Vanesa.',
            $vanesa->segments[0]->text
        );

        $this->assertNotSame(
            $monica->segments[0]->text,
            $vanesa->segments[0]->text
        );
    }

    public function test_successful_stream_matches_generated_response(): void
    {
        $narrator = app(
            NarrativeGateway::class
        );

        $request = $this->narrativeRequest();

        $received = [];

        $streamed = $narrator->stream(
            $request,
            function (NarrativeSegment $segment) use (&$received): void {
                $received[] = $segment;
            }
        );

        $generated = $narrator->generate(
            $request
        );

        $this->assertCount(
            3,
            $received
        );

        $this->assertSame(
            $streamed->segments,
            $received
        );

        $this->assertSame(
            json_encode($generated, JSON_THROW_ON_ERROR),
            json_encode($streamed, JSON_THROW_ON_ERROR)
        );

        $this->assertSame(
            ['thought', 'action', 'dialogue'],
            array_map(
                static fn (NarrativeSegment $segment): string => $segment->type,
                $received
            )
        );
    }

    public function test_narrative_generation_supports_all_failure_scenarios(): void
    {
        foreach ($this->failureCases() as $case) {
            [$scenario, $code, $retryable] = $case;

            $this->useFixture(
                new SimulationFixture(
                    narrativeScenario: $scenario
                )
            );

            $narrator = app(
                NarrativeGateway::class
            );

            $request = $this->narrativeRequest();

            $response = $narrator->generate($request);
            $repeated = $narrator->generate($request);

            $this->assertNotNull(
                $response->error
            );

            $this->assertSame(
                $code,
                $response->error->code
            );

            $this->assertSame(
                $retryable,
                $response->error->retryable
            );

            $this->assertSame(
                [],
                $response->segments
            );

            $this->assertSame(
                json_encode($response, JSON_THROW_ON_ERROR),
                json_encode($repeated, JSON_THROW_ON_ERROR)
            );
        }
    }

    public function test_failed_streams_emit_only_expected_partial_segments(): void
    {
        foreach ($this->failureCases() as $case) {
            [
                $scenario,
                $code,
                $retryable,
                $expectedSegments,
            ] = $case;

            $this->useFixture(
                new SimulationFixture(
                    narrativeScenario: $scenario
                )
            );

            $narrator = app(
                NarrativeGateway::class
            );

            $request = $this->narrativeRequest();

            $received = [];

            $response = $narrator->stream(
                $request,
                function (NarrativeSegment $segment) use (&$received): void {
                    $received[] = $segment;
                }
            );

            $repeatedSegments = [];

            $repeated = $narrator->stream(
                $request,
                function (NarrativeSegment $segment) use (&$repeatedSegments): void {
                    $repeatedSegments[] = $segment;
                }
            );

            $this->assertNotNull(
                $response->error
            );

            $this->assertSame(
                $code,
                $response->error->code
            );

            $this->assertSame(
                $retryable,
                $response->error->retryable
            );

            $this->assertCount(
                $expectedSegments,
                $received
            );

            $this->assertSame(
                [],
                $response->segments
            );

            $this->assertSame(
                json_encode($response, JSON_THROW_ON_ERROR),
                json_encode($repeated, JSON_THROW_ON_ERROR)
            );

            $this->assertSame(
                json_encode($received, JSON_THROW_ON_ERROR),
                json_encode($repeatedSegments, JSON_THROW_ON_ERROR)
            );
        }
    }

    public function test_director_cannot_execute_when_v2_is_disabled(): void
    {
        $director = app(
            SceneDirectorGateway::class
        );

        config()->set(
            'ai_roles.enabled',
            false
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'AI v2 is disabled.'
        );

        $director->decide(
            $this->directorRequest()
        );
    }

    public function test_narrator_cannot_stream_when_v2_is_disabled(): void
    {
        $narrator = app(
            NarrativeGateway::class
        );

        config()->set(
            'ai_roles.enabled',
            false
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'AI v2 is disabled.'
        );

        $narrator->stream(
            $this->narrativeRequest(),
            static function (NarrativeSegment $segment): void {}
        );
    }

    public function test_simulator_rejects_real_driver_configuration(): void
    {
        config()->set(
            'ai_roles.director.driver',
            'laravel'
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'AI role [director] must use the simulated driver.'
        );

        app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest()
            );
    }

    public function test_simulators_do_not_send_http_requests(): void
    {
        Http::fake();

        app(SceneDirectorGateway::class)
            ->decide(
                $this->directorRequest()
            );

        app(NarrativeGateway::class)
            ->generate(
                $this->narrativeRequest()
            );

        app(NarrativeGateway::class)
            ->stream(
                $this->narrativeRequest(),
                static function (NarrativeSegment $segment): void {}
            );

        app(EmbeddingGateway::class)
            ->embed(
                'Recuerdo simulado.'
            );

        Http::assertNothingSent();
    }

    public function test_fixture_rejects_repeated_speaker_ids(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        new SimulationFixture(
            speakerOrder: [2, 2]
        );
    }
}
