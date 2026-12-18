<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\DraftTeam;
use App\Entity\Tournament;
use App\Entity\TournamentRegistration;
use App\Service\DraftService;
use App\Service\TournamentEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

#[AsCommand(
    name: 'app:dev:tournament-flow',
    description: '[DEV ONLY] Advance a tournament through check-in and draft lobby steps for end-to-end testing',
)]
final class DevTournamentFlowCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DraftService $draftService,
        private readonly TournamentEventPublisher $eventPublisher,
        #[Autowire('%kernel.environment%')]
        private readonly string $appEnv,
        private readonly ?HubInterface $hub = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('tournamentId', InputArgument::REQUIRED, 'Tournament ID')
            ->addOption('step', 's', InputOption::VALUE_REQUIRED, 'Step: checkin | close | init | rank-check | roll | ready | launch | autopick | advance', 'checkin')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Only display current status and counts without modifying data')
            ->addOption('include-standby', null, InputOption::VALUE_NONE, 'Also confirm players currently in standby')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Pass force=true when launching live draft')
            ->addOption('launch', null, InputOption::VALUE_NONE, 'When step=init/ready or advance reaches ready_check, also launch live draft')
            ->addOption('teams', null, InputOption::VALUE_REQUIRED, 'Team count for step=init (4, 8, 12, or 16)')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Draft mode for step=init (budget or free)')
            ->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Team budget for step=init (budget mode)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!in_array($this->appEnv, ['dev', 'test'], true)) {
            $io->error(sprintf('Refusing to run in APP_ENV="%s". Allowed only in dev/test.', $this->appEnv));
            return Command::FAILURE;
        }

        $tournamentId = (int) $input->getArgument('tournamentId');
        $tournament = $this->em->getRepository(Tournament::class)->find($tournamentId);
        if (!$tournament) {
            $io->error(sprintf('Tournament #%d not found.', $tournamentId));
            return Command::FAILURE;
        }

        if ((bool) $input->getOption('status')) {
            $this->printSummary($io, $tournament);
            return Command::SUCCESS;
        }

        $step = strtolower(trim((string) $input->getOption('step')));
        $includeStandby = (bool) $input->getOption('include-standby');
        $force = (bool) $input->getOption('force');
        $autoLaunch = (bool) $input->getOption('launch');
        $teamsOpt = $input->getOption('teams');
        $modeOpt = $input->getOption('mode');
        $budgetOpt = $input->getOption('budget');

        try {
            switch ($step) {
                case 'checkin':
                    $count = $this->confirmRegistrations($tournament, $includeStandby);
                    $io->success(sprintf('Confirmed %d registration(s) for tournament #%d.', $count, $tournamentId));
                    break;

                case 'close':
                    [$confirmed, $standby] = $this->closeCheckin($tournament);
                    $io->success(sprintf('Closed check-in: %d confirmed, %d moved to standby.', $confirmed, $standby));
                    break;

                case 'init':
                    $teamCount = $this->resolveTeamCount($tournament, is_string($teamsOpt) ? $teamsOpt : null);
                    $draftMode = is_string($modeOpt) && in_array(strtolower($modeOpt), ['budget', 'free'], true)
                        ? strtolower($modeOpt)
                        : ($tournament->getDraftMode() ?: 'budget');
                    $teamBudget = $budgetOpt !== null
                        ? (int) $budgetOpt
                        : ($tournament->getTeamBudget() ?? 30);
                    $this->draftService->initializeDraft(
                        $tournament,
                        $teamCount,
                        $draftMode,
                        $teamBudget,
                        null,
                        [],
                        $autoLaunch,
                    );
                    $this->publishDraftState($tournament);
                    $io->success(sprintf(
                        'Initialized draft (%d teams, mode: %s%s)%s.',
                        $teamCount,
                        $draftMode,
                        $draftMode === 'budget' ? sprintf(', budget: %d', $teamBudget) : '',
                        $autoLaunch ? ' and launched live draft' : '',
                    ));
                    break;

                case 'rank-check':
                    $this->draftService->advanceFromRankCheck($tournament);
                    $this->publishDraftState($tournament);
                    $io->success('Advanced from rank check.');
                    break;

                case 'roll':
                    $rounds = $this->rollAllTies($tournament);
                    $this->publishDraftState($tournament);
                    $io->success(sprintf('Rolled tie-breakers (%d round(s)).', $rounds));
                    break;

                case 'ready':
                    $teamsCount = $this->markAllCaptainsReady($tournament);
                    if ($autoLaunch) {
                        $this->draftService->launchLiveDraft($tournament, $force);
                    }
                    $this->publishDraftState($tournament);
                    $io->success(sprintf('Marked %d captain(s) ready%s.', $teamsCount, $autoLaunch ? ' and launched live draft' : ''));
                    break;

                case 'launch':
                    $this->draftService->launchLiveDraft($tournament, $force);
                    $this->publishDraftState($tournament);
                    $io->success('Live draft launched.');
                    break;

                case 'autopick':
                    $picked = $this->draftService->autoPick($tournament, true);
                    $this->publishDraftState($tournament);
                    $io->success(sprintf('Auto-picked %d player(s).', $picked));
                    break;

                case 'advance':
                    $this->runAdvance($io, $tournament, $includeStandby, $autoLaunch, $force);
                    break;

                default:
                    $io->error(sprintf('Unknown step "%s". Expected: checkin | close | init | rank-check | roll | ready | launch | autopick | advance', $step));
                    return Command::FAILURE;
            }
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $this->printSummary($io, $tournament);
        return Command::SUCCESS;
    }

    private function confirmRegistrations(Tournament $tournament, bool $includeStandby): int
    {
        if (in_array($tournament->getStatus(), ['draft', 'active', 'completed'], true)) {
            throw new \RuntimeException('Cannot confirm check-in after draft has started.');
        }

        $regs = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $changed = 0;

        foreach ($regs as $reg) {
            $status = $reg->getCheckinStatus();
            if ($status === 'pending' || ($includeStandby && $status === 'standby')) {
                $reg->setCheckinStatus('confirmed');
                if ($reg->getCheckedInAt() === null) {
                    $reg->setCheckedInAt($now);
                }
                $changed++;
            }
        }

        $this->em->flush();
        if ($changed > 0 && $tournament->getId() !== null) {
            $this->eventPublisher->publishTournamentChanged($tournament->getId(), 'checkin_bulk_confirmed');
        }

        return $changed;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function closeCheckin(Tournament $tournament): array
    {
        if (in_array($tournament->getStatus(), ['draft', 'active', 'completed'], true)) {
            throw new \RuntimeException('Check-in is already closed / draft started.');
        }

        $regs = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        $confirmed = 0;
        $movedToStandby = 0;

        foreach ($regs as $reg) {
            if ($reg->getCheckinStatus() === 'confirmed') {
                $confirmed++;
            } elseif ($reg->getCheckinStatus() === 'pending') {
                $reg->setCheckinStatus('standby');
                $reg->setCheckedInAt(null);
                $movedToStandby++;
            }
        }

        $tournament->setStatus('closed');
        $tournament->setDraftLobbyPhase('assigning_captains');
        $this->em->flush();

        if ($tournament->getId() !== null) {
            $this->eventPublisher->publishTournamentChanged($tournament->getId(), 'checkin_closed');
        }

        return [$confirmed, $movedToStandby];
    }

    private function resolveTeamCount(Tournament $tournament, ?string $raw): int
    {
        $candidate = $raw !== null ? (int) $raw : (int) ($tournament->getMaxTeams() ?? 4);
        if (!in_array($candidate, [4, 8, 12, 16], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid team count %d. Allowed: 4, 8, 12, 16.', $candidate));
        }

        return $candidate;
    }

    private function rollAllTies(Tournament $tournament): int
    {
        $rounds = 0;
        for ($i = 0; $i < 10; $i++) {
            $this->draftService->rollTieBreaker($tournament, null, true, null, true);
            $rounds++;
            if ($tournament->getDraftLobbyPhase() !== 'rolling_ties') {
                break;
            }
        }
        return $rounds;
    }

    private function markAllCaptainsReady(Tournament $tournament): int
    {
        $teams = $this->em->getRepository(DraftTeam::class)->findBy(['tournament' => $tournament]);
        if ($teams === []) {
            throw new \RuntimeException('No draft teams found. Initialize the draft first.');
        }

        foreach ($teams as $team) {
            $teamId = $team->getId();
            if ($teamId !== null) {
                $this->draftService->setCaptainReady($tournament, $teamId, true);
            }
        }

        return count($teams);
    }

    private function runAdvance(
        SymfonyStyle $io,
        Tournament $tournament,
        bool $includeStandby,
        bool $autoLaunch,
        bool $force,
    ): void {
        $status = $tournament->getStatus();

        if (in_array($status, ['registration', 'checkin'], true)) {
            $confirmedNow = $this->confirmRegistrations($tournament, $includeStandby);
            [$confirmed, $standby] = $this->closeCheckin($tournament);
            $io->success(sprintf('Check-in completed (+%d confirmed now; total %d confirmed, %d standby). Now open the draft in UI or run --step=init.', $confirmedNow, $confirmed, $standby));
            return;
        }

        $phase = $tournament->getDraftLobbyPhase();
        if ($phase === 'checking_ranks') {
            $this->draftService->advanceFromRankCheck($tournament);
            $phase = $tournament->getDraftLobbyPhase();
            $io->note(sprintf('Advanced rank check -> phase "%s".', $phase));
        }

        if ($phase === 'rolling_ties') {
            $rounds = $this->rollAllTies($tournament);
            $phase = $tournament->getDraftLobbyPhase();
            $io->note(sprintf('Resolved tie-breakers in %d round(s) -> phase "%s".', $rounds, $phase));
        }

        if ($phase === 'ready_check') {
            $teamsCount = $this->markAllCaptainsReady($tournament);
            $io->note(sprintf('Marked %d captain(s) ready.', $teamsCount));
            if ($autoLaunch) {
                $this->draftService->launchLiveDraft($tournament, $force);
                $io->success('Live draft launched.');
            }
            $this->publishDraftState($tournament);
            return;
        }

        $this->publishDraftState($tournament);
        $io->note(sprintf('Nothing to auto-advance for status="%s", draftLobbyPhase="%s".', (string) $status, $phase));
    }

    private function publishDraftState(Tournament $tournament): void
    {
        $tournamentId = $tournament->getId();
        if ($this->hub === null || $tournamentId === null) {
            return;
        }
        try {
            $state = $this->draftService->buildState($tournament);
            $this->hub->publish(new Update(
                sprintf('/tournaments/%d/draft', $tournamentId),
                json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ));
        } catch (\Throwable) {
            // Ignore Mercure outage in CLI helper
        }
    }

    private function printSummary(SymfonyStyle $io, Tournament $tournament): void
    {
        $regs = $this->em->getRepository(TournamentRegistration::class)->findBy(['tournament' => $tournament]);
        $counts = ['confirmed' => 0, 'pending' => 0, 'standby' => 0, 'captains' => 0];

        foreach ($regs as $reg) {
            $st = $reg->getCheckinStatus();
            if (array_key_exists($st, $counts)) {
                $counts[$st]++;
            }
            if ($reg->isCaptainWilling()) {
                $counts['captains']++;
            }
        }

        $teamsCount = count($this->em->getRepository(DraftTeam::class)->findBy(['tournament' => $tournament]));

        $io->definitionList(
            ['Tournament' => sprintf('#%d %s', (int) $tournament->getId(), (string) $tournament->getName())],
            ['Status' => (string) $tournament->getStatus()],
            ['Draft Lobby Phase' => $tournament->getDraftLobbyPhase()],
            ['Registrations' => sprintf('%d total (confirmed: %d, pending: %d, standby: %d, captains: %d)', count($regs), $counts['confirmed'], $counts['pending'], $counts['standby'], $counts['captains'])],
            ['Draft Teams' => (string) $teamsCount],
        );
    }
}
