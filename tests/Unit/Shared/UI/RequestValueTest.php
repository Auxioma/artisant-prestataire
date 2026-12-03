<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\UI;

use App\Shared\UI\Http\RequestValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class RequestValueTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function values(): iterable
    {
        yield 'absent' => [[], 7];
        yield 'vide' => [['n' => ''], 7];
        yield 'texte' => [['n' => 'periode'], 7];
        yield 'tableau' => [['n' => ['1']], 7];
        yield 'décimal' => [['n' => '1.5'], 7];
        yield 'entier' => [['n' => '30'], 30];
        yield 'négatif' => [['n' => '-2'], -2];
        yield 'espaces' => [['n' => ' 12 '], 12];
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('values')]
    public function testInvalidOrMissingValuesFallBackToTheDefault(array $query, int $expected): void
    {
        self::assertSame($expected, RequestValue::int(new InputBag($query), 'n', 7));
    }

    public function testDefaultIsZeroLikeGetInt(): void
    {
        self::assertSame(0, RequestValue::int(new InputBag(['n' => '']), 'n'));
    }
}
