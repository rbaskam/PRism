<?php

namespace App\Enums;

/**
 * How hard Claude thinks before it answers, given to Claude Code as `--effort`. More effort finds more, but takes longer
 * and uses more of the user's plan or budget. A model without a level works at the nearest lower one it has.
 */
enum ClaudeEffort: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case ExtraHigh = 'xhigh';
    case Max = 'max';

    /**
     * What Claude works at until the user chooses another level.
     */
    public const DEFAULT = self::Medium;
}
