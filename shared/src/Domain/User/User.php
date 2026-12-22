<?php

declare(strict_types=1);

namespace Shared\Domain\User;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Compte utilisateur partagé de la plateforme (SSO ezscore / orchestrator / lab).
 * Porté depuis EZScore legacy (table users, email unique, googleSub).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const SUPPORTED_LOCALES = ['fr', 'en'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 190)]
    private string $email = '';

    #[ORM\Column(length: 120)]
    private string $displayName = '';

    #[ORM\Column(nullable: true)]
    private ?string $password = null;

    /** Rôles bruts en JSON ; ROLE_USER toujours ajouté par getRoles(). Autorisés : ROLE_ADMIN, ROLE_EDITOR, ROLE_READER. */
    #[ORM\Column(type: 'json')]
    private array $roles = ['ROLE_READER'];

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $googleSub = null;

    #[ORM\Column(length: 600, nullable: true)]
    private ?string $avatarUrl = null;

    #[ORM\Column(length: 2)]
    private string $locale = 'fr';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): self { $this->email = mb_strtolower(trim($email)); return $this; }
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $name): self { $this->displayName = trim($name); return $this; }
    public function getPassword(): ?string { return $this->password; }
    public function setPassword(?string $password): self { $this->password = $password; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): self { $this->active = $active; return $this; }
    public function getGoogleSub(): ?string { return $this->googleSub; }
    public function setGoogleSub(?string $sub): self { $this->googleSub = $sub; return $this; }
    public function getAvatarUrl(): ?string { return $this->avatarUrl; }
    public function setAvatarUrl(?string $url): self { $this->avatarUrl = $url; return $this; }
    public function getLocale(): string { return $this->locale; }
    public function setLocale(string $locale): self { $this->locale = in_array($locale, self::SUPPORTED_LOCALES, true) ? $locale : 'fr'; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getUserIdentifier(): string { return $this->email; }

    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';
        return array_values(array_unique($roles));
    }

    public function setRoles(array $roles): self
    {
        $this->roles = array_values(array_unique($roles));
        return $this;
    }

    public function eraseCredentials(): void
    {
    }
}
