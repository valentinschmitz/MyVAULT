<?php
declare(strict_types=1);
namespace App\EventSubscriber;
use App\Security\User;
use App\Service\AuditLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
final class AuthenticationAuditSubscriber implements EventSubscriberInterface
{
 public function __construct(private AuditLogger $audit) {}
 public static function getSubscribedEvents(): array { return [LoginSuccessEvent::class=>'success',LoginFailureEvent::class=>'failure']; }
 public function success(LoginSuccessEvent $event): void { $u=$event->getUser();$request=$event->getRequest();$now=time();if($request->hasSession()){$request->getSession()->set('myvault_auth_started_at',$now);$request->getSession()->set('myvault_last_activity_at',$now);} $this->audit->log('auth.login_success',$u instanceof User?$u:null); }
 public function failure(LoginFailureEvent $event): void { $id=(string)$event->getRequest()->request->get('email','unknown'); $this->audit->log('auth.login_failure',null,['identifier'=>mb_substr($id,0,190)]); }
}
