<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\MemberStatus;
use App\Persistence\MemberRepository;
use App\Persistence\RoundRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'rounds:pick', description: 'Assign pickers to films that have none; when all have one, correct the newest film.')]
final class AssignPickersCommand extends Command
{
    private const string EXTERNAL = '— mark as external (never ask again)';
    private const string SKIP = '— skip for now (decide later)';

    public function __construct(
        private readonly MemberRepository $members,
        private readonly RoundRepository $rounds,
    ) {
        parent::__construct();
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $usernameByLabel = $this->activeMemberLabels();
        if ($usernameByLabel === []) {
            $io->error('No active members in the database.');

            return Command::FAILURE;
        }

        $films = $this->rounds->filmsWithoutPicker();
        if ($films === []) {
            return $this->correctNewestFilm($io, $usernameByLabel);
        }

        $choices = [...array_keys($usernameByLabel), self::EXTERNAL, self::SKIP];
        $assigned = 0;
        $external = 0;
        $currentRound = null;

        foreach ($films as $film) {
            if ($film['round'] !== $currentRound) {
                $currentRound = $film['round'];
                $io->section(sprintf('Round %d', $currentRound));
            }

            $choice = $io->choice(sprintf('Who picked "%s"?', $film['title']), $choices, self::SKIP);
            if ($choice === self::SKIP) {
                continue;
            }
            if ($choice === self::EXTERNAL) {
                $this->rounds->markExternal($film['round'], $film['slug']);
                ++$external;

                continue;
            }

            $this->rounds->setPicker($film['round'], $film['slug'], $usernameByLabel[$choice]);
            ++$assigned;
        }

        $io->success(sprintf('Assigned %d picker(s), marked %d external.', $assigned, $external));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, string> $usernameByLabel
     */
    private function correctNewestFilm(SymfonyStyle $io, array $usernameByLabel): int
    {
        $film = $this->rounds->latestFilm();
        if ($film === null || $film['picker'] === null) {
            $io->success('Every film already has a picker. Nothing to assign.');

            return Command::SUCCESS;
        }

        $choice = $io->choice(
            sprintf('Who picked "%s"?', $film['title']),
            array_keys($usernameByLabel),
            array_search($film['picker'], $usernameByLabel, true) ?: null,
        );

        if ($usernameByLabel[$choice] === $film['picker']) {
            $io->success('Nothing changed.');

            return Command::SUCCESS;
        }

        $this->rounds->setPicker($film['round'], $film['slug'], $usernameByLabel[$choice]);
        $io->success(sprintf('"%s" is picked by %s now.', $film['title'], $choice));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function activeMemberLabels(): array
    {
        $labels = [];
        foreach ($this->members->all() as $member) {
            if ($member->status !== MemberStatus::Active) {
                continue;
            }
            $labels[sprintf('%s (@%s)', $member->displayName, $member->username)] = $member->username;
        }

        return $labels;
    }
}
