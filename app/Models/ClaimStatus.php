<?php

namespace App\Models;

enum ClaimStatus: string
{
    case Full = 'full';
    case Partial = 'partial';
    case None = 'none';
    case Ambiguous = 'ambiguous';

    public function regular(): bool
    {
        return $this === self::Full || $this === self::Partial;
    }

    public function label(): string
    {
        return match ($this) {
            self::Full, self::Partial => 'Regulärer Anspruch',
            self::None => 'Kein Anspruch',
            self::Ambiguous => 'Klärung erforderlich',
        };
    }
}
