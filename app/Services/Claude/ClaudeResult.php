<?php

namespace App\Services\Claude;

/**
 * The parsed output of a headless `claude -p --output-format json` run.
 */
final readonly class ClaudeResult
{
    /**
     * @param  array<string, mixed>|null  $structuredOutput
     */
    public function __construct(
        public ?array $structuredOutput,
        public string $text,
        public ?float $costUsd,
        public ?int $durationMs,
        public ?string $sessionId,
        public string $rawOutput,
    ) {}

    /**
     * Pass `$measuredMs` when Claude had agents working in the background: Claude Code starts a new turn when they
     * finish, and only says how long the last turn took.
     *
     * @throws ClaudeException
     */
    public static function fromJson(string $output, ?int $measuredMs = null): self
    {
        $decoded = json_decode(trim($output), true);

        if (! is_array($decoded)) {
            // Anything printed before the result (such as a warning) breaks the JSON, so fall back to the last line.
            $lines = preg_split('/\R/', trim($output)) ?: [];
            $decoded = json_decode((string) end($lines), true);
        }

        if (! is_array($decoded) || ($decoded['type'] ?? null) !== 'result') {
            throw new ClaudeException('Claude Code returned output that could not be read: '.str($output)->limit(500));
        }

        $costUsd = isset($decoded['total_cost_usd']) ? (float) $decoded['total_cost_usd'] : null;
        $durationMs = $measuredMs ?? (isset($decoded['duration_ms']) ? (int) $decoded['duration_ms'] : null);

        if (($decoded['is_error'] ?? false) || ($decoded['subtype'] ?? 'success') !== 'success') {
            throw new ClaudeException(self::describeError($decoded), $costUsd, $durationMs);
        }

        return new self(
            structuredOutput: is_array($decoded['structured_output'] ?? null) ? $decoded['structured_output'] : null,
            text: (string) ($decoded['result'] ?? ''),
            costUsd: $costUsd,
            durationMs: $durationMs,
            sessionId: $decoded['session_id'] ?? null,
            rawOutput: $output,
        );
    }

    /**
     * Why Claude Code gave up. It names its own limits only by a code, and other errors in `result` or `errors`.
     *
     * @param  array<string, mixed>  $decoded
     */
    private static function describeError(array $decoded): string
    {
        $code = $decoded['subtype'] ?? null;

        if ($code === 'error_max_budget_usd') {
            return 'Claude stopped at the maximum spend set in Settings → Claude. Raise it to let Claude finish.';
        }

        $reason = collect([$decoded['result'] ?? null, ...(array) ($decoded['errors'] ?? []), $code])->first(fn (mixed $text): bool => is_string($text) && filled($text));

        return 'Claude Code stopped with an error: '.($reason ?? 'unknown error');
    }
}
