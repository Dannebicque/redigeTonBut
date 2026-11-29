<?php


namespace App\Utils;


class Convert
{
    public static function convertToFloat(mixed $value): ?float
    {
        if (null === $value) {
            return 0.0;
        }

        $value = str_replace([',', ' ', 'h', 'H'], ['.', '', '', ''], trim((string) $value));
        if ('' === $value) {
            return 0.0;
        }

        return (float) $value;
    }
}
