<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'draft_team')]
class DraftTeam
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
    private ?TournamentRegistration $captain = null;

    #[ORM\Column(length: 100)]
    private string $name = '';

    #[ORM\Column]
    private int $seedOrder = 1;

    #[ORM\Column(nullable: true)]
    private ?int $rollValue = null;


    #[ORM\Column(length: 64, nullable: true)]
    private ?string $tieGroup = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isReady = false;
    #[ORM\Column(options: ['default' => 0])]
    private int $captainCost = 0;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $captainRole = null;

    public function getId(): ?int { return $this->id; }

    public function getTournament(): ?Tournament { return $this->tournament; }
    public function setTournament(?Tournament $tournament): static { $this->tournament = $tournament; return $this; }

    public function getCaptain(): ?TournamentRegistration { return $this->captain; }
    public function setCaptain(?TournamentRegistration $captain): static { $this->captain = $captain; return $this; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getSeedOrder(): int { return $this->seedOrder; }
    public function setSeedOrder(int $seedOrder): static { $this->seedOrder = $seedOrder; return $this; }

    public function getRollValue(): ?int { return $this->rollValue; }
    public function setRollValue(?int $rollValue): static { $this->rollValue = $rollValue; return $this; }


    public function getTieGroup(): ?string { return $this->tieGroup; }
    public function setTieGroup(?string $tieGroup): static { $this->tieGroup = $tieGroup; return $this; }

    public function isReady(): bool { return $this->isReady; }
    public function setIsReady(bool $isReady): static { $this->isReady = $isReady; return $this; }
    public function getCaptainCost(): int { return $this->captainCost; }
    public function setCaptainCost(int $captainCost): static { $this->captainCost = $captainCost; return $this; }

    public function getCaptainRole(): ?string { return $this->captainRole; }
    public function setCaptainRole(?string $captainRole): static { $this->captainRole = $captainRole; return $this; }
}
