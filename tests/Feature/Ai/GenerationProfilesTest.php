<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\DirectorTransport;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\NarrativeTransport;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\Director\SceneDirectorJsonCodec;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\GenerationProfile;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ResolvedGenerationProfile;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneParticipant;
use App\Ai\Gateways\LaravelAiNarrativeGateway;
use App\Ai\Gateways\LaravelAiSceneDirectorGateway;
use App\Ai\Narrative\NarrativeJsonCodec;
use App\Ai\Routing\AIModelRegistry;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

final class GenerationProfilesTest extends TestCase
{
    private function registry(): AIModelRegistry
    {
        return app(
            AIModelRegistry::class
        );
    }

    private function futureDescriptor(
        string $role
    ): AIModelDescriptor {
        config()->set(
            "ai_roles.{$role}.driver",
            'laravel'
        );

        config()->set(
            "ai_roles.{$role}.provider",
            'fixture-provider'
        );

        config()->set(
            "ai_roles.{$role}.model",
            "fixture/{$role}"
        );

        return $this->registry()->get(
            $role
        );
    }

    private function mockRouter(
        AIModelDescriptor $descriptor
    ): AIRoleRouterContract {
        $router = $this->createMock(
            AIRoleRouterContract::class
        );

        $router->expects($this->once())
            ->method('forRole')
            ->with($descriptor->role)
            ->willReturn($descriptor);

        return $router;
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
        ];
    }

    private function makeDirectorRequest(): SceneDirectorRequest
    {
        return new SceneDirectorRequest(
            sceneId: 11,
            turnId: 20,
            userMessage: 'Mónica, ¿qué opinas?',
            participants: $this->participants(),
            explicitRecipientProfileIds: [2],
            context: new AuthorizedSceneContext(
                11,
                'director',
                null,
                []
            ),
            maxInterventions: 3,
            remainingInterventions: 3,
        );
    }

    private function makeNarrativeRequest(): NarrativeRequest
    {
        return new NarrativeRequest(
            sceneId: 11,
            turnId: 20,
            speakerProfileId: 2,
            userMessage: 'Mónica, ¿qué opinas?',
            participants: $this->participants(),
            recipientProfileIds: [],
            context: new AuthorizedSceneContext(
                11,
                'participant',
                2,
                []
            ),
            remainingInterventions: 3,
        );
    }

    private function encodeJson(
        mixed $data
    ): string {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_UNICODE
        );
    }

    public function test_default_profiles_preserve_role_formats_and_legacy_configuration(): void
    {
        $registry = $this->registry();

        $director = $registry->get('director');

        $narrator = $registry->get('narrator');

        $this->assertInstanceOf(
            GenerationProfile::class,
            $director->generationProfile
        );

        $this->assertInstanceOf(
            GenerationProfile::class,
            $narrator->generationProfile
        );

        $this->assertSame(
            60,
            $director->generationProfile->timeout
        );

        $this->assertSame(
            120,
            $narrator->generationProfile->timeout
        );

        $this->assertSame(
            8192,
            $director->generationProfile->maxResponseBytes
        );

        $this->assertSame(
            131072,
            $narrator->generationProfile->maxResponseBytes
        );

        $this->assertSame(
            'json',
            $director->generationProfile->outputFormat
        );

        $this->assertSame(
            'segments',
            $narrator->generationProfile->outputFormat
        );

        $this->assertNull(
            $registry->get('embedding')->generationProfile
        );

        $this->assertNull(
            $registry->get('legacy_chat')->generationProfile
        );
    }

    public function test_roles_have_independent_generation_preferences(): void
    {
        config()->set([
            'ai_roles.director.timeout' => 35,
            'ai_roles.director.max_response_bytes' => '4096',
            'ai_roles.director.max_output_tokens' => '256',
            'ai_roles.director.temperature' => '0.2',

            'ai_roles.narrator.timeout' => 180,
            'ai_roles.narrator.max_response_bytes' => '65536',
            'ai_roles.narrator.max_output_tokens' => '2048',
            'ai_roles.narrator.temperature' => '0.7',
        ]);

        $director = $this->registry()
            ->get('director')
            ->generationProfile;

        $narrator = $this->registry()
            ->get('narrator')
            ->generationProfile;

        $this->assertSame(35, $director->timeout);
        $this->assertSame(4096, $director->maxResponseBytes);
        $this->assertSame(256, $director->maxOutputTokens);
        $this->assertSame(0.2, $director->temperature);

        $this->assertSame(180, $narrator->timeout);
        $this->assertSame(65536, $narrator->maxResponseBytes);
        $this->assertSame(2048, $narrator->maxOutputTokens);
        $this->assertSame(0.7, $narrator->temperature);
    }

    public function test_simulated_profile_declares_unsupported_options(): void
    {
        config()->set([
            'ai_roles.narrator.timeout' => 150,
            'ai_roles.narrator.max_response_bytes' => 4096,
            'ai_roles.narrator.max_output_tokens' => 2048,
            'ai_roles.narrator.temperature' => '0',
        ]);

        $options = $this->registry()
            ->get('narrator')
            ->generationOptions();

        $this->assertSame(
            [
                'output_format' => 'segments',
            ],
            $options->effectiveOptions()
        );

        $this->assertSame(
            [
                'timeout' => 'simulator_has_no_real_timeout',

                'max_response_bytes' => 'simulator_returns_typed_dtos',

                'max_output_tokens' => 'simulator_has_no_token_generation',

                'temperature' => 'simulator_is_deterministic',
            ],
            $options->fallbacks
        );

        $this->assertSame(
            0.0,
            $options->requested->temperature
        );

        $this->assertNull(
            $options->temperature
        );

        $this->assertNull(
            $options->maxOutputTokens
        );

        $this->assertNull(
            $options->timeout
        );
    }

    public function test_future_gateway_only_resolves_verified_adapter_options(): void
    {
        Http::fake();

        config()->set([
            'ai_roles.narrator.timeout' => 90,
            'ai_roles.narrator.max_response_bytes' => 8192,
            'ai_roles.narrator.max_output_tokens' => 1024,
            'ai_roles.narrator.temperature' => 0.8,
        ]);

        $descriptor = $this->futureDescriptor(
            'narrator'
        );

        $options = $descriptor->generationOptions();

        $this->assertSame(
            [
                'timeout' => 90,
                'max_response_bytes' => 8192,
                'output_format' => 'segments',
            ],
            $options->effectiveOptions()
        );

        $this->assertSame(
            [
                'max_output_tokens' => 'provider_capability_not_verified',

                'temperature' => 'provider_capability_not_verified',
            ],
            $options->fallbacks
        );

        $this->assertSame(
            1024,
            $options->requested->maxOutputTokens
        );

        $this->assertSame(
            0.8,
            $options->requested->temperature
        );

        $this->assertNull(
            $options->maxOutputTokens
        );

        $this->assertNull(
            $options->temperature
        );

        Http::assertNothingSent();
    }

    public function test_unrequested_optional_values_do_not_create_fallbacks(): void
    {
        config()->set([
            'ai_roles.director.max_output_tokens' => null,
            'ai_roles.director.temperature' => '',
        ]);

        $options = $this->futureDescriptor(
            'director'
        )->generationOptions();

        $this->assertNull(
            $options->requested->maxOutputTokens
        );

        $this->assertNull(
            $options->requested->temperature
        );

        $this->assertSame(
            [],
            $options->fallbacks
        );

        $this->assertArrayNotHasKey(
            'temperature',
            $options->effectiveOptions()
        );

        $this->assertArrayNotHasKey(
            'max_output_tokens',
            $options->effectiveOptions()
        );
    }

    public function test_generation_profiles_reject_unsupported_roles(): void
    {
        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Generation profiles do not support role [embedding].'
        );

        GenerationProfile::fromConfiguration(
            'embedding',
            []
        );
    }

    public function test_invalid_generation_options_are_rejected(): void
    {
        $cases = [
            ['timeout', 0],
            ['timeout', true],
            ['timeout', '60incorrecto'],

            ['max_response_bytes', 0],
            ['max_response_bytes', 8193],
            ['max_response_bytes', 128.5],
            ['max_response_bytes', null],

            ['max_output_tokens', -1],
            ['max_output_tokens', '2.5'],
            ['max_output_tokens', true],

            ['temperature', -0.1],
            ['temperature', 2.1],
            ['temperature', INF],
            ['temperature', NAN],
            ['temperature', 'invalid'],
            ['temperature', true],

            ['output_format', 'segments'],
            ['output_format', 'text'],
            ['output_format', 'vector'],
        ];

        foreach ($cases as [$option, $value]) {
            $key = "ai_roles.director.{$option}";

            $original = config($key);

            config()->set(
                $key,
                $value
            );

            try {
                $this->registry()->get(
                    'director'
                );

                $this->fail(
                    "Invalid generation option [{$option}] was accepted."
                );
            } catch (LogicException $exception) {
                $this->assertStringContainsString(
                    '[director]',
                    $exception->getMessage()
                );
            } finally {
                config()->set(
                    $key,
                    $original
                );
            }
        }
    }

    public function test_enabled_v2_validates_profiles_for_both_roles(): void
    {
        config()->set([
            'ai_roles.enabled' => true,
            'ai_roles.narrator.temperature' => 3.0,
        ]);

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'AI role [narrator] temperature must be between 0 and 2.'
        );

        app(AIRoleRouterContract::class)
            ->forRole('director');
    }

    public function test_disabled_v2_preserves_legacy_routing_with_invalid_profile(): void
    {
        config()->set([
            'ai_roles.enabled' => false,
            'ai_roles.narrator.temperature' => 3.0,
        ]);

        $descriptor = app(
            AIRoleRouterContract::class
        )->forRole('legacy_chat');

        $this->assertSame(
            'legacy_chat',
            $descriptor->role
        );

        $this->assertNull(
            $descriptor->generationProfile
        );
    }

    public function test_profile_rejects_missing_structured_output_support(): void
    {
        config()->set(
            'ai_roles.narrator.supports_structured_output',
            false
        );

        $descriptor = $this->registry()->get(
            'narrator'
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Generation profile requires structured output support.'
        );

        $descriptor->generationOptions();
    }

    public function test_simulators_remain_deterministic_when_unsupported_options_change(): void
    {
        config()->set(
            'ai_roles.enabled',
            true
        );

        $director = app(
            SceneDirectorGateway::class
        );

        $narrator = app(
            NarrativeGateway::class
        );

        $directorRequest = $this->makeDirectorRequest();

        $narrativeRequest = $this->makeNarrativeRequest();

        $firstDecision = $director->decide(
            $directorRequest
        );

        $firstNarrative = $narrator->generate(
            $narrativeRequest
        );

        config()->set([
            'ai_roles.director.timeout' => 1,
            'ai_roles.director.temperature' => 2.0,
            'ai_roles.director.max_output_tokens' => 1,
            'ai_roles.director.max_response_bytes' => 1,

            'ai_roles.narrator.timeout' => 1,
            'ai_roles.narrator.temperature' => 2.0,
            'ai_roles.narrator.max_output_tokens' => 1,
            'ai_roles.narrator.max_response_bytes' => 1,
        ]);

        $secondDecision = $director->decide(
            $directorRequest
        );

        $secondNarrative = $narrator->generate(
            $narrativeRequest
        );

        $this->assertSame(
            $this->encodeJson($firstDecision),
            $this->encodeJson($secondDecision)
        );

        $this->assertSame(
            $this->encodeJson($firstNarrative),
            $this->encodeJson($secondNarrative)
        );

        $this->assertNull(
            $secondDecision->error
        );

        $this->assertNull(
            $secondNarrative->error
        );
    }

    public function test_simulated_narrator_respects_disabled_streaming_capability(): void
    {
        config()->set([
            'ai_roles.enabled' => true,
            'ai_roles.narrator.supports_streaming' => false,
        ]);

        $narrator = app(
            NarrativeGateway::class
        );

        $request = $this->makeNarrativeRequest();

        $this->assertNull(
            $narrator->generate($request)->error
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Narrative model does not support streaming.'
        );

        $narrator->stream(
            $request,
            function (NarrativeSegment $segment): void {
                $this->fail(
                    'Streaming must not emit segments.'
                );
            }
        );
    }

    public function test_director_adapter_applies_configured_response_limit(): void
    {
        $json = $this->encodeJson([
            'scene_id' => 11,
            'turn_id' => 20,
            'next_speaker_profile_id' => 2,
            'reason' => 'explicit_address',
            'continue_scene' => true,
            'requires_user_input' => false,
        ]);

        foreach ([true, false] as $fits) {
            $limit = strlen($json) - ($fits ? 0 : 1);

            config()->set(
                'ai_roles.director.max_response_bytes',
                $limit
            );

            $descriptor = $this->futureDescriptor(
                'director'
            );

            $transport = $this->createMock(
                DirectorTransport::class
            );

            $transport->expects($this->once())
                ->method('send')
                ->with(
                    $this->isString(),
                    $this->identicalTo($descriptor)
                )
                ->willReturn($json);

            $gateway = new LaravelAiSceneDirectorGateway(
                $this->mockRouter($descriptor),
                $transport,
                new SceneDirectorJsonCodec,
            );

            $response = $gateway->decide(
                $this->makeDirectorRequest()
            );

            if ($fits) {
                $this->assertNull(
                    $response->error
                );

                $this->assertSame(
                    2,
                    $response->nextSpeakerProfileId
                );
            } else {
                $this->assertNotNull(
                    $response->error
                );

                $this->assertSame(
                    'invalid_output',
                    $response->error->code
                );

                $this->assertNull(
                    $response->nextSpeakerProfileId
                );
            }
        }
    }

    public function test_narrator_applies_response_limit_to_generate_and_stream(): void
    {
        $json = $this->encodeJson([
            'scene_id' => 11,
            'turn_id' => 20,
            'speaker_profile_id' => 2,
            'segments' => [
                [
                    'type' => 'dialogue',
                    'text' => 'Sí, estoy de acuerdo.',
                ],
            ],
        ]);

        foreach ([false, true] as $streaming) {
            foreach ([true, false] as $fits) {
                $limit = strlen($json) - ($fits ? 0 : 1);

                config()->set(
                    'ai_roles.narrator.max_response_bytes',
                    $limit
                );

                $descriptor = $this->futureDescriptor(
                    'narrator'
                );

                $transport = $this->createMock(
                    NarrativeTransport::class
                );

                if ($streaming) {
                    $transport->expects($this->once())
                        ->method('stream')
                        ->with(
                            $this->isString(),
                            $this->identicalTo($descriptor)
                        )
                        ->willReturn(
                            str_split($json, 7)
                        );

                    $transport->expects($this->never())
                        ->method('send');
                } else {
                    $transport->expects($this->once())
                        ->method('send')
                        ->with(
                            $this->isString(),
                            $this->identicalTo($descriptor)
                        )
                        ->willReturn($json);

                    $transport->expects($this->never())
                        ->method('stream');
                }

                $gateway = new LaravelAiNarrativeGateway(
                    $this->mockRouter($descriptor),
                    $transport,
                    new NarrativeJsonCodec,
                );

                $request = $this->makeNarrativeRequest();

                $received = [];

                $response = $streaming
                    ? $gateway->stream(
                        $request,
                        function (
                            NarrativeSegment $segment
                        ) use (&$received): void {
                            $received[] = $segment;
                        }
                    )
                    : $gateway->generate($request);

                if ($fits) {
                    $this->assertNull(
                        $response->error
                    );

                    $this->assertCount(
                        1,
                        $response->segments
                    );

                    $this->assertSame(
                        'Sí, estoy de acuerdo.',
                        $response->segments[0]->text
                    );
                } else {
                    $this->assertNotNull(
                        $response->error
                    );

                    $this->assertSame(
                        'invalid_output',
                        $response->error->code
                    );

                    $this->assertSame(
                        [],
                        $response->segments
                    );
                }

                if ($streaming) {
                    $this->assertSame(
                        $response->segments,
                        $received
                    );
                }
            }
        }
    }

    public function test_old_descriptor_constructor_keeps_compatible_generation_defaults(): void
    {
        $descriptor = new AIModelDescriptor(
            role: 'narrator',
            driver: 'simulated',
            provider: null,
            model: null,
            timeout: 120,
            contextWindow: null,
            supportsStreaming: true,
            supportsStructuredOutput: true,
            outputFormat: 'segments',
            supportsCancellation: false,
            status: AIModelDescriptor::SIMULATED,
        );

        $this->assertNull(
            $descriptor->generationProfile
        );

        $options = $descriptor->generationOptions();

        $this->assertSame(
            131072,
            $options->requested->maxResponseBytes
        );

        $this->assertSame(
            [
                'output_format' => 'segments',
            ],
            $options->effectiveOptions()
        );
    }

    public function test_profile_cannot_be_reused_for_another_role(): void
    {
        $director = $this->registry()->get(
            'director'
        );

        $narrator = $this->registry()->get(
            'narrator'
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Generation profile does not match the model descriptor.'
        );

        ResolvedGenerationProfile::resolve(
            $director->generationProfile,
            $narrator
        );
    }

    public function test_resolved_future_profile_does_not_authorize_real_inference(): void
    {
        config()->set(
            'ai_roles.enabled',
            true
        );

        $descriptor = $this->futureDescriptor(
            'director'
        );

        $options = $descriptor->generationOptions();

        $this->assertSame(
            'laravel',
            $options->driver
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'AI role [director] must use the simulated driver.'
        );

        app(AIRoleRouterContract::class)
            ->forRole('director');
    }
}
