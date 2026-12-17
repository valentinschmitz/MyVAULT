<?php
declare(strict_types=1);
namespace App\Tests\Unit;
use App\Service\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
final class MoneyTest extends TestCase
{
    #[DataProvider('validValues')]
    public function testParsesExactDecimals(string $input,int $expected): void { self::assertSame($expected,Money::parse($input)); }
    public static function validValues(): iterable { yield ['0',0]; yield ['12.3',1230]; yield ['12.30',1230]; yield ['9999999999.99',999999999999]; }
    #[DataProvider('invalidValues')]
    public function testRejectsInvalidOrImpreciseAmounts(string $input): void { self::assertNull(Money::parse($input)); }
    public static function invalidValues(): iterable { yield ['-1.00']; yield ['1.001']; yield ['1e4']; yield ['10000000000.00']; yield [' 2.00']; }
    public function testFormatsCentsWithoutFloatArithmetic(): void { self::assertSame('104.03',Money::format(10403)); }
    public function testFormatsSignedCentsWithoutFloatArithmetic(): void { self::assertSame('-104.03',Money::formatSigned(-10403)); self::assertSame('0.00',Money::formatSigned(0)); }
}
