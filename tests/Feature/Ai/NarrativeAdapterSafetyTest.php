<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Contracts\NarrativeGateway;
use App\Ai\Contracts\NarrativeTransport;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\Gateways\SimulatedNarrativeGateway;
use App\Ai\Narrative\NarrativeAgent;
use App\Ai\Narrative\NarrativeJsonCodec;
use App\Ai\Transports\LaravelAiNarrativeTransport;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

final class NarrativeAdapterSafetyTest extends TestCase
{
    public function test_active_narrator_remains_simulated(): void
    {
        $this->assertInstanceOf(
            SimulatedNarrativeGateway::class,
            app(NarrativeGateway::class)
        );

        $this->assertFalse(
            $this->app->bound(
                NarrativeTransport::class
            )
        );
    }

    public function test_narrative_agent_declares_structured_output_schema(): void
    {
        $agent = new NarrativeAgent;

        $factory = new JsonSchemaTypeFactory;

        $properties = $agent->schema(
            $factory
        );

        $this->assertSame(
            NarrativeJsonCodec::RESPONSE_FIELDS,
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
            NarrativeJsonCodec::RESPONSE_FIELDS,
            $schema['required']
        );

        $this->assertSame(
            'integer',
            $schema['properties']['speaker_profile_id']['type']
        );

        $this->assertSame(
            'array',
            $schema['properties']['segments']['type']
        );

        $items = $schema['properties']['segments']['items'];

        $this->assertSame(
            'object',
            $items['type']
        );

        $this->assertEqualsCanonicalizing(
            NarrativeJsonCodec::SEGMENT_FIELDS,
            $items['required']
        );

        $this->assertSame(
            NarrativeJsonCodec::SEGMENT_TYPES,
            $items['properties']['type']['enum']
        );

        $this->assertSame(
            'string',
            $items['properties']['text']['type']
        );
    }

    public function test_real_narrative_transport_blocks_generate_and_stream(): void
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

        $descriptor = new AIModelDescriptor(
            role: 'narrator',
            driver: 'laravel',
            provider: 'fixture-provider',
            model: 'fixture/narrator',
            timeout: 120,
            contextWindow: null,
            supportsStreaming: true,
            supportsStructuredOutput: true,
            outputFormat: 'segments',
            supportsCancellation: false,
            status: AIModelDescriptor::CONFIGURED,
        );

        $transport = new LaravelAiNarrativeTransport(
            new NarrativeAgent
        );

        foreach (['send', 'stream'] as $method) {
            try {
                $transport->{$method}(
                    '{}',
                    $descriptor
                );

                $this->fail(
                    "Real narrative transport [{$method}] must remain disabled."
                );
            } catch (LogicException $exception) {
                $this->assertSame(
                    'Real narrative inference is disabled during development.',
                    $exception->getMessage()
                );
            }
        }

        Http::assertNothingSent();
    }
}
