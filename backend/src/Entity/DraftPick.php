<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'draft_pick')]
class DraftPick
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
    private ?DraftTeam $team = null;

    #[ORM\Column]
    private int $pickNumber = 1;

    #[ORM\Column]
    private int $roundNumber = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TournamentRegistration $registration = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $cost = 0;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $assignedRole = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $pickedAt = null;

    public function getId(): ?int { return $this->id; }

    public function getTournament(): ?Tournament { return $this->tournament; }
    public function setTournament(?Tournament $tournament): static { $this->tournament = $tournament; return $this; }

    public function getTeam(): ?DraftTeam { return $this->team; }
    public function setTeam(?DraftTeam $team): static { $this->team = $team; return $this; }

    public function getPickNumber(): int { return $this->pickNumber; }
    public function setPickNumber(int $pickNumber): static { $this->pickNumber = $pickNumber; return $this; }

    public function getRoundNumber(): int { return $this->roundNumber; }
    public function setRoundNumber(int $roundNumber): static { $this->roundNumber = $roundNumber; return $this; }

    public function getRegistration(): ?TournamentRegistration { return $this->registration; }
    public function setRegistration(?TournamentRegistration $registration): static { $this->registration = $registration; return $this; }

    public function getCost(): int { return $this->cost; }
    public function setCost(int $cost): static { $this->cost = $cost; return $this; }

    public function getAssignedRole(): ?string { return $this->assignedRole; }
    public function setAssignedRole(?string $assignedRole): static { $this->assignedRole = $assignedRole; return $this; }

    public function getPickedAt(): ?\DateTimeImmutable { return $this->pickedAt; }
    public function setPickedAt(?\DateTimeImmutable $pickedAt): static { $this->pickedAt = $pickedAt; return $this; }
}
