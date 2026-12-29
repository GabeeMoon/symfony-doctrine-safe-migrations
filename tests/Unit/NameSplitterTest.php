<?php
declare(strict_types=1);
namespace App\Tests\Unit;

use App\Service\NameSplitter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameSplitterTest extends TestCase
{
    /** @return iterable<string,array{string,string,string}> */
    public static function cases(): iterable
    {
        yield 'two names' => ['Bruno Carvalho', 'Bruno', 'Carvalho'];
        yield 'three names keep the rest as last' => ['Ana Beatriz Souza', 'Ana', 'Beatriz Souza'];
        yield 'single name' => ['Madonna', 'Madonna', ''];
        yield 'extra whitespace normalized' => ['  Joao   Pedro  Martins ', 'Joao', 'Pedro Martins'];
        yield 'empty' => ['', '', ''];
        yield 'unicode' => ['João Conceição', 'João', 'Conceição'];
    }

    #[DataProvider('cases')]
    public function testSplit(string $full, string $first, string $last): void
    {
        self::assertSame(['first' => $first, 'last' => $last], NameSplitter::split($full));
    }

    public function testJoinRoundTrips(): void
    {
        self::assertSame('Ana Beatriz Souza', NameSplitter::join('Ana', 'Beatriz Souza'));
        self::assertSame('Madonna', NameSplitter::join('Madonna', ''));
    }
}
