<?php

namespace App\Services\Claude;

use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use RuntimeException;
use Throwable;

class ClaudeException extends RuntimeException
{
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
}
