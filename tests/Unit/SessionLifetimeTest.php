<?php
declare(strict_types=1);

namespace App\Tests\Unit;

use App\EventSubscriber\SessionLifetimeSubscriber;
use App\Security\User;
use App\Service\AuditLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpFoundation\RequestStack;

final class SessionLifetimeTest extends TestCase
{
    public function testIdleSessionIsInvalidatedAndRedirected(): void
    {
        $user=new User(5,'user@example.invalid','User','hash',[],true,false);
        $token=$this->createMock(TokenInterface::class);$token->method('getUser')->willReturn($user);
        $tokens=$this->createMock(TokenStorageInterface::class);$tokens->method('getToken')->willReturn($token);
        $urls=$this->createMock(UrlGeneratorInterface::class);$urls->method('generate')->with('app_login')->willReturn('/login');
        $db=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);$db->executeStatement('CREATE TABLE audit_event (id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,event TEXT,details TEXT,ip_address TEXT,created_at TEXT)');$audit=new AuditLogger($db,new RequestStack());
        $request=Request::create('/');$request->setSession(new Session(new MockArraySessionStorage()));$session=$request->getSession();$session->set('myvault_auth_started_at',time()-5000);$session->set('myvault_last_activity_at',time()-4000);
        $event=new RequestEvent($this->createMock(HttpKernelInterface::class),$request,HttpKernelInterface::MAIN_REQUEST);
        (new SessionLifetimeSubscriber($tokens,$urls,$audit))->checkLifetime($event);
        self::assertSame('/login',$event->getResponse()?->headers->get('Location'));
        self::assertNull($session->get('myvault_auth_started_at'));
        self::assertSame('auth.session_expired',$db->fetchOne('SELECT event FROM audit_event'));
    }
}
