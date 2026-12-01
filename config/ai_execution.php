<?php

use App\Ai\DTOs\GenerationProfile;

return [

    /*
    |--------------------------------------------------------------------------
    | AI Execution Coordination
    |--------------------------------------------------------------------------
    |
    | Simulation-only execution coordination.
    | All workers must share the same local directory and capacity.
    |
    */

    'directory' => storage_path(
        'app/private/ai-execution'
    ),

    'max_concurrent_turns' => GenerationProfile::normalizeInteger(
        env(
            'AI_EXECUTION_MAX_CONCURRENT_TURNS',
            2
        )
    ),

];
