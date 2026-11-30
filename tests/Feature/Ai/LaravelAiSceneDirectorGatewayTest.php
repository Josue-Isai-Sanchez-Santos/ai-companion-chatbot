<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\DirectorTransport;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\Director\SceneDirectorAgent;
use App\Ai\Director\SceneDirectorJsonCodec;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\DTOs\SceneParticipant;
use App\Ai\Exceptions\AiProviderException;
use App\Ai\Gateways\LaravelAiSceneDirectorGateway;
use App\Ai\Gateways\SimulatedSceneDirectorGateway;
use App\Ai\Transports\LaravelAiDirectorTransport;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

final class LaravelAiSceneDirectorGatewayTest extends TestCase
{
    private function request(
        array $explicitRecipients = [2],
        int $remaining = 3,
    ): SceneDirectorRequest {
        return new SceneDirectorRequest(
            sceneId: 11,
            turnId: 20,
            userMessage: 'Mónica, ¿qué opinas?',
            participants: [
                new SceneParticipant(2, 'Mónica', true),
                new SceneParticipant(3, 'Vanesa', true),
                new SceneParticipant(4, 'Elena', false),
            ],
            explicitRecipientProfileIds: $explicitRecipients,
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

    private function descriptor(
        bool $simulated = false
    ): AIModelDescriptor {
        return new AIModelDescriptor(
            role: 'director',
            driver: $simulated ? 'simulated' : 'laravel',
            provider: $simulated ? null : 'fixture-provider',
            model: $simulated ? null : 'fixture/director',
            timeout: 60,
            contextWindow: null,
            supportsStreaming: false,
            supportsStructuredOutput: true,
            outputFormat: 'json',
            supportsCancellation: false,
            status: $simulated
                ? AIModelDescriptor::SIMULATED
                : AIModelDescriptor::CONFIGURED,
        );
    }

    private function fixtures(): array
    {
        return json_decode(
            file_get_contents(
                base_path(
                    'tests/Fixtures/Ai/director-responses.json'
                )
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function encodeJson(
        mixed $data
    ): string {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_UNESCAPED_UNICODE
        );
    }

    private function fixture(
        string $name
    ): string {
        $value = $this->fixtures()[$name];

        return is_string($value)
            ? $value
            : $this->encodeJson($value);
    }

    private function router(
        AIModelDescriptor $descriptor
    ): AIRoleRouterContract {
        $router = $this->createMock(
            AIRoleRouterContract::class
        );

        $router->expects($this->once())
            ->method('forRole')
            ->with('director')
            ->willReturn($descriptor);

        return $router;
    }

    private function gateway(
        string $responseJson
    ): LaravelAiSceneDirectorGateway {
        $descriptor = $this->descriptor();

        $transport = $this->createMock(
            DirectorTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->with(
                $this->isString(),
                $this->identicalTo($descriptor)
            )
            ->willReturn($responseJson);

        return new LaravelAiSceneDirectorGateway(
            $this->router($descriptor),
            $transport,
            new SceneDirectorJsonCodec,
        );
    }

    private function assertInvalidOutput(
        SceneDirectorResponse $response
    ): void {
        $this->assertNotNull(
            $response->error
        );

        $this->assertSame(
            'invalid_output',
            $response->error->code
        );

        $this->assertFalse(
            $response->error->retryable
        );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertNull(
            $response->reason
        );

        $this->assertFalse(
            $response->continueScene
        );

        $this->assertFalse(
            $response->requiresUserInput
        );

        $this->assertSame(
            11,
            $response->sceneId
        );

        $this->assertSame(
            20,
            $response->turnId
        );
    }

    public function test_active_director_remains_simulated(): void
    {
        $this->assertInstanceOf(
            SimulatedSceneDirectorGateway::class,
            app(SceneDirectorGateway::class)
        );

        $this->assertFalse(
            $this->app->bound(
                DirectorTransport::class
            )
        );
    }

    public function test_agent_declares_required_structured_fields(): void
    {
        $agent = new SceneDirectorAgent;

        $factory = new JsonSchemaTypeFactory;

        $properties = $agent->schema(
            $factory
        );

        $this->assertSame(
            SceneDirectorJsonCodec::RESPONSE_FIELDS,
            array_keys($properties)
        );

        $schema = $factory
            ->object($properties)
            ->toArray();

        $this->assertSame(
            'object',
            $schema['type']
        );

        $this->assertEqualsCanonicalizing(
            SceneDirectorJsonCodec::RESPONSE_FIELDS,
            $schema['required']
        );

        $this->assertSame(
            SceneDirectorJsonCodec::REASONS,
            $schema['properties']['reason']['enum']
        );

        $this->assertSame(
            'boolean',
            $schema['properties']['continue_scene']['type']
        );
    }

    public function test_gateway_serializes_request_and_accepts_valid_recording(): void
    {
        Http::fake();

        $descriptor = $this->descriptor();

        $transport = $this->createMock(
            DirectorTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->with(
                $this->callback(
                    function (string $json): bool {
                        $data = json_decode(
                            $json,
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );

                        $this->assertSame(
                            11,
                            $data['scene_id']
                        );

                        $this->assertSame(
                            20,
                            $data['turn_id']
                        );

                        $this->assertSame(
                            'Mónica, ¿qué opinas?',
                            $data['user_message']
                        );

                        $this->assertSame(
                            [2],
                            $data['explicit_recipient_profile_ids']
                        );

                        $this->assertSame(
                            [
                                [
                                    'profile_id' => 2,
                                    'name' => 'Mónica',
                                    'present' => true,
                                ],
                                [
                                    'profile_id' => 3,
                                    'name' => 'Vanesa',
                                    'present' => true,
                                ],
                                [
                                    'profile_id' => 4,
                                    'name' => 'Elena',
                                    'present' => false,
                                ],
                            ],
                            $data['participants']
                        );

                        $this->assertSame(
                            [
                                'scene_id' => 11,
                                'audience' => 'director',
                                'viewer_profile_id' => null,
                                'facts' => [
                                    'Los personajes están reunidos.',
                                ],
                            ],
                            $data['context']
                        );

                        $this->assertSame(
                            3,
                            $data['max_interventions']
                        );

                        $this->assertSame(
                            3,
                            $data['remaining_interventions']
                        );

                        return true;
                    }
                ),
                $this->identicalTo($descriptor)
            )
            ->willReturn(
                $this->fixture('success')
            );

        $gateway = new LaravelAiSceneDirectorGateway(
            $this->router($descriptor),
            $transport,
            new SceneDirectorJsonCodec,
        );

        $response = $gateway->decide(
            $this->request()
        );

        $this->assertNull(
            $response->error
        );

        $this->assertSame(
            2,
            $response->nextSpeakerProfileId
        );

        $this->assertSame(
            'explicit_address',
            $response->reason
        );

        $this->assertTrue(
            $response->continueScene
        );

        $this->assertSame(
            'laravel',
            $response->metadata->driver
        );

        $this->assertSame(
            'fixture-provider',
            $response->metadata->provider
        );

        $this->assertSame(
            'fixture/director',
            $response->metadata->model
        );

        Http::assertNothingSent();
    }

    public function test_gateway_accepts_valid_pause(): void
    {
        $response = $this->gateway(
            $this->fixture('pause')
        )->decide(
            $this->request(
                remaining: 0
            )
        );

        $this->assertNull(
            $response->error
        );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertTrue(
            $response->requiresUserInput
        );

        $this->assertFalse(
            $response->continueScene
        );
    }

    public function test_gateway_rejects_unknown_character(): void
    {
        $response = $this->gateway(
            $this->fixture('unknown_speaker')
        )->decide(
            $this->request()
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_absent_character(): void
    {
        $response = $this->gateway(
            $this->fixture('absent_speaker')
        )->decide(
            $this->request(
                explicitRecipients: [4]
            )
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_wrong_explicit_recipient(): void
    {
        $response = $this->gateway(
            $this->fixture('wrong_recipient')
        )->decide(
            $this->request()
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_corrupted_json(): void
    {
        $response = $this->gateway(
            $this->fixture('malformed')
        )->decide(
            $this->request()
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_missing_and_unexpected_fields_are_rejected(): void
    {
        $valid = $this->fixtures()['success'];

        $missing = $valid;

        unset(
            $missing['reason']
        );

        $unexpected = $valid;

        $unexpected['metadata'] = [
            'api_key' => 'synthetic-secret',
        ];

        foreach ([$missing, $unexpected] as $data) {
            $response = $this->gateway(
                $this->encodeJson($data)
            )->decide(
                $this->request()
            );

            $this->assertInvalidOutput(
                $response
            );

            $this->assertStringNotContainsString(
                'synthetic-secret',
                $this->encodeJson($response)
            );
        }
    }

    public function test_gateway_rejects_invalid_json_field_types(): void
    {
        $valid = $this->fixtures()['success'];

        $cases = [
            ['scene_id', '11'],
            ['turn_id', 20.0],
            ['next_speaker_profile_id', '2'],
            ['next_speaker_profile_id', true],
            ['next_speaker_profile_id', 0],
            ['continue_scene', 'true'],
            ['requires_user_input', 0],
            ['reason', 'invented_reason'],
            ['reason', null],
        ];

        foreach ($cases as [$field, $value]) {
            $data = $valid;

            $data[$field] = $value;

            $response = $this->gateway(
                $this->encodeJson($data)
            )->decide(
                $this->request()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }

    public function test_gateway_rejects_scene_and_turn_mismatches(): void
    {
        $valid = $this->fixtures()['success'];

        foreach (['scene_id', 'turn_id'] as $field) {
            $data = $valid;

            $data[$field] = 100;

            $response = $this->gateway(
                $this->encodeJson($data)
            )->decide(
                $this->request()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }

    public function test_gateway_rejects_selection_with_exhausted_budget(): void
    {
        $response = $this->gateway(
            $this->fixture('success')
        )->decide(
            $this->request(
                remaining: 0
            )
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_contradictory_decisions(): void
    {
        $data = $this->fixtures()['success'];

        $data['requires_user_input'] = true;

        $response = $this->gateway(
            $this->encodeJson($data)
        )->decide(
            $this->request()
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_invented_explicit_address(): void
    {
        $response = $this->gateway(
            $this->fixture('success')
        )->decide(
            $this->request(
                explicitRecipients: []
            )
        );

        $this->assertInvalidOutput(
            $response
        );
    }

    public function test_gateway_rejects_empty_and_oversized_responses(): void
    {
        foreach (['', str_repeat('x', 8193)] as $json) {
            $response = $this->gateway(
                $json
            )->decide(
                $this->request()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }

    public function test_transport_failure_does_not_expose_raw_exception(): void
    {
        $descriptor = $this->descriptor();

        $transport = $this->createMock(
            DirectorTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->willThrowException(
                new AiProviderException(
                    'Provider failed with synthetic-private-key'
                )
            );

        $gateway = new LaravelAiSceneDirectorGateway(
            $this->router($descriptor),
            $transport,
            new SceneDirectorJsonCodec,
        );

        $response = $gateway->decide(
            $this->request()
        );

        $this->assertNotNull(
            $response->error
        );

        $this->assertSame(
            'unavailable',
            $response->error->code
        );

        $this->assertTrue(
            $response->error->retryable
        );

        $this->assertNull(
            $response->nextSpeakerProfileId
        );

        $this->assertStringNotContainsString(
            'synthetic-private-key',
            $this->encodeJson($response)
        );
    }

    public function test_real_adapter_rejects_simulated_descriptor(): void
    {
        $descriptor = $this->descriptor(
            simulated: true
        );

        $transport = $this->createMock(
            DirectorTransport::class
        );

        $transport->expects($this->never())
            ->method('send');

        $gateway = new LaravelAiSceneDirectorGateway(
            $this->router($descriptor),
            $transport,
            new SceneDirectorJsonCodec,
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Laravel AI director requires a configured structured model.'
        );

        $gateway->decide(
            $this->request()
        );
    }

    public function test_real_transport_remains_disabled_even_with_flags_enabled(): void
    {
        Http::fake();

        config()->set(
            'ai_roles.enabled',
            true
        );

        config()->set(
            'ai_roles.external_requests_allowed',
            true
        );

        $transport = new LaravelAiDirectorTransport(
            new SceneDirectorAgent
        );

        try {
            $transport->send(
                '{}',
                $this->descriptor()
            );

            $this->fail(
                'Real director transport must remain disabled.'
            );
        } catch (LogicException $exception) {
            $this->assertSame(
                'Real director inference is disabled during development.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_gateway_rejects_non_object_json(): void
    {
        foreach (['[]', 'null', 'true', '"response"'] as $json) {
            $response = $this->gateway(
                $json
            )->decide(
                $this->request()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }
}
