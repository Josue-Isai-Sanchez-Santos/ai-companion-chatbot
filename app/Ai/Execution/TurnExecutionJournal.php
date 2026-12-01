<?php

declare(strict_types=1);

namespace App\Ai\Execution;

use App\Ai\DTOs\ExecutionReport;
use App\Ai\DTOs\InferenceFailure;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use LogicException;
use RuntimeException;
use Throwable;

final class TurnExecutionJournal
{
    private const VERSION = 1;

    private function __construct(
        private readonly FileExecutionStore $store,
        private readonly SceneDirectorRequest $initial,
        private array $state,
    ) {}

    public static function open(
        FileExecutionStore $store,
        SceneDirectorRequest $request,
        string $routeHash,
    ): self {
        $input = $request->jsonSerialize();

        /*
         * Budget is maintained separately and may
         * be reduced, but cannot be refilled.
         */
        unset(
            $input['max_interventions'],
            $input['remaining_interventions']
        );

        $inputHash = self::fingerprint($input);

        $state = $store->loadJournal(
            $request->sceneId,
            $request->turnId
        );

        $state ??= [
            'version' => self::VERSION,
            'scene_id' => $request->sceneId,
            'turn_id' => $request->turnId,
            'input_hash' => $inputHash,
            'route_hash' => $routeHash,
            'confirmed' => [],
            'pending' => null,
            'blocked' => null,
            'receipts' => [],
        ];

        $journal = new self(
            $store,
            $request,
            $state
        );

        if (
            ! $journal->validHash(
                $state['input_hash'] ?? null
            )
            || ! $journal->validHash(
                $state['route_hash'] ?? null
            )
        ) {
            throw new RuntimeException(
                'AI execution journal has invalid identity.'
            );
        }

        if (
            $state['input_hash'] !== $inputHash
            || $state['route_hash'] !== $routeHash
        ) {
            throw new LogicException(
                'Execution recovery identity or configuration changed.'
            );
        }

        $journal->validateState();

        return $journal;
    }

    public static function fingerprint(
        mixed $value
    ): string {
        return hash(
            'sha256',
            json_encode(
                $value,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
            )
        );
    }

    public function start(): void
    {
        $this->commit($this->state);
    }

    public function confirmedCount(): int
    {
        return count(
            $this->state['confirmed']
        );
    }

    /**
     * @return list<NarrativeResponse>
     */
    public function responses(): array
    {
        return array_map(
            fn (array $data): NarrativeResponse => $this->restoreResponse($data),
            $this->state['confirmed']
        );
    }

    public function blockedFailure(): ?InferenceFailure
    {
        return $this->restoreFailure(
            $this->state['blocked']
        );
    }

    public function pendingDecision(): ?SceneDirectorResponse
    {
        $pending = $this->state['pending'];

        if ($pending === null) {
            return null;
        }

        return new SceneDirectorResponse(
            sceneId: $this->initial->sceneId,
            turnId: $this->initial->turnId,
            nextSpeakerProfileId: $pending['speaker_id'],
            reason: $pending['reason'],
            continueScene: true,
            requiresUserInput: false,
            metadata: new ProviderMetadata('simulated'),
        );
    }

    public function select(
        SceneDirectorResponse $decision
    ): void {
        if (
            $this->state['pending'] !== null
            || $decision->nextSpeakerProfileId === null
            || $decision->error !== null
        ) {
            throw new LogicException(
                'Cannot replace a pending narrative decision.'
            );
        }

        $this->validateSpeaker(
            $decision->nextSpeakerProfileId,
            $decision->reason
        );

        $next = $this->state;

        $next['pending'] = [
            'speaker_id' => $decision->nextSpeakerProfileId,
            'reason' => $decision->reason,
            'request_hash' => null,
        ];

        $this->commit($next);
    }

    public function pinNarrative(
        NarrativeRequest $request
    ): void {
        $pending = $this->state['pending'];

        if (
            $pending === null
            || $request->speakerProfileId
                !== $pending['speaker_id']
        ) {
            throw new LogicException(
                'Narrative request does not match pending speaker.'
            );
        }

        $data = $request->jsonSerialize();

        /*
         * A retry has less remaining budget.
         * All other request data must match.
         */
        unset(
            $data['remaining_interventions']
        );

        $hash = self::fingerprint($data);

        if (
            $pending['request_hash'] !== null
            && $pending['request_hash'] !== $hash
        ) {
            throw new LogicException(
                'Pending narrative request changed during recovery.'
            );
        }

        if ($pending['request_hash'] === null) {
            $next = $this->state;

            $next['pending']['request_hash'] = $hash;

            $this->commit($next);
        }
    }

    public function confirm(
        NarrativeResponse $response
    ): void {
        $pending = $this->state['pending'];

        if (
            $pending === null
            || $pending['request_hash'] === null
            || $response->error !== null
            || $response->sceneId !== $this->initial->sceneId
            || $response->turnId !== $this->initial->turnId
            || $response->speakerProfileId
                !== $pending['speaker_id']
            || $response->metadata->driver !== 'simulated'
            || $this->confirmedCount() >= 6
        ) {
            throw new LogicException(
                'Cannot confirm invalid narrative intervention.'
            );
        }

        /*
         * Store only plain JSON data, not serialized
         * executable PHP objects.
         */
        $data = json_decode(
            json_encode(
                $response,
                JSON_THROW_ON_ERROR
            ),
            true,
            32,
            JSON_THROW_ON_ERROR
        );

        $this->restoreResponse($data);

        $next = $this->state;

        $next['confirmed'][] = $data;

        /*
         * Confirmation and removal of the pending
         * decision are committed together.
         */
        $next['pending'] = null;

        $this->commit($next);
    }

    public function hasReceipt(
        string $requestId
    ): bool {
        return array_key_exists(
            $requestId,
            $this->state['receipts']
        );
    }

    public function replay(
        string $requestId,
        string $requestHash,
    ): ?ExecutionReport {
        if (! $this->hasReceipt($requestId)) {
            return null;
        }

        $receipt = $this->state['receipts'][$requestId];

        $this->validateReceipt($receipt);

        if ($receipt['request_hash'] !== $requestHash) {
            return null;
        }

        return $this->makeReport(
            $requestId,
            $receipt
        );
    }

    public function record(
        string $requestId,
        string $requestHash,
        string $status,
        int $attempts,
        ?int $remaining,
        int $start,
        ?InferenceFailure $error,
    ): ExecutionReport {
        if ($this->hasReceipt($requestId)) {
            throw new LogicException(
                'Execution receipt already exists.'
            );
        }

        $receipt = [
            'request_hash' => $requestHash,
            'status' => $status,
            'attempts' => $attempts,
            'remaining' => $remaining,
            'start' => $start,
            'end' => $this->confirmedCount(),
            'error' => $error?->jsonSerialize(),
        ];

        $this->validateReceipt($receipt);

        $next = $this->state;

        $next['receipts'][$requestId] = $receipt;

        /*
         * A terminal failure after work has started
         * must not silently replace the selected author.
         */
        if (
            $attempts > 0
            && $error !== null
            && ! $error->retryable
            && ! in_array(
                $error->code,
                ['configuration', 'budget_exhausted'],
                true
            )
        ) {
            $next['blocked'] = $error->jsonSerialize();
        }

        $this->commit($next);

        return $this->makeReport(
            $requestId,
            $receipt
        );
    }

    private function makeReport(
        string $requestId,
        array $receipt,
    ): ExecutionReport {
        $responses = array_slice(
            $this->responses(),
            0,
            $receipt['end']
        );

        $confirmed = [];

        foreach ($responses as $index => $response) {
            $confirmed[] = [
                'intervention_id' => $this->initial->sceneId
                    .':'
                    .$this->initial->turnId
                    .':'
                    .($index + 1),
                'response' => $response,
            ];
        }

        return new ExecutionReport(
            requestId: $requestId,
            sceneId: $this->initial->sceneId,
            turnId: $this->initial->turnId,
            status: $receipt['status'],
            attemptsUsed: $receipt['attempts'],
            remainingInterventions: $receipt['remaining'],
            interventions: array_slice(
                $responses,
                $receipt['start'],
                $receipt['end'] - $receipt['start']
            ),
            error: $this->restoreFailure(
                $receipt['error']
            ),
            confirmedInterventions: $confirmed,
        );
    }

    private function validateState(): void
    {
        $state = $this->state;

        if (
            array_keys($state) !== [
                'version',
                'scene_id',
                'turn_id',
                'input_hash',
                'route_hash',
                'confirmed',
                'pending',
                'blocked',
                'receipts',
            ]
            || $state['version'] !== self::VERSION
            || $state['scene_id'] !== $this->initial->sceneId
            || $state['turn_id'] !== $this->initial->turnId
            || ! $this->validHash($state['input_hash'])
            || ! $this->validHash($state['route_hash'])
            || ! is_array($state['confirmed'])
            || ! array_is_list($state['confirmed'])
            || count($state['confirmed']) > 6
            || ! is_array($state['receipts'])
        ) {
            throw new RuntimeException(
                'AI execution journal has invalid state.'
            );
        }

        foreach ($state['confirmed'] as $response) {
            $this->restoreResponse($response);
        }

        $pending = $state['pending'];

        if ($pending !== null) {
            if (
                ! is_array($pending)
                || array_keys($pending) !== [
                    'speaker_id',
                    'reason',
                    'request_hash',
                ]
                || ! is_int($pending['speaker_id'])
                || (
                    $pending['request_hash'] !== null
                    && ! $this->validHash(
                        $pending['request_hash']
                    )
                )
            ) {
                throw new RuntimeException(
                    'AI execution journal has invalid pending decision.'
                );
            }

            $this->validateSpeaker(
                $pending['speaker_id'],
                $pending['reason']
            );
        }

        $this->restoreFailure(
            $state['blocked']
        );

        foreach (
            $state['receipts'] as $requestId => $receipt
        ) {
            if (! is_string($requestId)) {
                throw new RuntimeException(
                    'AI execution journal has an invalid receipt ID.'
                );
            }

            FileExecutionStore::validateRequestId(
                $requestId
            );

            $this->validateReceipt($receipt);
        }
    }

    private function validateReceipt(
        mixed $receipt
    ): void {
        if (
            ! is_array($receipt)
            || array_keys($receipt) !== [
                'request_hash',
                'status',
                'attempts',
                'remaining',
                'start',
                'end',
                'error',
            ]
            || ! $this->validHash(
                $receipt['request_hash']
            )
            || ! in_array(
                $receipt['status'],
                [
                    'budget_exhausted',
                    'waiting_for_user',
                    'cancelled',
                    'failed',
                ],
                true
            )
            || ! is_int($receipt['attempts'])
            || $receipt['attempts'] < 0
            || $receipt['attempts'] > 6
            || (
                $receipt['remaining'] !== null
                && (
                    ! is_int($receipt['remaining'])
                    || $receipt['remaining'] < 0
                    || $receipt['remaining'] > 6
                )
            )
            || ! is_int($receipt['start'])
            || ! is_int($receipt['end'])
            || $receipt['start'] < 0
            || $receipt['end'] < $receipt['start']
            || $receipt['end'] > $this->confirmedCount()
            || (
                $receipt['attempts']
                < $receipt['end'] - $receipt['start']
            )
        ) {
            throw new RuntimeException(
                'AI execution journal has an invalid receipt.'
            );
        }

        $failure = $this->restoreFailure(
            $receipt['error']
        );

        if (
            ($receipt['status'] === 'failed' && $failure === null)
            || (
                $receipt['status'] === 'cancelled'
                && $failure?->code !== 'cancelled'
            )
            || (
                $receipt['status'] === 'waiting_for_user'
                && $failure !== null
            )
            || (
                $receipt['status'] === 'budget_exhausted'
                && $failure !== null
                && $failure->code !== 'budget_exhausted'
            )
        ) {
            throw new RuntimeException(
                'AI execution journal receipt status is inconsistent.'
            );
        }
    }

    private function restoreResponse(
        mixed $data
    ): NarrativeResponse {
        try {
            if (
                ! is_array($data)
                || ! is_array($data['segments'] ?? null)
                || ! array_is_list($data['segments'])
                || ! is_array($data['metadata'] ?? null)
                || ($data['error'] ?? null) !== null
            ) {
                throw new RuntimeException(
                    'Invalid stored narrative response.'
                );
            }

            $segments = [];

            foreach ($data['segments'] as $segment) {
                $segments[] = new NarrativeSegment(
                    type: $segment['type'],
                    text: $segment['text'],
                );
            }

            $metadata = $data['metadata'];

            $response = new NarrativeResponse(
                sceneId: $data['scene_id'],
                turnId: $data['turn_id'],
                speakerProfileId: $data['speaker_profile_id'],
                segments: $segments,
                metadata: new ProviderMetadata(
                    driver: $metadata['driver'],
                    provider: $metadata['provider'],
                    model: $metadata['model'],
                    inputTokens: $metadata['input_tokens'],
                    outputTokens: $metadata['output_tokens'],
                    latencyMs: $metadata['latency_ms'],
                ),
            );

            if (
                $response->sceneId !== $this->initial->sceneId
                || $response->turnId !== $this->initial->turnId
                || $response->metadata->driver !== 'simulated'
            ) {
                throw new RuntimeException(
                    'Stored narrative identity is invalid.'
                );
            }

            $this->validateSpeaker(
                $response->speakerProfileId,
                $this->initial->explicitRecipientProfileIds !== []
                    ? 'explicit_address'
                    : 'scene_flow'
            );

            $roundTrip = json_decode(
                json_encode(
                    $response,
                    JSON_THROW_ON_ERROR
                ),
                true,
                32,
                JSON_THROW_ON_ERROR
            );

            if ($roundTrip !== $data) {
                throw new RuntimeException(
                    'Stored narrative structure is invalid.'
                );
            }

            return $response;
        } catch (Throwable) {
            throw new RuntimeException(
                'AI execution journal contains invalid narrative data.'
            );
        }
    }

    private function restoreFailure(
        mixed $data
    ): ?InferenceFailure {
        if ($data === null) {
            return null;
        }

        if (
            ! is_array($data)
            || array_keys($data) !== [
                'code',
                'retryable',
            ]
            || ! is_string($data['code'])
            || ! is_bool($data['retryable'])
        ) {
            throw new RuntimeException(
                'AI execution journal contains an invalid failure.'
            );
        }

        try {
            $failure = InferenceFailure::normalized(
                $data['code'],
                $data['retryable']
            );
        } catch (Throwable) {
            throw new RuntimeException(
                'AI execution journal contains an unknown failure.'
            );
        }

        if ($failure->jsonSerialize() !== $data) {
            throw new RuntimeException(
                'AI execution journal failure is inconsistent.'
            );
        }

        return $failure;
    }

    private function validateSpeaker(
        int $speakerId,
        mixed $reason,
    ): void {
        $present = false;

        foreach ($this->initial->participants as $participant) {
            if (
                $participant->profileId === $speakerId
                && $participant->present
            ) {
                $present = true;

                break;
            }
        }

        $recipients = $this->initial
            ->explicitRecipientProfileIds;

        if (
            ! $present
            || (
                $recipients !== []
                && (
                    ! in_array(
                        $speakerId,
                        $recipients,
                        true
                    )
                    || $reason !== 'explicit_address'
                )
            )
            || (
                $recipients === []
                && $reason !== 'scene_flow'
            )
        ) {
            throw new RuntimeException(
                'AI execution journal contains an unauthorized speaker.'
            );
        }
    }

    private function validHash(
        mixed $value
    ): bool {
        return is_string($value)
            && preg_match(
                '/\A[a-f0-9]{64}\z/',
                $value
            ) === 1;
    }

    private function commit(
        array $next
    ): void {
        $this->store->saveJournal(
            $this->initial->sceneId,
            $this->initial->turnId,
            $next
        );

        /*
         * In-memory state changes only after
         * persistent storage succeeds.
         */
        $this->state = $next;
    }
}
