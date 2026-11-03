<?php

declare(strict_types=1);

namespace App\Identity\Entity;

use App\Identity\Repository\UserRepository;
use App\Workspace\Entity\Workspace;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[UniqueEntity(fields: ['email'], message: 'Этот адрес уже используется.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'jsonb', options: ['default' => '{}'])]
    private array $feedPreferences = [];

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank, Assert\Email, Assert\Length(max: 180)]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column(type: 'jsonb')]
    #[Assert\Count(min: 1)]
    #[Assert\Choice(choices: ['ROLE_USER', 'ROLE_ADMIN'], multiple: true)]
    private array $roles = ['ROLE_USER'];

    #[ORM\Column]
    private string $password = '';

    #[Assert\Length(min: 12, max: 4096, minMessage: 'Используйте минимум {{ limit }} символов.')]
    #[Assert\When(expression: 'this.getId() === null', constraints: [new Assert\NotBlank(message: 'Укажите пароль.')])]
    private ?string $plainPassword = null;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank, Assert\Length(max: 120)]
    private string $displayName = '';

    #[ORM\Column(length: 64)]
    #[Assert\Timezone]
    private string $timezone = 'Europe/Samara';

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\OneToOne(mappedBy: 'owner', targetEntity: Workspace::class, cascade: ['persist'], orphanRemoval: true)]
    private Workspace $workspace;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->workspace = new Workspace($this);
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function setEmail(string $email): self { $this->email = mb_strtolower(trim($email)); return $this; }
    public function getUserIdentifier(): string { return $this->email; }
    /** @return list<string> */
    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_USER'])); }
    /** @param list<string> $roles */
    public function setRoles(array $roles): self { $this->roles = array_values(array_unique($roles)); return $this; }
    public function getPassword(): string { return $this->password; }
    public function setPassword(string $password): self { $this->password = $password; return $this; }
    public function getPlainPassword(): ?string { return $this->plainPassword; }
    public function setPlainPassword(?string $password): self { $this->plainPassword = $password; return $this; }
    #[\Deprecated]
    public function eraseCredentials(): void {}
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $name): self { $this->displayName = trim($name); return $this; }
    public function getTimezone(): string { return $this->timezone; }
    public function setTimezone(string $timezone): self { $this->timezone = $timezone; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): self { $this->active = $active; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getWorkspace(): Workspace { return $this->workspace; }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $this->id === $user->id
            && $this->email === $user->email
            && $this->password === $user->password
            && $this->active === $user->active
            && $this->getRoles() === $user->getRoles();
    }

    public function __serialize(): array
    {
        // Session storage never contains the plain password or an ORM workspace graph.
        return ['id' => $this->id, 'email' => $this->email, 'password' => $this->password,
            'roles' => $this->roles, 'active' => $this->active];
    }

    public function __unserialize(array $data): void
    {
        $this->id = $data['id'];
        $this->email = $data['email'];
        $this->password = $data['password'];
        $this->roles = $data['roles'];
        $this->active = $data['active'];
    }

    public function __toString(): string { return $this->email; }
}
