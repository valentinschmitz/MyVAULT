<?php
declare(strict_types=1);
namespace App\Security;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
final class UserProvider implements UserProviderInterface
{
    public function __construct(private Connection $db) {}
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $row = $this->db->fetchAssociative('SELECT * FROM app_user WHERE email = ?', [mb_strtolower(trim($identifier))]);
        if (!$row) { $e = new UserNotFoundException('User not found.'); $e->setUserIdentifier($identifier); throw $e; }
        return new User((int)$row['id'], $row['email'], $row['display_name'], $row['password'], json_decode($row['roles'], true) ?: [], (bool)$row['active'], (bool)$row['is_admin'], (int)$row['session_version']);
    }
    public function refreshUser(UserInterface $user): UserInterface { $fresh=$this->loadUserByIdentifier($user->getUserIdentifier()); if(!$fresh->active){$e=new UserNotFoundException('User is disabled.');$e->setUserIdentifier($user->getUserIdentifier());throw $e;} return $fresh; }
    public function supportsClass(string $class): bool { return $class === User::class || is_subclass_of($class, User::class); }
}
