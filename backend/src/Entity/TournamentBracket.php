<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'tournament_bracket')]
class TournamentBracket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?Tournament $tournament = null;

    #[ORM\Column(length: 32, options: ['default' => 'single_elimination'])]
    private string $format = 'single_elimination';

    #[ORM\Column(options: ['default' => false])]
    private bool $thirdPlaceMatch = false;

    #[ORM\Column(length: 32, options: ['default' => 'roster_strength'])]
    private string $seedingMode = 'roster_strength';

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    private array $seedTeamIds = [];

    #[ORM\Column(length: 24, options: ['default' => 'seeding'])]
    private string $status = 'seeding';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $championTeam = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $runnerUpTeam = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $thirdPlaceTeam = null;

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

    public function getId(): ?int { return $this->id; }

    public function getTournament(): ?Tournament { return $this->tournament; }
    public function setTournament(?Tournament $tournament): static { $this->tournament = $tournament; return $this; }

    public function getFormat(): string { return $this->format; }
    public function setFormat(string $format): static { $this->format = $format; return $this; }

    public function hasThirdPlaceMatch(): bool { return $this->thirdPlaceMatch; }
    public function setThirdPlaceMatch(bool $thirdPlaceMatch): static { $this->thirdPlaceMatch = $thirdPlaceMatch; return $this; }

    public function getSeedingMode(): string { return $this->seedingMode; }
    public function setSeedingMode(string $seedingMode): static { $this->seedingMode = $seedingMode; return $this; }

    /** @return list<int> */
    public function getSeedTeamIds(): array { return array_values(array_map('intval', $this->seedTeamIds)); }
    /** @param list<int> $seedTeamIds */
    public function setSeedTeamIds(array $seedTeamIds): static
    {
        $this->seedTeamIds = array_values(array_map('intval', $seedTeamIds));
        return $this;
    }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getChampionTeam(): ?DraftTeam { return $this->championTeam; }
    public function setChampionTeam(?DraftTeam $championTeam): static { $this->championTeam = $championTeam; return $this; }

    public function getRunnerUpTeam(): ?DraftTeam { return $this->runnerUpTeam; }
    public function setRunnerUpTeam(?DraftTeam $runnerUpTeam): static { $this->runnerUpTeam = $runnerUpTeam; return $this; }

    public function getThirdPlaceTeam(): ?DraftTeam { return $this->thirdPlaceTeam; }
    public function setThirdPlaceTeam(?DraftTeam $thirdPlaceTeam): static { $this->thirdPlaceTeam = $thirdPlaceTeam; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        return $this;
    }
}
