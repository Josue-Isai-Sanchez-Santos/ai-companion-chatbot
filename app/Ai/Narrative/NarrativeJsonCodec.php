<?php

declare(strict_types=1);

namespace App\Ai\Narrative;

use App\Ai\DTOs\GenerationProfile;
use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\NarrativeSegment;
use App\Ai\DTOs\ProviderMetadata;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class NarrativeJsonCodec
{
    public const RESPONSE_FIELDS = [
        'scene_id',
        'turn_id',
        'speaker_profile_id',
        'segments',
    ];

    public const SEGMENT_FIELDS = [
        'type',
        'text',
    ];

    public const SEGMENT_TYPES = [
        'thought',
        'action',
        'dialogue',
    ];

    public const MAX_RESPONSE_BYTES =
        GenerationProfile::NARRATOR_MAX_RESPONSE_BYTES;

    public const MAX_SEGMENTS = 16;

    public const MAX_DELTAS = 32768;

    public function encode(
        NarrativeRequest $request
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
                'Narrative request cannot be serialized.'
            );
        }
    }

    public function decode(
        string $json,
        NarrativeRequest $request,
        ProviderMetadata $metadata,
        ?int $maxResponseBytes = null,
    ): NarrativeResponse {
        $limit = $this->responseLimit(
            $maxResponseBytes
        );

        if (
            trim($json) === ''
            || strlen($json) > $limit
        ) {
            throw new InvalidArgumentException(
                'Invalid narrative response size.'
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
                'Narrative response contains invalid JSON.'
            );
        }

        $data = $this->validatedObject(
            $decoded,
            self::RESPONSE_FIELDS
        );

        $this->validateIdentity(
            $data,
            $request
        );

        $segments = $this->decodeSegments(
            $data['segments']
        );

        $response = new NarrativeResponse(
            sceneId: $data['scene_id'],
            turnId: $data['turn_id'],
            speakerProfileId: $data['speaker_profile_id'],
            segments: $segments,
            metadata: $metadata,
        );

        $response->assertMatches(
            $request
        );

        return $response;
    }

    /**
     * Reconstruct one JSON document from ordered
     * provider text fragments.
     */
    public function collectDeltas(
        iterable $deltas,
        ?int $maxResponseBytes = null,
    ): string {
        $limit = $this->responseLimit(
            $maxResponseBytes
        );

        $buffer = '';
        $count = 0;

        foreach ($deltas as $delta) {
            $count++;

            if ($count > self::MAX_DELTAS) {
                throw new InvalidArgumentException(
                    'Narrative stream contains too many deltas.'
                );
            }

            if (! is_string($delta)) {
                throw new InvalidArgumentException(
                    'Narrative stream contains an invalid delta.'
                );
            }

            if (
                strlen($delta)
                > $limit - strlen($buffer)
            ) {
                throw new InvalidArgumentException(
                    'Narrative stream exceeds the response size limit.'
                );
            }

            $buffer .= $delta;
        }

        return $buffer;
    }

    private function responseLimit(
        ?int $requestedLimit
    ): int {
        $limit = min(
            $requestedLimit ?? self::MAX_RESPONSE_BYTES,
            self::MAX_RESPONSE_BYTES
        );

        if ($limit < 1) {
            throw new InvalidArgumentException(
                'Invalid narrative response limit.'
            );
        }

        return $limit;
    }

    private function validatedObject(
        mixed $value,
        array $expectedFields,
    ): array {
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException(
                'Narrative response must contain JSON objects.'
            );
        }

        $data = (array) $value;

        if (
            count($data) !== count($expectedFields)
            || array_diff(
                $expectedFields,
                array_keys($data)
            ) !== []
        ) {
            throw new InvalidArgumentException(
                'Narrative response contains missing or unexpected fields.'
            );
        }

        return $data;
    }

    private function validateIdentity(
        array $data,
        NarrativeRequest $request,
    ): void {
        if (
            ! is_int($data['scene_id'])
            || ! is_int($data['turn_id'])
            || ! is_int($data['speaker_profile_id'])
        ) {
            throw new InvalidArgumentException(
                'Narrative response contains invalid identity types.'
            );
        }

        if (
            $data['scene_id'] !== $request->sceneId
            || $data['turn_id'] !== $request->turnId
            || $data['speaker_profile_id'] !== $request->speakerProfileId
        ) {
            throw new InvalidArgumentException(
                'Narrative response does not match the selected speaker or scene.'
            );
        }
    }

    /**
     * @return list<NarrativeSegment>
     */
    private function decodeSegments(
        mixed $segments
    ): array {
        if (
            ! is_array($segments)
            || ! array_is_list($segments)
            || $segments === []
            || count($segments) > self::MAX_SEGMENTS
        ) {
            throw new InvalidArgumentException(
                'Invalid narrative segment list.'
            );
        }

        $result = [];

        foreach ($segments as $segment) {
            $data = $this->validatedObject(
                $segment,
                self::SEGMENT_FIELDS
            );

            if (
                ! is_string($data['type'])
                || ! in_array(
                    $data['type'],
                    self::SEGMENT_TYPES,
                    true
                )
                || ! is_string($data['text'])
            ) {
                throw new InvalidArgumentException(
                    'Narrative segment contains invalid field types.'
                );
            }

            $result[] = new NarrativeSegment(
                type: $data['type'],
                text: $data['text'],
            );
        }

        return $result;
    }
}
