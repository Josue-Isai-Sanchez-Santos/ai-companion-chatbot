<?php

declare(strict_types=1);

namespace App\Ai\Execution;

use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;

final class FileExecutionStore
{
    private readonly string $directory;

    private readonly int $maxConcurrentTurns;

    private const MAX_JOURNAL_BYTES = 8 * 1024 * 1024;

    public function __construct(
        mixed $directory,
        mixed $maxConcurrentTurns,
    ) {
        if (
            ! is_string($directory)
            || trim($directory) === ''
        ) {
            throw new LogicException(
                'Invalid AI execution directory.'
            );
        }

        if (
            ! is_int($maxConcurrentTurns)
            || $maxConcurrentTurns < 1
            || $maxConcurrentTurns > 16
        ) {
            throw new LogicException(
                'AI execution capacity must be between 1 and 16.'
            );
        }

        if (
            ! is_dir($directory)
            && ! @mkdir($directory, 0700, true)
            && ! is_dir($directory)
        ) {
            throw new RuntimeException(
                'Cannot create AI execution directory.'
            );
        }

        $resolvedDirectory = realpath($directory);

        if (
            $resolvedDirectory === false
            || ! is_dir($resolvedDirectory)
            || ! is_writable($resolvedDirectory)
        ) {
            throw new RuntimeException(
                'AI execution directory is unavailable.'
            );
        }

        $this->directory = $resolvedDirectory;
        $this->maxConcurrentTurns = $maxConcurrentTurns;
    }

    public static function validateRequestId(
        string $requestId
    ): void {
        if (
            preg_match(
                '/\A[a-f0-9]{32}\z/',
                $requestId
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid AI execution request ID.'
            );
        }
    }

    /**
     * @return resource|null
     */
    public function tryScene(
        int $sceneId
    ): mixed {
        if ($sceneId < 1) {
            throw new InvalidArgumentException(
                'Invalid execution scene ID.'
            );
        }

        return $this->tryLock(
            "scene-{$sceneId}.lock"
        );
    }

    /**
     * Each slot is represented by one exclusive lock.
     *
     * @return resource|null
     */
    public function trySlot(): mixed
    {
        for (
            $slot = 1;
            $slot <= $this->maxConcurrentTurns;
            $slot++
        ) {
            $lock = $this->tryLock(
                "slot-{$slot}.lock"
            );

            if ($lock !== null) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * @return resource|null
     */
    private function tryLock(
        string $name
    ): mixed {
        $handle = @fopen(
            $this->path($name),
            'c+b'
        );

        if ($handle === false) {
            throw new RuntimeException(
                'Cannot open AI execution lock.'
            );
        }

        $wouldBlock = 0;

        if (
            flock(
                $handle,
                LOCK_EX | LOCK_NB,
                $wouldBlock
            )
        ) {
            return $handle;
        }

        fclose($handle);

        if ($wouldBlock === 1) {
            return null;
        }

        throw new RuntimeException(
            'Cannot acquire AI execution lock.'
        );
    }

    /**
     * @param  resource|null  $handle
     */
    public function release(
        mixed $handle
    ): void {
        if (is_resource($handle)) {
            fclose($handle);
        }
    }

    /**
     * Claim a request ID once.
     */
    public function claimRequest(
        string $requestId
    ): bool {
        self::validateRequestId(
            $requestId
        );

        return $this->createMarker(
            "request-{$requestId}.marker"
        );
    }

    /**
     * Cancellation is idempotent and may be requested
     * from another process.
     */
    public function cancel(
        string $requestId
    ): void {
        self::validateRequestId(
            $requestId
        );

        $this->createMarker(
            "cancel-{$requestId}.marker"
        );
    }

    public function isCancelled(
        string $requestId
    ): bool {
        self::validateRequestId(
            $requestId
        );

        return $this->exists(
            "cancel-{$requestId}.marker"
        );
    }

    /**
     * Must be called while holding the scene lock.
     *
     * A previously recorded budget can be reduced
     * but cannot be increased.
     */
    public function initializeBudget(
        int $sceneId,
        int $turnId,
        int $requestedRemaining,
    ): int {
        $this->validateBudget(
            $requestedRemaining
        );

        $name = $this->budgetName(
            $sceneId,
            $turnId
        );

        $remaining = $requestedRemaining;

        if ($this->exists($name)) {
            $stored = @file_get_contents(
                $this->path($name)
            );

            if (
                $stored === false
                || preg_match('/\A[0-6]\z/', $stored) !== 1
            ) {
                throw new RuntimeException(
                    'AI execution budget is invalid or corrupted.'
                );
            }

            $remaining = min(
                $requestedRemaining,
                (int) $stored
            );
        }

        $this->writeBudget(
            $name,
            $remaining
        );

        return $remaining;
    }

    /**
     * Reserve one unit before invoking a gateway.
     *
     * Must be called while holding the scene lock.
     */
    public function reserve(
        int $sceneId,
        int $turnId,
        int $remaining,
    ): int {
        $this->validateBudget(
            $remaining
        );

        if ($remaining === 0) {
            throw new LogicException(
                'AI execution budget is exhausted.'
            );
        }

        $name = $this->budgetName(
            $sceneId,
            $turnId
        );

        $stored = @file_get_contents(
            $this->path($name)
        );

        if ($stored !== (string) $remaining) {
            throw new RuntimeException(
                'AI execution budget changed unexpectedly.'
            );
        }

        $next = $remaining - 1;

        $this->writeBudget(
            $name,
            $next
        );

        return $next;
    }

    private function validateBudget(
        int $remaining
    ): void {
        if (
            $remaining < 0
            || $remaining > 6
        ) {
            throw new InvalidArgumentException(
                'Invalid execution intervention budget.'
            );
        }
    }

    private function budgetName(
        int $sceneId,
        int $turnId,
    ): string {
        if (
            $sceneId < 1
            || $turnId < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid execution budget identity.'
            );
        }

        return "budget-{$sceneId}-{$turnId}.state";
    }

    private function writeBudget(
        string $name,
        int $remaining,
    ): void {
        $this->writeState(
            $name,
            (string) $remaining
        );
    }

    private function writeState(
        string $name,
        string $contents,
    ): void {
        $temporary = @tempnam(
            $this->directory,
            'state-'
        );

        if (
            $temporary === false
            || dirname($temporary) !== $this->directory
        ) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }

            throw new RuntimeException(
                'Cannot create temporary execution state.'
            );
        }

        try {
            if (
                file_put_contents(
                    $temporary,
                    $contents
                ) !== strlen($contents)
            ) {
                throw new RuntimeException(
                    'Cannot write AI execution state.'
                );
            }

            if (! @chmod($temporary, 0600)) {
                throw new RuntimeException(
                    'Cannot protect AI execution state.'
                );
            }

            if (
                ! @rename(
                    $temporary,
                    $this->path($name)
                )
            ) {
                throw new RuntimeException(
                    'Cannot replace AI execution state.'
                );
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Must be called while holding the scene lock.
     */
    public function loadJournal(
        int $sceneId,
        int $turnId,
    ): ?array {
        $name = $this->journalName(
            $sceneId,
            $turnId
        );

        if (! $this->exists($name)) {
            return null;
        }

        $contents = @file_get_contents(
            $this->path($name),
            false,
            null,
            0,
            self::MAX_JOURNAL_BYTES + 1
        );

        if (
            $contents === false
            || strlen($contents) > self::MAX_JOURNAL_BYTES
        ) {
            throw new RuntimeException(
                'AI execution journal is unavailable or oversized.'
            );
        }

        try {
            $state = json_decode(
                $contents,
                true,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new RuntimeException(
                'AI execution journal is corrupted.'
            );
        }

        if (! is_array($state)) {
            throw new RuntimeException(
                'AI execution journal is corrupted.'
            );
        }

        return $state;
    }

    /**
     * Must be called while holding the scene lock.
     */
    public function saveJournal(
        int $sceneId,
        int $turnId,
        array $state,
    ): void {
        try {
            $contents = json_encode(
                $state,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
            );
        } catch (JsonException) {
            throw new RuntimeException(
                'Cannot serialize AI execution journal.'
            );
        }

        if (
            strlen($contents) > self::MAX_JOURNAL_BYTES
        ) {
            throw new RuntimeException(
                'AI execution journal exceeds its safety limit.'
            );
        }

        $this->writeState(
            $this->journalName($sceneId, $turnId),
            $contents
        );
    }

    private function journalName(
        int $sceneId,
        int $turnId,
    ): string {
        if (
            $sceneId < 1
            || $turnId < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid execution journal identity.'
            );
        }

        return "journal-{$sceneId}-{$turnId}.json";
    }

    private function createMarker(
        string $name
    ): bool {
        /*
         * Exclusive creation fails if the marker exists.
         */
        $handle = @fopen(
            $this->path($name),
            'xb'
        );

        if ($handle !== false) {
            fclose($handle);

            return true;
        }

        if ($this->exists($name)) {
            return false;
        }

        throw new RuntimeException(
            'Cannot create AI execution marker.'
        );
    }

    private function exists(
        string $name
    ): bool {
        $path = $this->path($name);

        clearstatcache(
            true,
            $path
        );

        return is_file($path);
    }

    private function path(
        string $name
    ): string {
        return $this->directory
            .DIRECTORY_SEPARATOR
            .$name;
    }
}
