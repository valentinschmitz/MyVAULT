<?php
declare(strict_types=1);
namespace App\Security;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
final class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    public function __construct(public readonly int $id, public readonly string $email, public readonly string $displayName, private readonly string $passwordHash, private readonly array $roles, public readonly bool $active, public readonly bool $admin, public readonly int $sessionVersion = 0) {}
    public function getUserIdentifier(): string { return $this->email; }
    public function getPassword(): string { return $this->passwordHash; }
    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_USER', ...($this->admin ? ['ROLE_ADMIN'] : [])])); }
    public function isEqualTo(UserInterface $user): bool { return $user instanceof self && $this->id===$user->id && $this->sessionVersion===$user->sessionVersion && hash_equals($this->passwordHash,$user->passwordHash) && $this->active===$user->active && $this->admin===$user->admin; }
    public function eraseCredentials(): void {}
    public function isAdmin(): bool { return $this->admin; }
}
