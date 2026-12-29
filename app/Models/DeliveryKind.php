<?php

namespace App\Models;

enum DeliveryKind: string
{
    case Request = 'request';
    case Reminder = 'reminder';
    case Result = 'result';

    public function label(): string
    {
        return match ($this) {
            self::Request => 'Rückmeldungsanfrage',
            self::Reminder => 'Erinnerung',
            self::Result => 'Ergebnis',
        };
    }
}
