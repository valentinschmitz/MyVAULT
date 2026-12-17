<?php
declare(strict_types=1);
namespace App\Service;
use App\Security\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
final class Access
{
    public function __construct(private Connection $db) {}
    public function can(User $user, int $categoryId, string $permission = 'read'): bool
    {
        if ($user->admin) return true;
        $json = $this->db->fetchOne('SELECT permissions FROM category_grant WHERE user_id = ? AND category_id = ?', [$user->id, $categoryId]);
        return $json !== false && in_array($permission, json_decode((string)$json, true) ?: [], true);
    }
    public function require(User $user, int $categoryId, string $permission = 'read'): void
    {
        if (!$this->can($user, $categoryId, $permission)) throw new AccessDeniedHttpException('Accès refusé.');
    }
}
