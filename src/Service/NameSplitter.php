<?php
declare(strict_types=1);
namespace App\Service;

/** Splits a legacy full name into first/last parts. Pure and unit-tested. */
final class NameSplitter
{
    /** @return array{first:string,last:string} */
    public static function split(string $fullName): array
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $fullName));
        if ('' === $normalized) {
            return ['first' => '', 'last' => ''];
        }
        $pos = mb_strpos($normalized, ' ');
        if (false === $pos) {
            return ['first' => $normalized, 'last' => ''];
        }
        return ['first' => mb_substr($normalized, 0, $pos), 'last' => mb_substr($normalized, $pos + 1)];
    }

    public static function join(string $first, string $last): string
    {
        return trim($first.' '.$last);
    }
}
