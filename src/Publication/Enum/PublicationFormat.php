<?php

declare(strict_types=1);

namespace App\Publication\Enum;

enum PublicationFormat: string
{
    case JSON = 'json';
    case SCHEMAORG = 'schemaorg';
    case MARKDOWN = 'markdown';
    case PDF = 'pdf';
    case HTML = 'html';

    /**
     * @return list<self>
     */
    public static function defaultAll(): array
    {
        return [self::JSON, self::SCHEMAORG, self::MARKDOWN, self::PDF];
    }

    /**
     * @param string[] $values
     *
     * @return list<self>
     */
    public static function fromStringList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            $case = self::tryFrom(strtolower(trim($value)));
            if ($case !== null && !in_array($case, $result, true)) {
                $result[] = $case;
            }
        }

        return $result;
    }
}
