<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'champion_draft_session')]
#[ORM\UniqueConstraint(name: 'uniq_champion_draft_slug', columns: ['slug'])]
class ChampionDraftSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 24)]
    private string $slug = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TournamentMatch $tournamentMatch = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\Column(length: 80)]
    private string $team1Name = 'Team 1';

    #[ORM\Column(length: 80)]
    private string $team2Name = 'Team 2';

    #[ORM\Column(length: 20, options: ['default' => 'normal'])]
    private string $mode = 'normal';

    #[ORM\Column(length: 24, options: ['default' => 'default'])]
    private string $pickMode = 'default';

    #[ORM\Column(options: ['default' => 1])]
    private int $gamesCount = 1;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $disabledChampions = [];

    /**
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $games = [];

    #[ORM\Column(length: 48, nullable: true)]
    private ?string $team1SeatToken = null;

    #[ORM\Column(nullable: true)]
    private ?int $team1UserId = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $team1SeatName = null;

    #[ORM\Column(length: 48, nullable: true)]
    private ?string $team2SeatToken = null;

    #[ORM\Column(nullable: true)]
    private ?int $team2UserId = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $team2SeatName = null;

    #[ORM\Column(length: 20, options: ['default' => 'lobby'])]
    private string $status = 'lobby';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;
        return $this;
    }

    public function getTournamentMatch(): ?TournamentMatch
    {
        return $this->tournamentMatch;
    }

    public function setTournamentMatch(?TournamentMatch $tournamentMatch): static
    {
        $this->tournamentMatch = $tournamentMatch;
        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): static
    {
        $this->createdBy = $createdBy;
        return $this;
    }

    public function getTeam1Name(): string
    {
        return $this->team1Name;
    }

    public function setTeam1Name(string $team1Name): static
    {
        $this->team1Name = $team1Name;
        return $this;
    }

    public function getTeam2Name(): string
    {
        return $this->team2Name;
    }

    public function setTeam2Name(string $team2Name): static
    {
        $this->team2Name = $team2Name;
        return $this;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function setMode(string $mode): static
    {
        $this->mode = $mode;
        return $this;
    }

    public function getPickMode(): string
    {
        return $this->pickMode;
    }

    public function setPickMode(string $pickMode): static
    {
        $this->pickMode = $pickMode;
        return $this;
    }

    public function getGamesCount(): int
    {
        return $this->gamesCount;
    }

    public function setGamesCount(int $gamesCount): static
    {
        $this->gamesCount = $gamesCount;
        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDisabledChampions(): array
    {
        return $this->disabledChampions;
    }

    /**
     * @param list<string> $disabledChampions
     */
    public function setDisabledChampions(array $disabledChampions): static
    {
        $this->disabledChampions = array_values(array_unique($disabledChampions));
        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getGames(): array
    {
        return $this->games;
    }

    /**
     * @param list<array<string, mixed>> $games
     */
    public function setGames(array $games): static
    {
        $this->games = $games;
        return $this;
    }

    public function getTeam1SeatToken(): ?string
    {
        return $this->team1SeatToken;
    }

    public function setTeam1SeatToken(?string $team1SeatToken): static
    {
        $this->team1SeatToken = $team1SeatToken;
        return $this;
    }

    public function getTeam1UserId(): ?int
    {
        return $this->team1UserId;
    }

    public function setTeam1UserId(?int $team1UserId): static
    {
        $this->team1UserId = $team1UserId;
        return $this;
    }

    public function getTeam1SeatName(): ?string
    {
        return $this->team1SeatName;
    }

    public function setTeam1SeatName(?string $team1SeatName): static
    {
        $this->team1SeatName = $team1SeatName;
        return $this;
    }

    public function getTeam2SeatToken(): ?string
    {
        return $this->team2SeatToken;
    }

    public function setTeam2SeatToken(?string $team2SeatToken): static
    {
        $this->team2SeatToken = $team2SeatToken;
        return $this;
    }

    public function getTeam2UserId(): ?int
    {
        return $this->team2UserId;
    }

    public function setTeam2UserId(?int $team2UserId): static
    {
        $this->team2UserId = $team2UserId;
        return $this;
    }

    public function getTeam2SeatName(): ?string
    {
        return $this->team2SeatName;
    }

    public function setTeam2SeatName(?string $team2SeatName): static
    {
        $this->team2SeatName = $team2SeatName;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
