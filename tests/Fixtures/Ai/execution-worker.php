<?php

declare(strict_types=1);

use App\Ai\DTOs\NarrativeRequest;
use App\Ai\DTOs\NarrativeResponse;
use App\Ai\DTOs\SceneDirectorRequest;
use App\Ai\DTOs\SceneDirectorResponse;
use App\Ai\Execution\FileExecutionStore;
use Tests\Support\Ai\ExecutionHarness;

require dirname(__DIR__, 3)
    .'/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 5) {
    fwrite(
        STDERR,
        "Invalid execution worker arguments.\n"
    );

    exit(1);
}

[, $directory, $capacity, $sceneId, $requestId] = $argv;

try {
    $store = new FileExecutionStore(
        $directory,
        (int) $capacity
    );

    FileExecutionStore::validateRequestId(
        $requestId
    );

    $readyFile = $directory
        ."/ready-{$requestId}";

    $releaseFile = $directory
        ."/release-{$requestId}";

    $coordinator = ExecutionHarness::make(
        $store,

        directorCallback: static function (
            SceneDirectorRequest $request
        ) use (
            $readyFile,
            $releaseFile,
        ): SceneDirectorResponse {
            /*
             * Signal that the coordinator already holds
             * its scene lock and global slot.
             */
            if (
                file_put_contents(
                    $readyFile,
                    'ready'
                ) !== 5
            ) {
                throw new RuntimeException(
                    'Cannot signal worker readiness.'
                );
            }

            $deadline = hrtime(true)
                + 15_000_000_000;

            while (true) {
                clearstatcache(
                    true,
                    $releaseFile
                );

                if (is_file($releaseFile)) {
                    break;
                }

                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException(
                        'Execution worker release deadline exceeded.'
                    );
                }

                usleep(10000);
            }

            return ExecutionHarness::decision(
                $request
            );
        },

        narratorCallback: static function (
            NarrativeRequest $request
        ) use (
            $directory,
            $requestId,
        ): NarrativeResponse {
            if (
                file_put_contents(
                    $directory."/narrator-{$requestId}",
                    'called'
                ) !== 6
            ) {
                throw new RuntimeException(
                    'Cannot record narrator invocation.'
                );
            }

            return ExecutionHarness::narrative(
                $request
            );
        }
    );

    $report = $coordinator->execute(
        $requestId,

        ExecutionHarness::request(
            sceneId: (int) $sceneId,
            budget: 1,
        ),

        ExecutionHarness::buildNarrativeRequest(...),
    );

    echo json_encode(
        $report,
        JSON_THROW_ON_ERROR
    );

    exit(0);
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        $exception::class
            .': '
            .$exception->getMessage()
            .PHP_EOL
    );

    exit(1);
}
