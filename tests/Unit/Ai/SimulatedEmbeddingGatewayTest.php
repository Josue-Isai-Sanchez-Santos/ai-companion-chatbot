<?php

namespace Tests\Unit\Ai;

use App\Ai\Gateways\SimulatedEmbeddingGateway;
use App\Models\Memory;
use PHPUnit\Framework\TestCase;

final class SimulatedEmbeddingGatewayTest extends TestCase
{
    public function test_embedding_contains_exactly_1536_dimensions(): void
    {
        $gateway = new SimulatedEmbeddingGateway;

        $vector = $gateway->embed(
            'Mónica recuerda la conversación.'
        );

        $this->assertSame(
            1536,
            Memory::EMBEDDING_DIMENSIONS
        );

        $this->assertCount(
            1536,
            $vector
        );

        $this->assertTrue(
            array_is_list($vector)
        );

        foreach ($vector as $value) {
            $this->assertIsFloat(
                $value
            );

            $this->assertTrue(
                is_finite($value)
            );
        }

        $magnitude = sqrt(
            array_sum(
                array_map(
                    static fn (float $value): float => $value * $value,
                    $vector
                )
            )
        );

        $this->assertEqualsWithDelta(
            1.0,
            $magnitude,
            0.000000001
        );
    }

    public function test_embedding_is_deterministic_for_same_input(): void
    {
        $gateway = new SimulatedEmbeddingGateway;

        $first = $gateway->embed(
            'Recuerdo de Mónica.'
        );

        $second = $gateway->embed(
            'Recuerdo de Mónica.'
        );

        $third = (new SimulatedEmbeddingGateway)
            ->embed(
                '  RECUERDO DE MÓNICA.  '
            );

        $this->assertSame(
            $first,
            $second
        );

        $this->assertSame(
            $first,
            $third
        );
    }

    public function test_different_test_inputs_produce_different_vectors(): void
    {
        $gateway = new SimulatedEmbeddingGateway;

        $first = $gateway->embed(
            'astronomía planetas estrellas'
        );

        $second = $gateway->embed(
            'cocina frutas verduras'
        );

        $this->assertNotSame(
            $first,
            $second
        );
    }

    public function test_empty_input_returns_stable_normalized_vector(): void
    {
        $gateway = new SimulatedEmbeddingGateway;

        $first = $gateway->embed('');

        $second = $gateway->embed('   ');

        $this->assertCount(
            1536,
            $first
        );

        $this->assertSame(
            1.0,
            $first[0]
        );

        $this->assertSame(
            array_fill(0, 1535, 0.0),
            array_slice($first, 1)
        );

        $this->assertSame(
            $first,
            $second
        );
    }
}
