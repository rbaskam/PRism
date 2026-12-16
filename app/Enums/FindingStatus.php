<?php

namespace App\Enums;

enum FindingStatus: string
{
    case New = 'new';
    case Read = 'read';
    case NotUseful = 'not_useful';
    case NotBlocker = 'not_blocker';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Read => 'Read',
            self::NotUseful => 'Not useful',
            self::NotBlocker => 'Not a blocker',
        };
    }

    /**
     * The statuses of a finding the developer hasn't dismissed. One that is also unresolved is open: it still needs
     * attention, and is what every count of "open findings" counts.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Read];
    }

    /**
     * Whether the developer decided the finding doesn't need doing.
     */
    public function isDismissed(): bool
    {
        return ! in_array($this, self::open(), true);
    }
}
