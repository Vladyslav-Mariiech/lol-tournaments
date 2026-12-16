<?php

namespace App\Entity;

use App\Repository\TournamentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TournamentRepository::class)]
class Tournament
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 50)]
    private ?string $format = '5v5';

    #[ORM\Column(length: 20)]
    private ?string $status = 'registration';

    #[ORM\Column]
    private ?int $maxTeams = 16;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $ratingAdjustmentDate = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $draftDate = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $startDate = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $checkinOpensAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $checkinDeadline = null;

    #[ORM\Column(length: 30, options: ['default' => 'assigning_captains'])]
    private string $draftLobbyPhase = 'assigning_captains';

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $rollDeadline = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $bannerUrl = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(length: 20, options: ['default' => 'budget'])]
    private string $draftMode = 'budget'; // 'budget' | 'free'

    #[ORM\Column(nullable: true, options: ['default' => 30])]
    private ?int $teamBudget = 30;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $rankCosts = null;

    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $rules = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    /**
     * @var Collection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: User::class)]
    #[ORM\JoinTable(name: 'tournament_co_organizer')]
    private Collection $coOrganizers;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->coOrganizers = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;
        return $this;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    public function setFormat(string $format): static
    {
        $this->format = $format;
        return $this;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function getMaxTeams(): ?int
    {
        return $this->maxTeams;
    }

    public function setMaxTeams(int $maxTeams): static
    {
        $this->maxTeams = $maxTeams;
        return $this;
    }

    public function getRatingAdjustmentDate(): ?\DateTimeInterface
    {
        return $this->ratingAdjustmentDate;
    }

    public function setRatingAdjustmentDate(?\DateTimeInterface $ratingAdjustmentDate): static
    {
        $this->ratingAdjustmentDate = $ratingAdjustmentDate;
        return $this;
    }

    public function getDraftDate(): ?\DateTimeInterface
    {
        return $this->draftDate;
    }

    public function setDraftDate(?\DateTimeInterface $draftDate): static
    {
        $this->draftDate = $draftDate;
        return $this;
    }

    public function getStartDate(): ?\DateTimeInterface
    {
        return $this->startDate;
    }

    public function setStartDate(?\DateTimeInterface $startDate): static
    {
        $this->startDate = $startDate;
        return $this;
    }

    public function getCheckinOpensAt(): ?\DateTimeInterface
    {
        return $this->checkinOpensAt;
    }

    public function setCheckinOpensAt(?\DateTimeInterface $checkinOpensAt): static
    {
        $this->checkinOpensAt = $checkinOpensAt;
        return $this;
    }

    public function getCheckinDeadline(): ?\DateTimeInterface
    {
        return $this->checkinDeadline;
    }

    public function setCheckinDeadline(?\DateTimeInterface $checkinDeadline): static
    {
        $this->checkinDeadline = $checkinDeadline;
        return $this;
    }

    public function getDraftLobbyPhase(): string
    {
        return $this->draftLobbyPhase;
    }

    public function setDraftLobbyPhase(string $draftLobbyPhase): static
    {
        $this->draftLobbyPhase = $draftLobbyPhase;
        return $this;
    }

    public function getRollDeadline(): ?\DateTimeInterface
    {
        return $this->rollDeadline;
    }

    public function setRollDeadline(?\DateTimeInterface $rollDeadline): static
    {
        $this->rollDeadline = $rollDeadline;
        return $this;
    }

    public function getBannerUrl(): ?string
    {
        return $this->bannerUrl;
    }

    public function setBannerUrl(?string $bannerUrl): static
    {
        $this->bannerUrl = $bannerUrl;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getDraftMode(): string
    {
        return $this->draftMode;
    }

    public function setDraftMode(string $draftMode): static
    {
        $this->draftMode = $draftMode;
        return $this;
    }

    public function getTeamBudget(): ?int
    {
        return $this->teamBudget;
    }

    public function setTeamBudget(?int $teamBudget): static
    {
        $this->teamBudget = $teamBudget;
        return $this;
    }

    public function getRankCosts(): ?array
    {
        return $this->rankCosts;
    }

    public function setRankCosts(?array $rankCosts): static
    {
        $this->rankCosts = $rankCosts;
        return $this;
    }

    public function getRules(): ?array
    {
        return $this->rules;
    }

    public function setRules(?array $rules): static
    {
        $this->rules = $rules;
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

    /**
     * @return Collection<int, User>
     */
    public function getCoOrganizers(): Collection
    {
        return $this->coOrganizers;
    }

    public function addCoOrganizer(User $user): static
    {
        if (!$this->coOrganizers->contains($user)) {
            $this->coOrganizers->add($user);
        }

        return $this;
    }

    public function removeCoOrganizer(User $user): static
    {
        $this->coOrganizers->removeElement($user);

        return $this;
    }

    public function isOrganizerOrCoOrganizer(?User $user): bool
    {
        if ($user === null || $user->getId() === null) {
            return false;
        }

        if ($this->createdBy?->getId() === $user->getId()) {
            return true;
        }

        foreach ($this->coOrganizers as $coOrganizer) {
            if ($coOrganizer->getId() === $user->getId()) {
                return true;
            }
        }

        return false;
    }
}
