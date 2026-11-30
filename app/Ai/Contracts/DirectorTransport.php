<?php

declare(strict_types=1);

namespace App\Ai\Contracts;

use App\Ai\DTOs\AIModelDescriptor;

interface DirectorTransport
{
    /**
     * Send a serialized director request and return
     * the provider's structured response as JSON.
     */
    public function send(
        string $requestJson,
        AIModelDescriptor $model,
    ): string;
}
