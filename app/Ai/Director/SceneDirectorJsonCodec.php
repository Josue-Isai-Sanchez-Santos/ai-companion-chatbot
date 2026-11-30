<?php

declare(strict_types=1);

namespace App\Ai\Director;

use App\Ai\DTOs\GenerationProfile;
use App\Ai\DTOs\ProviderMetadata;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class SceneDirectorJsonCodec
{
    public const RESPONSE_FIELDS = [
        'scene_id',
        'turn_id',
        'next_speaker_profile_id',
        'reason',
        'continue_scene',
        'requires_user_input',
    ];

    public const REASONS = [
        'explicit_address',
        'scene_flow',
        'waiting_for_user',
        'no_available_speaker',
    ];

    private const MAX_RESPONSE_BYTES =
        GenerationProfile::DIRECTOR_MAX_RESPONSE_BYTES;

    /**
     * Encode a validated director request.
     */
    public function encode(
        SceneDirectorRequest $request
    ): string {
        try {
            return json_encode(
                $request,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException) {
            throw new InvalidArgumentException(
                'Director request cannot be serialized.'
            );
        }
    }

    /**
     * Decode and validate an untrusted provider response.
     */
    public function decode(
        string $json,
        SceneDirectorRequest $request,
        ProviderMetadata $metadata,
        ?int $maxResponseBytes = null,
    ): SceneDirectorResponse {
        $limit = min(
            $maxResponseBytes ?? self::MAX_RESPONSE_BYTES,
            self::MAX_RESPONSE_BYTES
        );

        if (
            $limit < 1
            || trim($json) === ''
            || strlen($json) > $limit
        ) {
            throw new InvalidArgumentException(
                'Invalid director response size.'
            );
        }

        // Continúa aquí con el try existente de json_decode().

        try {
            $decoded = json_decode(
                $json,
                false,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new InvalidArgumentException(
                'Director response contains invalid JSON.'
            );
        }

        if (! $decoded instanceof stdClass) {
            throw new InvalidArgumentException(
                'Director response must be a JSON object.'
            );
        }

        $data = (array) $decoded;

        $this->validateFields(
            $data
        );

        $this->validateTypes(
            $data
        );

        /*
         * Metadata comes from application configuration,
         * never from the model's generated JSON.
         */
        $response = new SceneDirectorResponse(
            sceneId: $data['scene_id'],
            turnId: $data['turn_id'],
            nextSpeakerProfileId: $data['next_speaker_profile_id'],
            reason: $data['reason'],
            continueScene: $data['continue_scene'],
            requiresUserInput: $data['requires_user_input'],
            metadata: $metadata,
        );

        /*
         * Validate scene, turn, speaker presence
         * and intervention budget.
         */
        $response->assertMatches(
            $request
        );

        $this->validateExplicitRecipient(
            $request,
            $response
        );

        return $response;
    }

    private function validateFields(
        array $data
    ): void {
        if (
            count($data) !== count(self::RESPONSE_FIELDS)
            || array_diff(
                self::RESPONSE_FIELDS,
                array_keys($data)
            ) !== []
        ) {
            throw new InvalidArgumentException(
                'Director response contains missing or unexpected fields.'
            );
        }
    }

    private function validateTypes(
        array $data
    ): void {
        if (
            ! is_int($data['scene_id'])
            || ! is_int($data['turn_id'])
            || (
                $data['next_speaker_profile_id'] !== null
                && ! is_int($data['next_speaker_profile_id'])
            )
            || ! is_string($data['reason'])
            || ! in_array(
                $data['reason'],
                self::REASONS,
                true
            )
            || ! is_bool($data['continue_scene'])
            || ! is_bool($data['requires_user_input'])
        ) {
            throw new InvalidArgumentException(
                'Director response contains invalid field types or values.'
            );
        }
    }

    private function validateExplicitRecipient(
        SceneDirectorRequest $request,
        SceneDirectorResponse $response,
    ): void {
        $speakerId = $response->nextSpeakerProfileId;

        if ($speakerId === null) {
            return;
        }

        $explicitRecipients =
            $request->explicitRecipientProfileIds;

        if ($explicitRecipients !== []) {
            if (
                ! in_array(
                    $speakerId,
                    $explicitRecipients,
                    true
                )
                || $response->reason !== 'explicit_address'
            ) {
                throw new InvalidArgumentException(
                    'Director response violates explicit recipient routing.'
                );
            }

            return;
        }

        if ($response->reason === 'explicit_address') {
            throw new InvalidArgumentException(
                'Director response claims an unknown explicit address.'
            );
        }
    }
}
