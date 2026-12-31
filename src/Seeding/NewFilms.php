<?php

declare(strict_types=1);

namespace App\Seeding;

use App\Domain\Film;
use App\Letterboxd\FilmPage;
use App\Persistence\FilmRepository;
use App\Persistence\MemberRepository;
use App\Persistence\RoundRepository;

final readonly class NewFilms
{
    private const string SLUG = '/^[a-z0-9][a-z0-9-]*$/';

    public function __construct(
        private FilmPage $page,
        private FilmRepository $films,
        private MemberRepository $members,
        private RoundRepository $rounds,
    ) {
    }

    /**
     * @return list<string>
     */
    public function pending(string $htmlDir): array
    {
        $placed = array_flip($this->rounds->placedFilms());

        $files = glob("{$htmlDir}/friends/*.html") ?: [];
        usort($files, static fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        $pending = [];
        foreach ($files as $file) {
            $slug = basename($file, '.html');
            if (!isset($placed[$slug]) && preg_match(self::SLUG, $slug) === 1) {
                $pending[] = $slug;
            }
        }

        return $pending;
    }

    /**
     * Films are picked on Mondays, so one added later in the week is dated the Monday of that week.
     *
     * @return array{slug: string, title: string, round: int, position: int, picker: ?string}|null
     */
    public function add(string $slug, string $addedOn): ?array
    {
        $film = $this->page->fetch($slug);
        if ($film === null) {
            return null;
        }

        // The page may have redirected to a canonical slug.
        $slug = $film->slug;

        $this->films->save(new Film($slug, $film->title));
        if ($film->details !== null) {
            $this->films->saveDetails($slug, $film->details);
        }

        $slot = $this->rounds->slotOf($slug) ?? $this->nextSlot();

        $this->rounds->ensure($slot['round']);
        $pickedOn = new \DateTimeImmutable($addedOn)->modify('monday this week')->format('Y-m-d');
        $this->rounds->addFilm($slot['round'], $slug, $slot['picker'], $slot['position'], $pickedOn);

        return ['slug' => $slug, 'title' => $film->title, ...$slot];
    }

    /**
     * @return array{round: int, position: int, picker: ?string}
     */
    private function nextSlot(): array
    {
        $last = $this->rounds->lastRound() ?? 1;
        $full = $this->rounds->filmCount($last) >= count($this->members->rotation());

        $round = $full ? $last + 1 : $last;

        return [
            'round' => $round,
            'position' => $full ? 1 : $this->rounds->maxPosition($last) + 1,
            'picker' => $this->nextPicker($round),
        ];
    }

    private function nextPicker(int $round): ?string
    {
        $queue = array_column($this->members->rotation(), 'username');
        $picked = array_values(array_intersect($this->rounds->pickersIn($round), $queue));

        $afterLastPicker = $picked === [] ? 0 : (int) array_search(array_last($picked), $queue, true) + 1;
        $upcoming = [...array_slice($queue, $afterLastPicker), ...array_slice($queue, 0, $afterLastPicker)];

        return array_first(array_diff($upcoming, $picked));
    }
}
