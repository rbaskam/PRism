<?php

namespace App\Enums;

enum CodeChangeStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Ready = 'ready';
    case NoChanges = 'no_changes';
    case Pushing = 'pushing';
    case Pushed = 'pushed';
    case Discarded = 'discarded';
    case Failed = 'failed';

    /** The user stopped Claude before it finished. */
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running, self::Pushing], true);
    }

    /**
     * Whether Claude is still to make the changes, or making them. Once they are being pushed it's too late to stop.
     */
    public function isCancellable(): bool
    {
        return in_array($this, [self::Queued, self::Running], true);
    }
}
