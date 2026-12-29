<?php

namespace App\Models;

enum AllocationStatus: string
{
    case Responses = 'responses';
    case Closed = 'closed';
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::Responses => 'Rückmeldungen offen',
            self::Closed => 'Rückmeldungen geschlossen',
            self::Proposed => 'Unverbindlicher Vorschlag',
            self::Confirmed => 'Verbindlich abgeschlossen',
        };
    }
}
