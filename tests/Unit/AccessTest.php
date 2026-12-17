<?php
declare(strict_types=1);
namespace App\Tests\Unit;
use App\Security\User;
use App\Service\Access;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
final class AccessTest extends TestCase
{
    public function testCategoryPermissionsAreIsolatedByUserAndAction(): void
    {
        $db=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
        $db->executeStatement('CREATE TABLE category_grant (user_id INTEGER, category_id INTEGER, permissions TEXT)');
        $db->insert('category_grant',['user_id'=>4,'category_id'=>12,'permissions'=>'["read","download"]']);
        $access=new Access($db); $user=new User(4,'u@example.test','User','hash',[],true,false);
        self::assertTrue($access->can($user,12,'read')); self::assertTrue($access->can($user,12,'download')); self::assertFalse($access->can($user,12,'delete')); self::assertFalse($access->can($user,13,'read'));
    }
    public function testAdminBypassesCategoryGrants(): void
    {
        $db=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]); $db->executeStatement('CREATE TABLE category_grant (user_id INTEGER, category_id INTEGER, permissions TEXT)');
        self::assertTrue((new Access($db))->can(new User(1,'admin@example.test','Admin','hash',[],true,true),999,'manage'));
    }
}
