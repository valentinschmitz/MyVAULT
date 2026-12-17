<?php
declare(strict_types=1);
namespace App\Tests\Unit;
use App\Security\User;
use App\Security\UserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\DisabledException;
final class UserCheckerTest extends TestCase
{
    public function testDisabledUserCannotAuthenticate(): void
    {
        $this->expectException(DisabledException::class); (new UserChecker())->checkPreAuth(new User(2,'off@example.test','Off','hash',[],false,false));
    }
    public function testActiveUserPassesPreAuthentication(): void { (new UserChecker())->checkPreAuth(new User(2,'on@example.test','On','hash',[],true,false)); self::assertTrue(true); }
}
