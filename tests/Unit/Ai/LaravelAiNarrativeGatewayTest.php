<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\NarrativeTransport;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\AuthorizedSceneContext;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\SceneParticipant;
use App\Ai\Exceptions\AiProviderException;
use App\Ai\Exceptions\NarrativeTransportException;
use App\Ai\Gateways\LaravelAiNarrativeGateway;
use App\Ai\Narrative\NarrativeJsonCodec;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LaravelAiNarrativeGatewayTest extends TestCase
{
    private function makeRequest(): NarrativeRequest
    {
        return new NarrativeRequest(
            sceneId: 11,
            turnId: 20,
            speakerProfileId: 2,
            userMessage: 'Mónica, ¿qué opinas?',
            participants: [
                new SceneParticipant(2, 'Mónica', true),
                new SceneParticipant(3, 'Vanesa', true),
                new SceneParticipant(4, 'Elena', false),
            ],
            recipientProfileIds: [3],
            context: new AuthorizedSceneContext(
                11,
                'participant',
                2,
                ['Mónica conoce un secreto.']
            ),
            remainingInterventions: 3,
        );
    }

    private function makeDescriptor(
        bool $supportsStreaming = true,
        string $role = 'narrator',
        string $format = 'segments',
        bool $structured = true,
    ): AIModelDescriptor {
        return new AIModelDescriptor(
            role: $role,
            driver: 'laravel',
            provider: 'fixture-provider',
            model: 'fixture/narrator',
            timeout: 120,
            contextWindow: null,
            supportsStreaming: $supportsStreaming,
            supportsStructuredOutput: $structured,
            outputFormat: $format,
            supportsCancellation: false,
            status: AIModelDescriptor::CONFIGURED,
        );
    }

    private function responseData(): array
    {
        return [
            'scene_id' => 11,
            'turn_id' => 20,
            'speaker_profile_id' => 2,
            'segments' => [
                [
                    'type' => 'thought',
                    'text' => 'Debo pensarlo con cuidado.',
                ],
                [
                    'type' => 'action',
                    'text' => 'Mónica cierra su libro.',
                ],
                [
                    'type' => 'dialogue',
                    'text' => 'Sí, estoy de acuerdo.',
                ],
            ],
        ];
    }

    private function encodeJson(
        mixed $data
    ): string {
        return json_encode(
            $data,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    private function makeGateway(
        NarrativeTransport $transport,
        AIModelDescriptor $descriptor,
    ): LaravelAiNarrativeGateway {
        $router = $this->createMock(
            AIRoleRouterContract::class
        );

        $router->expects($this->once())
            ->method('forRole')
            ->with('narrator')
            ->willReturn($descriptor);

        return new LaravelAiNarrativeGateway(
            $router,
            $transport,
            new NarrativeJsonCodec,
        );
    }

    private function gatewayForJson(
        string $responseJson
    ): LaravelAiNarrativeGateway {
        $descriptor = $this->makeDescriptor();

        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->with(
                $this->isString(),
                $this->identicalTo($descriptor)
            )
            ->willReturn($responseJson);

        $transport->expects($this->never())
            ->method('stream');

        return $this->makeGateway(
            $transport,
            $descriptor
        );
    }

    private function gatewayForDeltas(
        iterable $deltas
    ): LaravelAiNarrativeGateway {
        $descriptor = $this->makeDescriptor();

        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->once())
            ->method('stream')
            ->with(
                $this->isString(),
                $this->identicalTo($descriptor)
            )
            ->willReturn($deltas);

        $transport->expects($this->never())
            ->method('send');

        return $this->makeGateway(
            $transport,
            $descriptor
        );
    }

    private function assertInvalidOutput(
        NarrativeResponse $response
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

        $this->assertSame(
            [],
            $response->segments
        );

        $this->assertSame(
            11,
            $response->sceneId
        );

        $this->assertSame(
            20,
            $response->turnId
        );

        $this->assertSame(
            2,
            $response->speakerProfileId
        );
    }

    public function test_generate_serializes_request_and_accepts_structured_response(): void
    {
        $request = $this->makeRequest();

        $descriptor = $this->makeDescriptor();

        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->with(
                $this->callback(
                    function (string $json) use ($request): bool {
                        $data = json_decode(
                            $json,
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );

                        $expected = json_decode(
                            $this->encodeJson($request),
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );

                        $this->assertSame(
                            $expected,
                            $data
                        );

                        $this->assertSame(
                            2,
                            $data['speaker_profile_id']
                        );

                        $this->assertSame(
                            2,
                            $data['context']['viewer_profile_id']
                        );

                        $this->assertSame(
                            [3],
                            $data['recipient_profile_ids']
                        );

                        return true;
                    }
                ),
                $this->identicalTo($descriptor)
            )
            ->willReturn(
                $this->encodeJson(
                    $this->responseData()
                )
            );

        $transport->expects($this->never())
            ->method('stream');

        $response = $this->makeGateway(
            $transport,
            $descriptor
        )->generate($request);

        $this->assertNull(
            $response->error
        );

        $this->assertSame(
            2,
            $response->speakerProfileId
        );

        $this->assertCount(
            3,
            $response->segments
        );

        $this->assertSame(
            ['thought', 'action', 'dialogue'],
            array_map(
                static fn (NarrativeSegment $segment): string => $segment->type,
                $response->segments
            )
        );

        $this->assertSame(
            'fixture-provider',
            $response->metadata->provider
        );

        $this->assertSame(
            'fixture/narrator',
            $response->metadata->model
        );
    }

    public function test_stream_reconstructs_byte_deltas_before_emitting_segments(): void
    {
        $json = $this->encodeJson(
            $this->responseData()
        );

        $received = [];

        /*
         * One-byte fragments deliberately split
         * accented UTF-8 characters.
         */
        $deltas = (
            function () use ($json, &$received): iterable {
                yield '';

                foreach (str_split($json, 1) as $byte) {
                    $this->assertSame(
                        [],
                        $received
                    );

                    yield $byte;
                }

                yield "\n";

                $this->assertSame(
                    [],
                    $received
                );
            }
        )();

        $streamed = $this->gatewayForDeltas(
            $deltas
        )->stream(
            $this->makeRequest(),
            function (NarrativeSegment $segment) use (&$received): void {
                $received[] = $segment;
            }
        );

        $generated = $this->gatewayForJson(
            $json
        )->generate(
            $this->makeRequest()
        );

        $this->assertNull(
            $streamed->error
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
            $this->encodeJson($generated),
            $this->encodeJson($streamed)
        );

        $this->assertSame(
            'Sí, estoy de acuerdo.',
            $received[2]->text
        );
    }

    public function test_generate_rejects_invalid_identity_values(): void
    {
        $cases = [
            ['scene_id', 99],
            ['turn_id', 99],
            ['speaker_profile_id', 3],
            ['speaker_profile_id', 4],
            ['speaker_profile_id', 999],
            ['speaker_profile_id', '2'],
            ['speaker_profile_id', 2.0],
        ];

        foreach ($cases as [$field, $value]) {
            $data = $this->responseData();

            $data[$field] = $value;

            $response = $this->gatewayForJson(
                $this->encodeJson($data)
            )->generate(
                $this->makeRequest()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }

    public function test_stream_never_emits_content_from_wrong_speaker(): void
    {
        $data = $this->responseData();

        $data['speaker_profile_id'] = 3;

        $received = [];

        $response = $this->gatewayForDeltas(
            str_split(
                $this->encodeJson($data),
                7
            )
        )->stream(
            $this->makeRequest(),
            function (NarrativeSegment $segment) use (&$received): void {
                $received[] = $segment;
            }
        );

        $this->assertInvalidOutput(
            $response
        );

        $this->assertSame(
            [],
            $received
        );
    }

    public function test_generate_rejects_invalid_structures_and_segments(): void
    {
        $valid = $this->responseData();

        $missingField = $valid;
        unset($missingField['speaker_profile_id']);

        $unexpectedField = $valid;
        $unexpectedField['metadata'] = [
            'api_key' => 'synthetic-secret',
        ];

        $emptySegments = $valid;
        $emptySegments['segments'] = [];

        $wrongType = $valid;
        $wrongType['segments'][0]['type'] = 'system';

        $wrongText = $valid;
        $wrongText['segments'][0]['text'] = 123;

        $blankText = $valid;
        $blankText['segments'][0]['text'] = ' ';

        $extraSpeaker = $valid;
        $extraSpeaker['segments'][0]['speaker_profile_id'] = 3;

        $objectSegments = $valid;
        $objectSegments['segments'] = (object) [
            'first' => $valid['segments'][0],
        ];

        $tooManySegments = $valid;
        $tooManySegments['segments'] = array_fill(
            0,
            NarrativeJsonCodec::MAX_SEGMENTS + 1,
            $valid['segments'][0]
        );

        $longSegment = $valid;
        $longSegment['segments'][0]['text'] = str_repeat(
            'x',
            6001
        );

        foreach ([
            [],
            null,
            true,
            'response',
            $missingField,
            $unexpectedField,
            $emptySegments,
            $wrongType,
            $wrongText,
            $blankText,
            $extraSpeaker,
            $objectSegments,
            $tooManySegments,
            $longSegment,
        ] as $data) {
            $response = $this->gatewayForJson(
                $this->encodeJson($data)
            )->generate(
                $this->makeRequest()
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

    public function test_empty_or_truncated_stream_is_rejected(): void
    {
        $json = $this->encodeJson(
            $this->responseData()
        );

        foreach ([
            [],
            ['', ' '],
            ['{"scene_id":11,'],
            str_split(
                substr($json, 0, -1),
                10
            ),
        ] as $deltas) {
            $received = [];

            $response = $this->gatewayForDeltas(
                $deltas
            )->stream(
                $this->makeRequest(),
                function (NarrativeSegment $segment) use (&$received): void {
                    $received[] = $segment;
                }
            );

            $this->assertInvalidOutput(
                $response
            );

            $this->assertSame(
                [],
                $received
            );
        }
    }

    public function test_stream_rejects_non_string_deltas(): void
    {
        $received = [];

        $response = $this->gatewayForDeltas([
            '{"scene_id":11,',
            123,
        ])->stream(
            $this->makeRequest(),
            function (NarrativeSegment $segment) use (&$received): void {
                $received[] = $segment;
            }
        );

        $this->assertInvalidOutput(
            $response
        );

        $this->assertSame(
            [],
            $received
        );
    }

    public function test_stream_rejects_resource_limit_violations(): void
    {
        $tooManyDeltas = (
            static function (): iterable {
                for (
                    $i = 0;
                    $i <= NarrativeJsonCodec::MAX_DELTAS;
                    $i++
                ) {
                    yield '';
                }
            }
        )();

        $oversized = [
            str_repeat(
                'x',
                NarrativeJsonCodec::MAX_RESPONSE_BYTES
            ),
            'x',
        ];

        foreach ([
            $tooManyDeltas,
            $oversized,
        ] as $deltas) {
            $received = [];

            $response = $this->gatewayForDeltas(
                $deltas
            )->stream(
                $this->makeRequest(),
                function (NarrativeSegment $segment) use (&$received): void {
                    $received[] = $segment;
                }
            );

            $this->assertInvalidOutput(
                $response
            );

            $this->assertSame(
                [],
                $received
            );
        }
    }

    public function test_generate_rejects_empty_corrupt_and_oversized_json(): void
    {
        foreach ([
            '',
            '{"segments":',
            str_repeat(
                'x',
                NarrativeJsonCodec::MAX_RESPONSE_BYTES + 1
            ),
        ] as $json) {
            $response = $this->gatewayForJson(
                $json
            )->generate(
                $this->makeRequest()
            );

            $this->assertInvalidOutput(
                $response
            );
        }
    }

    public function test_provider_failure_does_not_expose_raw_exception(): void
    {
        $descriptor = $this->makeDescriptor();

        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->willThrowException(
                new AiProviderException(
                    'Provider failed with synthetic-secret.'
                )
            );

        $response = $this->makeGateway(
            $transport,
            $descriptor
        )->generate(
            $this->makeRequest()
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

        $this->assertSame(
            [],
            $response->segments
        );

        $this->assertStringNotContainsString(
            'synthetic-secret',
            $this->encodeJson($response)
        );
    }

    public function test_stream_failures_discard_buffer_even_after_complete_json(): void
    {
        $json = $this->encodeJson(
            $this->responseData()
        );

        $cases = [
            ['timeout', true],
            ['cancelled', false],
            ['unavailable', true],
            ['invalid_output', false],
        ];

        foreach ($cases as [$code, $retryable]) {
            /*
             * Test both a partial response and a
             * complete JSON document followed by failure.
             */
            foreach ([
                substr($json, 0, 20),
                $json,
            ] as $payload) {
                $deltas = (
                    static function () use ($payload, $code): iterable {
                        yield $payload;

                        throw new NarrativeTransportException(
                            $code
                        );
                    }
                )();

                $received = [];

                $response = $this->gatewayForDeltas(
                    $deltas
                )->stream(
                    $this->makeRequest(),
                    function (NarrativeSegment $segment) use (&$received): void {
                        $received[] = $segment;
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

                $this->assertSame(
                    [],
                    $response->segments
                );

                $this->assertSame(
                    [],
                    $received
                );
            }
        }
    }

    public function test_stream_requires_streaming_capability(): void
    {
        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->never())
            ->method('send');

        $transport->expects($this->never())
            ->method('stream');

        $gateway = $this->makeGateway(
            $transport,
            $this->makeDescriptor(
                supportsStreaming: false
            )
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Narrative model does not support streaming.'
        );

        $gateway->stream(
            $this->makeRequest(),
            static function (NarrativeSegment $segment): void {}
        );
    }

    public function test_generate_rejects_descriptor_with_wrong_role(): void
    {
        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->never())
            ->method('send');

        $transport->expects($this->never())
            ->method('stream');

        $gateway = $this->makeGateway(
            $transport,
            $this->makeDescriptor(
                role: 'director'
            )
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Laravel AI narrator requires a configured structured model.'
        );

        $gateway->generate(
            $this->makeRequest()
        );
    }

    public function test_consumer_callback_failure_is_not_treated_as_provider_failure(): void
    {
        $json = $this->encodeJson(
            $this->responseData()
        );

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Consumer callback failed.'
        );

        $this->gatewayForDeltas([$json])->stream(
            $this->makeRequest(),
            static function (NarrativeSegment $segment): void {
                throw new RuntimeException(
                    'Consumer callback failed.'
                );
            }
        );
    }

    public function test_generate_preserves_typed_transport_timeout(): void
    {
        $transport = $this->createMock(
            NarrativeTransport::class
        );

        $transport->expects($this->once())
            ->method('send')
            ->willThrowException(
                new NarrativeTransportException(
                    'timeout'
                )
            );

        $transport->expects($this->never())
            ->method('stream');

        $response = $this->makeGateway(
            $transport,
            $this->makeDescriptor()
        )->generate(
            $this->makeRequest()
        );

        $this->assertNotNull(
            $response->error
        );

        $this->assertSame(
            'timeout',
            $response->error->code
        );

        $this->assertTrue(
            $response->error->retryable
        );

        $this->assertSame(
            [],
            $response->segments
        );
    }
}
