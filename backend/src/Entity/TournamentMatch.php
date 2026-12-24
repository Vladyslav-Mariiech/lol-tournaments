<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'tournament_match')]
class TournamentMatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Tournament $tournament = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?TournamentBracket $bracket = null;

    #[ORM\Column(length: 24, options: ['default' => 'winners'])]
    private string $stage = 'winners';

    #[ORM\Column]
    private int $roundNumber = 1;

    #[ORM\Column]
    private int $matchNumber = 1;

    #[ORM\Column]
    private int $displayOrder = 1;

    #[ORM\Column(options: ['default' => 1])]
    private int $bestOf = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $teamA = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $teamB = null;

    #[ORM\Column(nullable: true)]
    private ?int $seedA = null;

    #[ORM\Column(nullable: true)]
    private ?int $seedB = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $byeSlotA = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $byeSlotB = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $scoreA = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $scoreB = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DraftTeam $winner = null;

    #[ORM\Column(length: 24, options: ['default' => 'pending'])]
    private string $status = 'pending';

    #[ORM\Column(options: ['default' => false])]
    private bool $isBye = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TournamentMatch $nextWinnerMatch = null;

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $nextWinnerSlot = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TournamentMatch $nextLoserMatch = null;

    #[ORM\Column(length: 4, nullable: true)]
    private ?string $nextLoserSlot = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    public function getId(): ?int { return $this->id; }

    public function getTournament(): ?Tournament { return $this->tournament; }
    public function setTournament(?Tournament $tournament): static { $this->tournament = $tournament; return $this; }

    public function getBracket(): ?TournamentBracket { return $this->bracket; }
    public function setBracket(?TournamentBracket $bracket): static { $this->bracket = $bracket; return $this; }

    public function getStage(): string { return $this->stage; }
    public function setStage(string $stage): static { $this->stage = $stage; return $this; }

    public function getRoundNumber(): int { return $this->roundNumber; }
    public function setRoundNumber(int $roundNumber): static { $this->roundNumber = $roundNumber; return $this; }

    public function getMatchNumber(): int { return $this->matchNumber; }
    public function setMatchNumber(int $matchNumber): static { $this->matchNumber = $matchNumber; return $this; }

    public function getDisplayOrder(): int { return $this->displayOrder; }
    public function setDisplayOrder(int $displayOrder): static { $this->displayOrder = $displayOrder; return $this; }

    public function getBestOf(): int { return $this->bestOf; }
    public function setBestOf(int $bestOf): static { $this->bestOf = $bestOf; return $this; }

    public function getTeamA(): ?DraftTeam { return $this->teamA; }
    public function setTeamA(?DraftTeam $teamA): static { $this->teamA = $teamA; return $this; }

    public function getTeamB(): ?DraftTeam { return $this->teamB; }
    public function setTeamB(?DraftTeam $teamB): static { $this->teamB = $teamB; return $this; }

    public function getSeedA(): ?int { return $this->seedA; }
    public function setSeedA(?int $seedA): static { $this->seedA = $seedA; return $this; }

    public function getSeedB(): ?int { return $this->seedB; }
    public function setSeedB(?int $seedB): static { $this->seedB = $seedB; return $this; }

    public function isByeSlotA(): bool { return $this->byeSlotA; }
    public function setByeSlotA(bool $byeSlotA): static { $this->byeSlotA = $byeSlotA; return $this; }

    public function isByeSlotB(): bool { return $this->byeSlotB; }
    public function setByeSlotB(bool $byeSlotB): static { $this->byeSlotB = $byeSlotB; return $this; }

    public function getScoreA(): int { return $this->scoreA; }
    public function setScoreA(int $scoreA): static { $this->scoreA = $scoreA; return $this; }

    public function getScoreB(): int { return $this->scoreB; }
    public function setScoreB(int $scoreB): static { $this->scoreB = $scoreB; return $this; }

    public function getWinner(): ?DraftTeam { return $this->winner; }
    public function setWinner(?DraftTeam $winner): static { $this->winner = $winner; return $this; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function isBye(): bool { return $this->isBye; }
    public function setIsBye(bool $isBye): static { $this->isBye = $isBye; return $this; }

    public function getNextWinnerMatch(): ?TournamentMatch { return $this->nextWinnerMatch; }
    public function setNextWinnerMatch(?TournamentMatch $nextWinnerMatch): static { $this->nextWinnerMatch = $nextWinnerMatch; return $this; }

    public function getNextWinnerSlot(): ?string { return $this->nextWinnerSlot; }
    public function setNextWinnerSlot(?string $nextWinnerSlot): static { $this->nextWinnerSlot = $nextWinnerSlot; return $this; }

    public function getNextLoserMatch(): ?TournamentMatch { return $this->nextLoserMatch; }
    public function setNextLoserMatch(?TournamentMatch $nextLoserMatch): static { $this->nextLoserMatch = $nextLoserMatch; return $this; }

    public function getNextLoserSlot(): ?string { return $this->nextLoserSlot; }
    public function setNextLoserSlot(?string $nextLoserSlot): static { $this->nextLoserSlot = $nextLoserSlot; return $this; }

    public function getCompletedAt(): ?\DateTimeImmutable { return $this->completedAt; }
    public function setCompletedAt(?\DateTimeImmutable $completedAt): static { $this->completedAt = $completedAt; return $this; }
}
