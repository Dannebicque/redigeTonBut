<?php

declare(strict_types=1);

namespace App\Publication\Enum;

enum PdfOfficialStatus: string
{
    case NONE = 'none';
    case GENERATED_INFORMATIVE = 'generated_informative';
    case REGULATORY_VALIDATED = 'regulatory_validated';

    public function label(): string
    {
        return match ($this) {
            self::NONE => 'Aucun PDF associé',
            self::GENERATED_INFORMATIVE => 'PDF généré par ORéBUT (informatif)',
            self::REGULATORY_VALIDATED => 'PDF réglementaire validé',
        };
    }
}
