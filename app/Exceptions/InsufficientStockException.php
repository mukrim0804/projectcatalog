<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientStockException extends RuntimeException
{
    /**
     * @param  array<int, array<string, mixed>>  $shortages
     * @param  array<int, array<string, mixed>>  $trace
     */
    public function __construct(
        string $message,
        private readonly array $shortages = [],
        private readonly array $traceSteps = [],
        private readonly float $durationMs = 0.0,
    ) {
        parent::__construct($message, 422);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getShortages(): array
    {
        return $this->shortages;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTraceSteps(): array
    {
        return $this->traceSteps;
    }

    public function getDurationMs(): float
    {
        return $this->durationMs;
    }
}
