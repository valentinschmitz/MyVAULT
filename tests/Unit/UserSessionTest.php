<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\User;
use PHPUnit\Framework\TestCase;

final class UserSessionTest extends TestCase
{
    public function testSessionVersionChangeInvalidatesSerializedUser(): void
    {
        $old=new User(7,'user@example.invalid','User','hash',['ROLE_USER'],true,false,2);
        $fresh=new User(7,'user@example.invalid','User','hash',['ROLE_USER'],true,false,3);
        self::assertFalse($old->isEqualTo($fresh));
        self::assertTrue($old->isEqualTo(new User(7,'user@example.invalid','User','hash',['ROLE_USER'],true,false,2)));
    }
}
