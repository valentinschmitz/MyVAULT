<?php
declare(strict_types=1);
namespace App\Service;
use App\Security\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RequestStack;
final class AuditLogger
{
    public function __construct(private Connection $db, private RequestStack $requests) {}
    public function log(string $event, ?User $user = null, array $details = []): void
    {
        $request = $this->requests->getCurrentRequest();
        $this->db->insert('audit_event', ['user_id'=>$user?->id, 'event'=>$event, 'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'ip_address'=>$request?->getClientIp(), 'created_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }
}
