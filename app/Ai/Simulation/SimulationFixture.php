<?php

namespace App\Ai\Simulation;

use App\Ai\DTOs\NarrativeSegment;
use InvalidArgumentException;

final readonly class SimulationFixture
{
    /**
     * @param  list<int>  $speakerOrder
     * @param  array<int, list<NarrativeSegment>>  $narratives
     */
    public function __construct(
        public SimulationScenario $directorScenario =
            SimulationScenario::Success,

        public SimulationScenario $narrativeScenario =
            SimulationScenario::Success,

        public array $speakerOrder = [],

        public array $narratives = [],
    ) {
        if (! array_is_list($speakerOrder)) {
            throw new InvalidArgumentException(
                'Fixture speaker order must be a list.'
            );
        }

        $seen = [];

        foreach ($speakerOrder as $profileId) {
            if (
                ! is_int($profileId)
                || $profileId < 1
                || in_array($profileId, $seen, true)
            ) {
                throw new InvalidArgumentException(
                    'Fixture contains an invalid or repeated speaker ID.'
                );
            }

            $seen[] = $profileId;
        }

        foreach ($narratives as $profileId => $segments) {
            if (
                ! is_int($profileId)
                || $profileId < 1
            ) {
                throw new InvalidArgumentException(
                    'Fixture contains an invalid narrative profile ID.'
                );
            }

            if (
                ! is_array($segments)
                || ! array_is_list($segments)
                || $segments === []
            ) {
                throw new InvalidArgumentException(
                    'Fixture narrative must contain a non-empty segment list.'
                );
            }

            foreach ($segments as $segment) {
                if (! $segment instanceof NarrativeSegment) {
                    throw new InvalidArgumentException(
                        'Fixture contains an invalid narrative segment.'
                    );
                }
            }
        }
    }

    public function narrativeFor(
        int $profileId
    ): ?array {
        return $this->narratives[$profileId] ?? null;
    }
}
