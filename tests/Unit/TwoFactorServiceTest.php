<?php
declare(strict_types=1);
namespace App\Tests\Unit;
use App\Service\TwoFactorService;
use PHPUnit\Framework\TestCase;
final class TwoFactorServiceTest extends TestCase
{
    public function testRfc6238SixDigitTotpVector(): void
    {
        $service=new TwoFactorService('test-application-secret-that-is-long-enough');
        self::assertSame(1,$service->matchingStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','287082',null,59));
    }
    public function testTotpEncryptedSecretCannotBeReadWithWrongKey(): void
    {
        $first=new TwoFactorService('first-secret-key-with-sufficient-length');$second=new TwoFactorService('second-secret-key-with-sufficient-length');
        self::assertSame('ABCD2345',$first->decrypt($first->encrypt('ABCD2345')));$this->expectException(\RuntimeException::class);$second->decrypt($first->encrypt('ABCD2345'));
    }
    public function testRecoveryCodeHashCanBeUsedExactlyOnce(): void
    {
        $service=new TwoFactorService('test-application-secret-that-is-long-enough');$codes=$service->newRecoveryCodes();$selected=$codes['plain'][0];
        self::assertSame(0,$service->recoveryIndex($selected,$codes['hashes']));array_splice($codes['hashes'],0,1);self::assertNull($service->recoveryIndex($selected,$codes['hashes']));
    }
}
