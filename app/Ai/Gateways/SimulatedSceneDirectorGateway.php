<?php

namespace App\Ai\Gateways;

use App\Ai\Contracts\AIRoleRouterContract;
use App\Ai\Contracts\SceneDirectorGateway;
use App\Ai\DTOs\AIModelDescriptor;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Simulation\SimulationFixture;
use LogicException;

final class SimulatedSceneDirectorGateway implements SceneDirectorGateway
{
    public function __construct(
        private readonly AIRoleRouterContract $router,
        private readonly SimulationFixture $fixture,
    ) {}

    public function decide(
        SceneDirectorRequest $request
    ): SceneDirectorResponse {
        $descriptor = $this->router->forRole(
            'director'
        );

        if (
            $descriptor->driver !== 'simulated'
            || $descriptor->status !== AIModelDescriptor::SIMULATED
        ) {
            throw new LogicException(
                'Simulated director requires a simulated model descriptor.'
            );
        }
        $descriptor->generationOptions();
        $response = $this->buildResponse(
            $request
        );

        $response->assertMatches(
            $request
        );

        return $response;
    }

    private function buildResponse(
        SceneDirectorRequest $request
    ): SceneDirectorResponse {
        $failure = $this->fixture
            ->directorScenario
            ->failure();

        if ($failure !== null) {
            return new SceneDirectorResponse(
                sceneId: $request->sceneId,
                turnId: $request->turnId,
                nextSpeakerProfileId: null,
                reason: null,
                continueScene: false,
                requiresUserInput: false,
                metadata: new ProviderMetadata('simulated'),
                error: $failure,
            );
        }

        if ($request->remainingInterventions === 0) {
            return $this->pause(
                $request,
                'waiting_for_user'
            );
        }

        $present = [];

        foreach ($request->participants as $participant) {
            if ($participant->present) {
                $present[$participant->profileId] = true;
            }
        }

        if ($present === []) {
            return $this->pause(
                $request,
                'no_available_speaker'
            );
        }

        /*
         * Explicit recipients take priority.
         */
        if ($request->explicitRecipientProfileIds !== []) {
            foreach ($request->explicitRecipientProfileIds as $profileId) {
                if (isset($present[$profileId])) {
                    return $this->selectSpeaker(
                        $request,
                        $profileId,
                        'explicit_address'
                    );
                }
            }

            /*
             * Do not redirect an explicit address
             * to an unrelated participant.
             */
            return $this->pause(
                $request,
                'no_available_speaker'
            );
        }

        /*
         * Use the order explicitly defined
         * by the fixture.
         */
        foreach ($this->fixture->speakerOrder as $profileId) {
            if (isset($present[$profileId])) {
                return $this->selectSpeaker(
                    $request,
                    $profileId,
                    'scene_flow'
                );
            }
        }

        /*
         * Stable fallback when the fixture
         * does not specify an available speaker.
         */
        $availableIds = array_keys($present);

        sort($availableIds, SORT_NUMERIC);

        return $this->selectSpeaker(
            $request,
            $availableIds[0],
            'scene_flow'
        );
    }

    private function selectSpeaker(
        SceneDirectorRequest $request,
        int $profileId,
        string $reason
    ): SceneDirectorResponse {
        return new SceneDirectorResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            nextSpeakerProfileId: $profileId,
            reason: $reason,
            continueScene: true,
            requiresUserInput: false,
            metadata: new ProviderMetadata('simulated'),
        );
    }

    private function pause(
        SceneDirectorRequest $request,
        string $reason
    ): SceneDirectorResponse {
        return new SceneDirectorResponse(
            sceneId: $request->sceneId,
            turnId: $request->turnId,
            nextSpeakerProfileId: null,
            reason: $reason,
            continueScene: false,
            requiresUserInput: true,
            metadata: new ProviderMetadata('simulated'),
        );
    }
}
