<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER__DISCORD_ID', fields: ['discordId'])]
class User implements UserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private ?string $discordId = null;

    /**
     * @var list<string>
     */
    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column(length: 255)]
    private ?string $username = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $avatar = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    private ?array $profileShader = null;

    #[ORM\Column(length: 20, options: ['default' => 'standard'])]
    private string $profileGlassOpacity = 'standard';

    #[ORM\Column(length: 20, options: ['default' => 'discord'])]
    private string $draftAvatarMode = 'discord';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $draftCardSkin = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $preferredRoles = [];

    /**
     * @var list<array{id: string, label: string, color: string, champions: list<string>}>
     */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
    private array $championTierList = [];

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $bio = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * @var Collection<int, UserRiotLeagueAccount>
     */
    #[ORM\OneToMany(mappedBy: 'user', targetEntity: UserRiotLeagueAccount::class, cascade: ['remove'], orphanRemoval: true)]
    private Collection $riotLeagueAccounts;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));$this->riotLeagueAccounts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDiscordId(): ?string
    {
        return $this->discordId;
    }

    public function setDiscordId(string $discordId): static
    {
        $this->discordId =$discordId;
        return $this;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->discordId;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles =$this->roles;
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles =$roles;
        return $this;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username =$username;
        return $this;
    }

    public function getAvatar(): ?string
    {
        return $this->avatar;
    }

    public function setAvatar(?string $avatar): static
    {
        $this->avatar =$avatar;
        return $this;
    }

    public function getAvatarUrl(): ?string
    {
        if (!$this->avatar) {
            return null;
        }
        if (str_starts_with($this->avatar, 'http')) {
            return $this->avatar;
        }
        if (!$this->discordId) {
            return null;
        }

        return sprintf('https://cdn.discordapp.com/avatars/%s/%s.png?size=256', $this->discordId,$this->avatar);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getProfileShader(): ?array
    {
        return $this->profileShader;
    }

    /**
     * @param array<string, mixed>|null $profileShader
     */
    public function setProfileShader(?array $profileShader): static
    {
        $this->profileShader = $profileShader;
        return $this;
    }

    public function getProfileGlassOpacity(): string
    {
        return $this->profileGlassOpacity ?: 'standard';
    }

    public function setProfileGlassOpacity(string $profileGlassOpacity): static
    {
        $this->profileGlassOpacity = $profileGlassOpacity;
        return $this;
    }

    public function getDraftAvatarMode(): string
    {
        return in_array($this->draftAvatarMode, ['discord', 'lol_icon'], true)
            ? $this->draftAvatarMode
            : 'discord';
    }

    public function setDraftAvatarMode(string $draftAvatarMode): static
    {
        $this->draftAvatarMode = in_array($draftAvatarMode, ['discord', 'lol_icon'], true)
            ? $draftAvatarMode
            : 'discord';
        return $this;
    }

    public function getDraftCardSkin(): ?string
    {
        return $this->draftCardSkin;
    }

    public function setDraftCardSkin(?string $draftCardSkin): static
    {
        $this->draftCardSkin = $draftCardSkin;
        return $this;
    }

    public function resolveDraftAvatarUrl(?UserRiotLeagueAccount $account = null, string $ddragonVersion = '15.24.1'): ?string
    {
        if ($this->getDraftAvatarMode() === 'lol_icon') {
            $targetAcc = $account ?? $this->getPrimaryRiotLeagueAccount();
            $stats = $targetAcc?->getStatsJson();
            $iconId = is_array($stats) ? ($stats['profileIconId'] ?? null) : null;
            if ((is_int($iconId) || (is_string($iconId) && ctype_digit($iconId))) && (int) $iconId > 0) {
                return sprintf(
                    'https://ddragon.leagueoflegends.com/cdn/%s/img/profileicon/%d.png',
                    $ddragonVersion,
                    (int) $iconId
                );
            }
        }

        return $this->getAvatarUrl();
    }

    /**
     * @return list<string>
     */
    public function getPreferredRoles(): array
    {
        return array_values($this->preferredRoles);
    }

    /**
     * @param list<string> $preferredRoles
     */
    public function setPreferredRoles(array $preferredRoles): static
    {
        $this->preferredRoles = array_values($preferredRoles);
        return $this;
    }

    /**
     * @return list<array{id: string, label: string, color: string, champions: list<string>}>
     */
    public function getChampionTierList(): array
    {
        return array_values($this->championTierList);
    }

    /**
     * @param list<array{id: string, label: string, color: string, champions: list<string>}> $championTierList
     */
    public function setChampionTierList(array $championTierList): static
    {
        $this->championTierList = array_values($championTierList);
        return $this;
    }

    public function getBio(): ?string
    {
        return $this->bio;
    }

    public function setBio(?string $bio): static
    {
        $this->bio =$bio;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt =$createdAt;
        return $this;
    }

    /**
     * @return Collection<int, UserRiotLeagueAccount>
     */
    public function getRiotLeagueAccounts(): Collection
    {
        return $this->riotLeagueAccounts;
    }

    public function addRiotLeagueAccount(UserRiotLeagueAccount $account): static
    {
        if (!$this->riotLeagueAccounts->contains($account)) {
            $this->riotLeagueAccounts->add($account);
            $account->setUser($this);
        }

        return $this;
    }

    public function removeRiotLeagueAccount(UserRiotLeagueAccount $account): static
    {
        if ($this->riotLeagueAccounts->removeElement($account)) {
            if ($account->getUser() === $this) {$account->setUser(null);
            }
        }

        return $this;
    }

    public function getPrimaryRiotLeagueAccount(): ?UserRiotLeagueAccount
    {
        $fallback = null;

        foreach ($this->riotLeagueAccounts as$account) {
            if ($account->isUnlinked()) {
                continue;
            }
            if ($account->isPrimary()) {
                return $account;
            }
            $fallback ??= $account;
        }

        return $fallback;
    }

    /**
     * @return array<int, array{riotId: string, region: string, lolRank: string}>
     */
    public function getSecondaryRiotLeagueAccountsData(): array
    {
        $primary = $this->getPrimaryRiotLeagueAccount();$result = [];

        foreach ($this->riotLeagueAccounts as$account) {
            if ($account->isUnlinked()) {
                continue;
            }
            if ($primary &&$account->getId() === $primary->getId()) { continue; }$result[] = [
                'riotId' => $account->getRiotId(),
                'region' => $account->getRegion() ?? 'euw1',
                'lolRank' => $account->getLolRank() ?? 'Unranked',
            ];
        }

        return $result;
    }

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $discordUsername = null;

    public function getDiscordUsername(): ?string
    {
        return $this->discordUsername;
    }

    public function setDiscordUsername(?string $discordUsername): static
    {
        $this->discordUsername = $discordUsername;

        return $this;
    }
}
