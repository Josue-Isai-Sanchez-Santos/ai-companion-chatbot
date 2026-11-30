<?php

declare(strict_types=1);

namespace App\Ai\Contracts;

use App\Ai\DTOs\AIModelDescriptor;

interface NarrativeTransport
{
    /**
     * Return a complete structured JSON response.
     */
    public function send(
        string $requestJson,
        AIModelDescriptor $model,
    ): string;

    /**
     * Return raw JSON text fragments in delivery order.
     *
     * @return iterable<string>
     */
    public function stream(
        string $requestJson,
        AIModelDescriptor $model,
    ): iterable;
}
