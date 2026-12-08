<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Riot\RiotAccountStatsSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:riot:sync-stats',
    description: 'Sync Summoner icon, winrate, main roles and top champions from Riot API into user_riot_league_accounts.stats_json',
)]
final class SyncRiotAccountStatsCommand extends Command
{
    public function __construct(
        private readonly RiotAccountStatsSyncService $syncService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tournament', 't', InputOption::VALUE_OPTIONAL, 'Sync only participants of a specific tournament ID')
            ->addOption('account', 'a', InputOption::VALUE_OPTIONAL, 'Sync a single user_riot_league_accounts ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $accountId = $input->getOption('account');
        if ($accountId !== null) {
            $stats = $this->syncService->syncAccountById((int) $accountId);
            if ($stats === null) {
                $io->error("Account #{$accountId} not found.");
                return Command::FAILURE;
            }
            $io->success("Synced stats for account #{$accountId}.");
            return Command::SUCCESS;
        }

        $tournamentId = $input->getOption('tournament');
        $count = $this->syncService->syncAll($tournamentId !== null ? (int) $tournamentId : null);
        $io->success("Synced Riot stats for {$count} account(s).");

        return Command::SUCCESS;
    }
}
