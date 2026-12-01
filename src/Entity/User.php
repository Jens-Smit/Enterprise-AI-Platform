<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use ParagonIE\ConstantTime\Base32;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[UniqueEntity(fields: ['email'], message: 'Diese E-Mail-Adresse ist bereits registriert.')]
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\Index(name: 'idx_user_tenant', columns: ['tenant_id'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    /** Null only for platform administrators, who do not belong to a tenant. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Tenant $tenant;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private string $email;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 160)]
    private string $displayName;

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column]
    private bool $platformAdmin = false;

    #[ORM\Column]
    private bool $active = true;

    /** TOTP secret, encrypted with App\Security\Crypto\SecretBox. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $totpSecretEncrypted = null;

    #[ORM\Column]
    private bool $mfaEnabled = false;

    /** Decrypted TOTP secret; populated by App\Doctrine\UserTotpSecretListener, never persisted. */
    private ?string $plainTotpSecret = null;

    /** @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\JoinTable(name: 'user_role')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $tenantRoles;

    /** @var Collection<int, OrgUnit> */
    #[ORM\ManyToMany(targetEntity: OrgUnit::class)]
    #[ORM\JoinTable(name: 'user_org_unit')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $orgUnits;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $passwordChangedAt = null;

    public function __construct(?Tenant $tenant, string $email, string $displayName)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->email = mb_strtolower(trim($email));
        $this->displayName = $displayName;
        $this->tenantRoles = new ArrayCollection();
        $this->orgUnits = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    /**
     * Tenant of a regular user. Throws for platform administrators.
     */
    public function requireTenant(): Tenant
    {
        return $this->tenant ?? throw new \LogicException('User does not belong to a tenant.');
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = mb_strtolower(trim($email));
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }

    public function getUserIdentifier(): string
    {
        if ('' === $this->email) {
            throw new \LogicException('User without email.');
        }

        return $this->email;
    }

    public function getRoles(): array
    {
        $roles = ['ROLE_USER'];
        if ($this->platformAdmin) {
            $roles[] = 'ROLE_PLATFORM_ADMIN';
        }

        return $roles;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
        $this->passwordChangedAt = new \DateTimeImmutable();
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    /** Holds the (non-editable) system administrator role of the tenant. */
    public function isTenantAdministrator(): bool
    {
        foreach ($this->tenantRoles as $role) {
            if ($role->isSystem()) {
                return true;
            }
        }

        return false;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->platformAdmin;
    }

    public function setPlatformAdmin(bool $platformAdmin): void
    {
        if ($platformAdmin && null !== $this->tenant) {
            throw new \DomainException('Platform administrators must not belong to a tenant.');
        }
        $this->platformAdmin = $platformAdmin;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function getTotpSecretEncrypted(): ?string
    {
        return $this->totpSecretEncrypted;
    }

    public function setTotpSecret(?string $encrypted, ?string $plain): void
    {
        $this->totpSecretEncrypted = $encrypted;
        $this->plainTotpSecret = $plain;
        if (null === $encrypted) {
            $this->mfaEnabled = false;
        }
    }

    public function setPlainTotpSecret(?string $plain): void
    {
        $this->plainTotpSecret = $plain;
    }

    public function getPlainTotpSecret(): ?string
    {
        return $this->plainTotpSecret;
    }

    public function isMfaEnabled(): bool
    {
        return $this->mfaEnabled && null !== $this->totpSecretEncrypted;
    }

    public function setMfaEnabled(bool $enabled): void
    {
        $this->mfaEnabled = $enabled;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->isMfaEnabled();
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->email;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if (null === $this->totpSecretEncrypted && null === $this->plainTotpSecret) {
            return null;
        }
        // Fail closed: if the stored secret could not be decrypted, use an unguessable random secret.
        $secret = $this->plainTotpSecret ?? Base32::encodeUpperUnpadded(random_bytes(20));

        return new TotpConfiguration($secret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    /**
     * @return Collection<int, Role>
     */
    public function getTenantRoles(): Collection
    {
        return $this->tenantRoles;
    }

    public function addTenantRole(Role $role): void
    {
        $this->assertSameTenant($role->getTenant());
        if (!$this->tenantRoles->contains($role)) {
            $this->tenantRoles->add($role);
        }
    }

    public function removeTenantRole(Role $role): void
    {
        $this->tenantRoles->removeElement($role);
    }

    /**
     * @return Collection<int, OrgUnit>
     */
    public function getOrgUnits(): Collection
    {
        return $this->orgUnits;
    }

    public function addOrgUnit(OrgUnit $unit): void
    {
        $this->assertSameTenant($unit->getTenant());
        if (!$this->orgUnits->contains($unit)) {
            $this->orgUnits->add($unit);
        }
    }

    public function removeOrgUnit(OrgUnit $unit): void
    {
        $this->orgUnits->removeElement($unit);
    }

    public function getPrimaryOrgUnit(): ?OrgUnit
    {
        $first = $this->orgUnits->first();

        return false === $first ? null : $first;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function recordLogin(): void
    {
        $this->lastLoginAt = new \DateTimeImmutable();
    }

    public function getPasswordChangedAt(): ?\DateTimeImmutable
    {
        return $this->passwordChangedAt;
    }

    public function belongsTo(Tenant $tenant): bool
    {
        return null !== $this->tenant && $this->tenant->getId()->equals($tenant->getId());
    }

    private function assertSameTenant(Tenant $tenant): void
    {
        if (!$this->belongsTo($tenant)) {
            throw new \DomainException('Cross-tenant assignment is not allowed.');
        }
    }

    /**
     * Only the minimum needed to refresh the user is stored in the session:
     * no password hash (crc32c fingerprint as recommended by Symfony 7.3+) and never the TOTP secret.
     *
     * @return array<string, mixed>
     */
    /**
     * Called on the user restored from the session with the freshly loaded user. A changed
     * password, deactivation of the account or of its tenant ends existing sessions immediately.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self || !$this->id->equals($user->id) || $this->email !== $user->email || $this->platformAdmin !== $user->platformAdmin) {
            return false;
        }
        if ($this->password !== $user->password && hash('crc32c', $user->password) !== $this->password) {
            return false;
        }

        return $user->active && (null === $user->tenant || $user->tenant->isActive());
    }

    public function __serialize(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'email' => $this->email,
            'password' => hash('crc32c', $this->password),
            'platformAdmin' => $this->platformAdmin,
            'active' => $this->active,
        ];
    }

    /**
     * @param array{id: string, email: string, password: string, platformAdmin: bool, active: bool} $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = Uuid::fromString($data['id']);
        $this->email = $data['email'];
        $this->password = $data['password'];
        $this->platformAdmin = $data['platformAdmin'];
        $this->active = $data['active'];
        $this->tenant = null;
        $this->displayName = $data['email'];
        $this->tenantRoles = new ArrayCollection();
        $this->orgUnits = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function __toString(): string
    {
        return $this->displayName;
    }
}
