<?php

declare(strict_types=1);

namespace App\Console;

use App\Letterboxd\FilmPage;
use App\Letterboxd\Posters;
use App\Persistence\FilmRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'posters:fetch',
    description: 'Download film posters and backdrop stills into public/posters/.',
)]
final class FetchPostersCommand extends Command
{
    public function __construct(
        private readonly FilmPage $filmPage,
        private readonly Posters $posters,
        private readonly FilmRepository $films,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Re-download posters and backdrops that already exist')]
        bool $force = false,
    ): int {
        $downloaded = 0;
        $skipped = 0;

        foreach ($this->films->slugs() as $slug) {
            if (!$force && $this->posters->has($slug) && !$this->posters->resize($slug)) {
                $io->warning("Could not resize {$slug}.");
            }
            if (!$force && $this->posters->complete($slug)) {
                ++$skipped;
                continue;
            }

            foreach ($this->posters->store($slug, $this->filmPage->fetch($slug), $force) as $missing) {
                $io->warning("No {$missing} for {$slug}.");
            }
            $io->writeln("fetched {$slug}");
            ++$downloaded;
        }

        $io->success(sprintf('Fetched %d, skipped %d.', $downloaded, $skipped));

        return Command::SUCCESS;
    }
}
