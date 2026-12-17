<?php
declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\User;
use App\Service\AuditLogger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SessionLifetimeSubscriber implements EventSubscriberInterface
{
    private const IDLE_SECONDS = 3600;
    private const ABSOLUTE_SECONDS = 43200;

    public function __construct(private TokenStorageInterface $tokens, private UrlGeneratorInterface $urls, private AuditLogger $audit) {}

    public static function getSubscribedEvents(): array { return [KernelEvents::REQUEST => ['checkLifetime', 0]]; }

    public function checkLifetime(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request=$event->getRequest();$user=$this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !$request->hasSession()) return;
        $session=$request->getSession();$now=time();$started=$session->get('myvault_auth_started_at');$last=$session->get('myvault_last_activity_at');
        if (!is_int($started)||!is_int($last)) {$session->set('myvault_auth_started_at',$now);$session->set('myvault_last_activity_at',$now);return;}
        if ($now-$last>self::IDLE_SECONDS||$now-$started>self::ABSOLUTE_SECONDS) {
            $this->audit->log('auth.session_expired',$user,['reason'=>$now-$last>self::IDLE_SECONDS?'idle':'absolute']);$session->invalidate();$event->setResponse(new RedirectResponse($this->urls->generate('app_login')));return;
        }
        $session->set('myvault_last_activity_at',$now);
    }
}
