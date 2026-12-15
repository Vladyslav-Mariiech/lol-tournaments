<?php

namespace App\Entity;

use App\Repository\TournamentRegistrationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TournamentRegistrationRepository::class)]
#[ORM\Table(name: 'tournament_registration')]
class TournamentRegistration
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
    private ?User $user = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $riotId = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $region = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $lolRank = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $secondaryAccounts = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $opggUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $leagueofgraphsUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $dpmUrl = null;
    #[ORM\Column(nullable: true)]
    private ?int $customCost = null;


    #[ORM\Column]
    private bool $isCaptainWilling = false;


    #[ORM\Column(length: 20, options: ['default' => 'pending'])]
    private string $checkinStatus = 'pending';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checkedInAt = null;
    #[ORM\Column]
    private ?\DateTimeImmutable $registeredAt = null;

    public function __construct()
    {
        $this->registeredAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function getId(): ?int { return $this->id; }

    public function getTournament(): ?Tournament { return $this->tournament; }
    public function setTournament(?Tournament $tournament): static { $this->tournament = $tournament; return $this; }

    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $user): static { $this->user = $user; return $this; }

    public function getRiotId(): ?string { return $this->riotId; }
    public function setRiotId(?string $riotId): static { $this->riotId = $riotId; return $this; }

    public function getRegion(): ?string { return $this->region; }
    public function setRegion(?string $region): static { $this->region = $region; return $this; }

    public function getLolRank(): ?string { return $this->lolRank; }
    public function setLolRank(?string $lolRank): static { $this->lolRank = $lolRank; return $this; }

    /**
     * @return array<int, array{riotId: string, region: string, lolRank: string}>
     */
    public function getSecondaryAccounts(): array { return $this->secondaryAccounts ?? []; }
    public function setSecondaryAccounts(?array $secondaryAccounts): static { $this->secondaryAccounts = $secondaryAccounts; return $this; }

    public function getOpggUrl(): ?string { return $this->opggUrl; }
    public function setOpggUrl(?string $opggUrl): static { $this->opggUrl = $opggUrl; return $this; }

    public function getLeagueofgraphsUrl(): ?string { return $this->leagueofgraphsUrl; }
    public function setLeagueofgraphsUrl(?string $leagueofgraphsUrl): static { $this->leagueofgraphsUrl = $leagueofgraphsUrl; return $this; }

    public function getDpmUrl(): ?string { return $this->dpmUrl; }
    public function setDpmUrl(?string $dpmUrl): static { $this->dpmUrl = $dpmUrl; return $this; }

    public function getCustomCost(): ?int { return $this->customCost; }
    public function setCustomCost(?int $customCost): static {$this->customCost = $customCost; return$this; }

    public function isCaptainWilling(): bool { return $this->isCaptainWilling; }
    public function setIsCaptainWilling(bool $isCaptainWilling): static { $this->isCaptainWilling = $isCaptainWilling; return $this; }


    public function getCheckinStatus(): string { return $this->checkinStatus; }
    public function setCheckinStatus(string $checkinStatus): static { $this->checkinStatus = $checkinStatus; return $this; }

    public function getCheckedInAt(): ?\DateTimeImmutable { return $this->checkedInAt; }
    public function setCheckedInAt(?\DateTimeImmutable $checkedInAt): static { $this->checkedInAt = $checkedInAt; return $this; }
    public function getRegisteredAt(): ?\DateTimeImmutable { return $this->registeredAt; }
}
