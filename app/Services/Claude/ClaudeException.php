<?php

namespace App\Services\Claude;

use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use RuntimeException;
use Throwable;

class ClaudeException extends RuntimeException
{
    /**
     * A run that fails part way still costs what Claude spent until then, when Claude said how much that was.
     */
    public function __construct(string $message, public readonly ?float $costUsd = null, public readonly ?int $durationMs = null)
    {
        parent::__construct($message);
    }

    /**
     * Why a job that ran Claude failed, in words for the user. The queue's own reasons name the job's class: it ran
     * out of time, or its worker stopped halfway through, usually because PRism was closed.
     */
    public static function describe(?Throwable $exception): string
    {
        return match (true) {
            $exception instanceof TimeoutExceededException => 'Claude ran out of time before it finished.',
            $exception instanceof MaxAttemptsExceededException => 'PRism was closed (or stopped responding) before Claude finished.',
            default => $exception?->getMessage() ?: 'Claude stopped unexpectedly.',
        };
    }

    /**
     * What the failed run cost and how long it took, to save with the failure. Leaves out what isn't known.
     *
     * @return array{cost_usd?: float, duration_ms?: int}
     */
    public static function usage(?Throwable $exception): array
    {
        return $exception instanceof self
            ? array_filter(['cost_usd' => $exception->costUsd, 'duration_ms' => $exception->durationMs], fn (float|int|null $value): bool => $value !== null)
            : [];
    }
}
