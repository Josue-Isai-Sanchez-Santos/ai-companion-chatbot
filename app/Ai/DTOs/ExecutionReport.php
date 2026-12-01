<?php

declare(strict_types=1);

namespace App\Ai\DTOs;

use JsonSerializable;

final readonly class ExecutionReport implements JsonSerializable
{
    /**
     * @param  list<NarrativeResponse>  $interventions
     */
    public function __construct(
        public string $requestId,
        public int $sceneId,
        public int $turnId,
        public string $status,
        public int $attemptsUsed,
        public ?int $remainingInterventions,
        public array $interventions,
        public ?InferenceFailure $error = null,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'request_id' => $this->requestId,
            'scene_id' => $this->sceneId,
            'turn_id' => $this->turnId,
            'status' => $this->status,
            'attempts_used' => $this->attemptsUsed,
            'remaining_interventions' => $this->remainingInterventions,
            'interventions' => $this->interventions,
            'error' => $this->error,
        ];
    }
}
