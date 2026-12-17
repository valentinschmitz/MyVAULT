<?php
declare(strict_types=1);
namespace App\EventSubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
 public static function getSubscribedEvents(): array { return [KernelEvents::RESPONSE=>'onResponse']; }
 public function onResponse(ResponseEvent $event): void { $r=$event->getResponse(); foreach(['X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY','Referrer-Policy'=>'strict-origin-when-cross-origin','Permissions-Policy'=>'camera=(), microphone=(), geolocation=()','Content-Security-Policy'=>"default-src 'self'; img-src 'self' data:; style-src 'self'; style-src-attr 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'"] as $k=>$v)$r->headers->set($k,$v); if($event->getRequest()->isSecure())$r->headers->set('Strict-Transport-Security','max-age=31536000; includeSubDomains'); }
}
