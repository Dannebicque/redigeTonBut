<?php

declare(strict_types=1);

namespace App\Publication\Enum;

enum PublicationStatus: string
{
    case GENERATING = 'generating';
    case GENERATED = 'generated';
    case ERROR = 'error';
    case VALIDATED = 'validated';
    case PUBLISHED = 'published';
    case SUPERSEDED = 'superseded';
    case WITHDRAWN = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::GENERATING => 'En cours de génération',
            self::GENERATED => 'Générée',
            self::ERROR => 'Erreur',
            self::VALIDATED => 'Validée',
            self::PUBLISHED => 'Publiée',
            self::SUPERSEDED => 'Archivée (remplacée)',
            self::WITHDRAWN => 'Retirée',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::GENERATING => 'warning',
            self::GENERATED => 'info',
            self::ERROR => 'danger',
            self::VALIDATED => 'primary',
            self::PUBLISHED => 'success',
            self::SUPERSEDED => 'secondary',
            self::WITHDRAWN => 'dark',
        };
    }

    public function isPubliclyActive(): bool
    {
        return $this === self::PUBLISHED;
    }

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::GENERATING => in_array($target, [self::GENERATED, self::ERROR], true),
            self::GENERATED => in_array($target, [self::VALIDATED, self::ERROR, self::WITHDRAWN], true),
            self::ERROR => in_array($target, [self::GENERATING], true),
            self::VALIDATED => in_array($target, [self::PUBLISHED, self::ERROR, self::WITHDRAWN], true),
            self::PUBLISHED => in_array($target, [self::SUPERSEDED, self::WITHDRAWN], true),
            self::WITHDRAWN => in_array($target, [self::PUBLISHED], true),
            self::SUPERSEDED => false,
        };
    }
}
