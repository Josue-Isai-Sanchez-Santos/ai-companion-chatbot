<?php

namespace App\Ai\Gateways;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\NarrativeGateway;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\Simulation\SimulationFixture;
use LogicException;

final class SimulatedNarrativeGateway implements NarrativeGateway
{
    public function __construct(
        private readonly AIRoleRouterContract $router,
        private readonly SimulationFixture $fixture,
    ) {}

    public function generate(
        NarrativeRequest $request
    ): NarrativeResponse {
        return $this->execute(
            $request,
            streaming: false
        );
    }

    private function execute(
        NarrativeRequest $request,
        bool $streaming,
    ): NarrativeResponse {
        $descriptor = $this->router->forRole(
            'narrator'
        );

        if (
            $descriptor->driver !== 'simulated'
            || $descriptor->status !== AIModelDescriptor::SIMULATED
        ) {
            throw new LogicException(
                'Simulated narrator requires a simulated model descriptor.'
            );
        }

        $descriptor->generationOptions();

        if (
            $streaming
            && ! $descriptor->supportsStreaming
        ) {
            throw new LogicException(
                'Narrative model does not support streaming.'
            );
        }

        $failure = $this->fixture
            ->narrativeScenario
            ->failure();

        $segments = $failure === null
            ? $this->segmentsFor($request)
            : [];

        $response = new NarrativeResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            speakerProfileId: $request->speakerProfileId,
            segments: $segments,
            metadata: new ProviderMetadata('simulated'),
            error: $failure,
        );

        $response->assertMatches(
            $request
        );

        return $response;
    }

    /**
     * @param  callable(NarrativeSegment): void  $onSegment
     */
    public function stream(
        NarrativeRequest $request,
        callable $onSegment
    ): NarrativeResponse {
        $response = $this->execute(
            $request,
            streaming: true
        );

        if ($response->error !== null) {
            /*
             * Some failure scenarios interrupt
             * generation after a partial result.
             */
            if (
                $this->fixture
                    ->narrativeScenario
                    ->emitsPartialSegments()
            ) {
                $segments = $this->segmentsFor(
                    $request
                );

                /*
                 * Emit only a strict prefix
                 * of the successful response.
                 */
                if (count($segments) > 1) {
                    $onSegment($segments[0]);
                }
            }

            return $response;
        }

        foreach ($response->segments as $segment) {
            $onSegment($segment);
        }

        return $response;
    }

    /**
     * @return list<NarrativeSegment>
     */
    private function segmentsFor(
        NarrativeRequest $request
    ): array {
        $fixtureSegments = $this->fixture
            ->narrativeFor(
                $request->speakerProfileId
            );

        if ($fixtureSegments !== null) {
            return $fixtureSegments;
        }

        /*
         * Stable fallback for participants
         * without a custom narrative fixture.
         */
        foreach ($request->participants as $participant) {
            if (
                $participant->profileId
                !== $request->speakerProfileId
            ) {
                continue;
            }

            $name = $participant->name;

            return [
                new NarrativeSegment(
                    type: 'thought',
                    text: 'Debo considerar lo que acaba de ocurrir.',
                ),

                new NarrativeSegment(
                    type: 'action',
                    text: "{$name} observa la escena en silencio.",
                ),

                new NarrativeSegment(
                    type: 'dialogue',
                    text: "Soy {$name}. Tengo algo que decir.",
                ),
            ];
        }

        throw new LogicException(
            'Narrative speaker was not found in the request.'
        );
    }
}
