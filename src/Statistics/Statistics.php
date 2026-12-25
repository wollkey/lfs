<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Domain\MemberStatus;

final readonly class Statistics
{
    public function __construct(
        private \PDO $pdo,
        private int $quorum = 5,
        private int $minCuratorPicks = 2,
        private int $minCriticRatings = 20,
        private int $minSharedFilms = 15,
    ) {
    }

    public function facts(): ClubFacts
    {
        $critics = array_map(
            static fn (array $r) => new MemberFigure($r['username'], $r['display_name'], round((float) $r['value'], 1)),
            $this->pdo->query(<<<SQL
                    SELECT m.username, m.display_name, AVG(r.score) AS value
                    FROM ratings r
                    JOIN members m ON m.username = r.member_username
                    GROUP BY m.username
                    HAVING COUNT(*) >= {$this->minCriticRatings}
                SQL)->fetchAll(),
        );
        $criticAverage = static fn (MemberFigure $m): int|float => $m->value;

        $rounds = $this->pdo->query(<<<SQL
                SELECT rd.number, AVG(r.score) AS average,
                       CAST(julianday(rd.ended_on) - julianday(rd.started_on) AS INTEGER) AS days
                FROM rounds rd
                JOIN round_films rf ON rf.round_number = rd.number
                JOIN ratings r      ON r.film_slug    = rf.film_slug
                WHERE rd.ended_on IS NOT NULL
                GROUP BY rd.number
            SQL)->fetchAll();
        $roundAverages = array_map(static fn (array $r) => new RoundFigure((int) $r['number'], round((float) $r['average'], 1)), $rounds);
        $roundLengths = array_map(
            static fn (array $r) => new RoundFigure((int) $r['number'], (int) $r['days']),
            array_filter($rounds, static fn (array $r): bool => $r['days'] !== null),
        );
        $roundValue = static fn (RoundFigure $r): int|float => $r->value;
        $comparable = count($roundAverages) >= 2;

        $films = $this->pdo->query(<<<SQL
                SELECT f.slug, f.title,
                       SUM(r.score = 10) AS tens, SUM(r.score = 1) AS ones,
                       MIN(r.score) AS lowest, MAX(r.score) AS highest
                FROM ratings r
                JOIN films f ON f.slug = r.film_slug
                GROUP BY f.slug
            SQL)->fetchAll();
        $tens = array_map(static fn (array $f) => new FilmFigure($f['slug'], $f['title'], (int) $f['tens']), $films);
        $ones = array_map(static fn (array $f) => new FilmFigure($f['slug'], $f['title'], (int) $f['ones']), $films);
        $filmValue = static fn (FilmFigure $f): int|float => $f->value;
        $scored = static fn (FilmFigure $f): bool => $f->value > 0;

        $leastWatched = array_map(
            static fn (array $r) => new FilmFigure($r['slug'], $r['title'], (int) $r['votes']),
            $this->pdo->query(<<<SQL
                    SELECT f.slug, f.title, COUNT(r.score) AS votes
                    FROM round_films rf
                    JOIN rounds rd      ON rd.number   = rf.round_number
                    JOIN films f        ON f.slug      = rf.film_slug
                    LEFT JOIN ratings r ON r.film_slug = rf.film_slug
                    WHERE rd.ended_on IS NOT NULL
                    GROUP BY rf.round_number, rf.film_slug
                SQL)->fetchAll(),
        );

        $pickers = array_map(
            static fn (array $r) => new MemberFigure($r['username'], $r['display_name'], round((float) $r['value'], 1)),
            $this->pdo->query(<<<SQL
                    SELECT m.username, m.display_name, AVG(p.votes) AS value
                    FROM (
                        SELECT rf.picked_by, COUNT(r.score) AS votes
                        FROM round_films rf
                        JOIN rounds rd      ON rd.number   = rf.round_number
                        LEFT JOIN ratings r ON r.film_slug = rf.film_slug
                        WHERE rd.ended_on IS NOT NULL
                        GROUP BY rf.round_number, rf.film_slug
                    ) p
                    JOIN members m ON m.username = p.picked_by
                    GROUP BY m.username
                    HAVING COUNT(*) >= {$this->minCuratorPicks}
                SQL)->fetchAll(),
        );
        $memberValue = static fn (MemberFigure $m): int|float => $m->value;

        $reviewers = array_map(
            static fn (array $r) => new MemberFigure($r['username'], $r['display_name'], (int) $r['reviews']),
            $this->pdo->query(<<<SQL
                    SELECT m.username, m.display_name, COUNT(*) AS reviews
                    FROM reviews rv
                    JOIN members m ON m.username = rv.member_username
                    GROUP BY m.username
                SQL)->fetchAll(),
        );

        return new ClubFacts(
            $this->ties($critics, $criticAverage, false),
            $this->ties($critics, $criticAverage, true),
            $comparable ? $this->ties($roundAverages, $roundValue, true) : [],
            $comparable ? $this->ties($roundAverages, $roundValue, false) : [],
            $this->ties($roundLengths, $roundValue, true),
            (int) array_sum(array_column($films, 'tens')),
            $this->ties(array_filter($tens, $scored), $filmValue, true),
            (int) array_sum(array_column($films, 'ones')),
            $this->ties(array_filter($ones, $scored), $filmValue, true),
            array_values(array_map(
                static fn (array $f) => new FilmName($f['slug'], $f['title']),
                array_filter($films, static fn (array $f): bool => (int) $f['lowest'] === 1 && (int) $f['highest'] === 10),
            )),
            $this->completionists(),
            $this->ties($leastWatched, $filmValue, false),
            $this->ties($pickers, $memberValue, true),
            $this->ties($reviewers, $memberValue, true),
            $this->allTimeHotTakes(),
        );
    }

    public function overview(?string $today = null): Overview
    {
        $t = $this->pdo->query(<<<SQL
                SELECT
                    (SELECT COUNT(*) FROM films)   AS films,
                    (SELECT COUNT(*) FROM ratings) AS ratings,
                    (SELECT COUNT(*) FROM members WHERE status = 'active') AS members,
                    (SELECT MAX(number) FROM rounds) AS current_round
            SQL)->fetch();

        $totals = new Totals(
            (int) $t['films'],
            (int) $t['ratings'],
            (int) $t['members'],
            $t['current_round'] !== null ? (int) $t['current_round'] : null,
        );

        $rated = $this->ratedFilms();
        $members = $this->membersWithStats();

        return new Overview(
            $totals,
            $this->topFilms($rated, static fn (RatedFilm $f) => $f->average, true),
            $this->topFilms($rated, static fn (RatedFilm $f) => $f->average, false),
            $this->topFilms($rated, static fn (RatedFilm $f) => $f->stdDev, true),
            $this->topFilms($rated, static fn (RatedFilm $f) => $f->stdDev, false),
            $this->mostActiveMembers($members),
            $this->bestCurators($members),
            $this->nowWatching($today ?? date('Y-m-d')),
        );
    }

    /**
     * @return MemberStats[]
     */
    public function membersWithStats(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT m.username, m.display_name, m.status, m.position,
                   COUNT(r.score) AS watched,
                   AVG(r.score)   AS average_given
                FROM members m
                LEFT JOIN ratings r ON r.member_username = m.username
                GROUP BY m.username
                ORDER BY m.position NULLS LAST, m.display_name
            SQL)->fetchAll();

        $curators = $this->curatorStats();

        return array_map(
            static fn (array $r) => new MemberStats(
                $r['username'],
                $r['display_name'],
                (int) $r['watched'],
                $r['average_given'] !== null ? round((float) $r['average_given'], 1) : null,
                MemberStatus::from($r['status']),
                $curators[$r['username']]['picks'] ?? 0,
                $curators[$r['username']]['average'] ?? null,
                $r['position'] !== null ? (int) $r['position'] : null,
            ),
            $rows,
        );
    }

    /**
     * @return array<string, ListedFilm[]>
     */
    public function missedByMember(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT m.username, f.slug, f.title, rf.round_number, rf.picked_by, rf.position
                FROM members m
                CROSS JOIN round_films rf
                JOIN films f ON f.slug = rf.film_slug
                WHERE m.status = 'active'
                  AND NOT EXISTS (
                    SELECT 1 FROM ratings r
                    WHERE r.film_slug = rf.film_slug
                      AND r.member_username = m.username
                  )
                ORDER BY m.username, rf.round_number DESC, rf.position
            SQL)->fetchAll();

        $missed = [];
        foreach ($rows as $row) {
            $missed[$row['username']][] = new ListedFilm(
                $row['slug'],
                $row['title'],
                null,
                0,
                (int) $row['round_number'],
                $row['picked_by'],
                (int) $row['position'],
                null,
            );
        }

        return $missed;
    }

    public function currentRound(): ?int
    {
        $max = $this->pdo->query('SELECT MAX(number) FROM rounds')->fetchColumn();

        return $max === false || $max === null ? null : (int) $max;
    }

    /**
     * @return array<string, ListedFilm[]>
     */
    public function picksByMember(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT rf.picked_by AS username, f.slug, f.title, rf.round_number, rf.position,
                       AVG(r.score) AS average, COUNT(r.score) AS votes
                FROM round_films rf
                JOIN films f        ON f.slug      = rf.film_slug
                LEFT JOIN ratings r ON r.film_slug = f.slug
                WHERE rf.picked_by IS NOT NULL
                GROUP BY rf.round_number, f.slug
                ORDER BY rf.picked_by, rf.round_number, rf.position
            SQL)->fetchAll();

        $picks = [];
        foreach ($rows as $row) {
            $picks[$row['username']][] = new ListedFilm(
                $row['slug'],
                $row['title'],
                $row['average'] !== null ? round((float) $row['average'], 1) : null,
                (int) $row['votes'],
                (int) $row['round_number'],
                $row['username'],
                (int) $row['position'],
                null,
            );
        }

        return $picks;
    }

    /**
     * @return ListedFilm[]
     */
    public function films(bool $withRatings = false): array
    {
        $filmRows = $this->pdo->query(<<<SQL
                SELECT f.slug, f.title, rf.round_number, rf.picked_by, rf.position, rf.picked_on,
                       AVG(r.score) AS average, COUNT(r.score) AS votes
                FROM films f
                LEFT JOIN round_films rf ON rf.film_slug = f.slug
                LEFT JOIN ratings r      ON r.film_slug  = f.slug
                GROUP BY f.slug
                ORDER BY rf.round_number, rf.position
            SQL)->fetchAll();

        $ratingsBySlug = $withRatings ? $this->allRatingsGrouped() : [];

        return array_map(
            fn (array $f): ListedFilm => $this->toListedFilm($f, $withRatings ? ($ratingsBySlug[$f['slug']] ?? []) : null),
            $filmRows,
        );
    }

    /**
     * @return ListedFilm[]
     */
    public function filmsPickedBetween(string $from, string $to): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT f.slug, f.title, rf.round_number, rf.picked_by, rf.position, rf.picked_on,
                       AVG(r.score) AS average, COUNT(r.score) AS votes
                FROM round_films rf
                JOIN films f        ON f.slug = rf.film_slug
                LEFT JOIN ratings r ON r.film_slug = f.slug
                WHERE rf.picked_on BETWEEN :from AND :to
                GROUP BY f.slug
                ORDER BY rf.picked_on
            SQL, ['from' => $from, 'to' => $to]);

        return array_map(fn (array $f): ListedFilm => $this->toListedFilm($f), $rows);
    }

    /**
     * @return RoundView[]
     */
    public function rounds(): array
    {
        $roundRows = $this->pdo->query(
            'SELECT number, started_on, ended_on FROM rounds ORDER BY number',
        )->fetchAll();

        $averageRows = $this->pdo->query(<<<SQL
                SELECT rf.round_number, AVG(r.score) AS average
                FROM round_films rf
                JOIN ratings r ON r.film_slug = rf.film_slug
                GROUP BY rf.round_number
            SQL)->fetchAll();

        $roundAverage = [];
        foreach ($averageRows as $row) {
            $roundAverage[(int) $row['round_number']] = round((float) $row['average'], 1);
        }

        $rounds = [];
        foreach ($roundRows as $r) {
            $number = (int) $r['number'];
            ['films' => $films, 'qualified' => $qualified] = $this->filmsInRound($number);

            $rounds[] = new RoundView(
                $number,
                $r['started_on'],
                $r['ended_on'],
                $roundAverage[$number] ?? null,
                $this->pickFilm($qualified, static fn (RatedFilm $a, RatedFilm $b) => $b->average <=> $a->average),
                $this->pickFilm($qualified, static fn (RatedFilm $a, RatedFilm $b) => $a->average <=> $b->average),
                $films,
            );
        }

        return $rounds;
    }

    public function roundSummary(int $round): ?RoundSummary
    {
        ['films' => $films, 'qualified' => $qualified] = $this->filmsInRound($round);

        if ($films === []) {
            return null;
        }

        usort(
            $films,
            static fn (ListedFilm $a, ListedFilm $b): int => ($b->average ?? -1.0) <=> ($a->average ?? -1.0),
        );

        $meta = $this->fetchOne('SELECT started_on, ended_on FROM rounds WHERE number = :round', ['round' => $round]);

        $average = $this->fetchOne(<<<SQL
                SELECT AVG(r.score) AS average
                FROM round_films rf
                JOIN ratings r ON r.film_slug = rf.film_slug
                WHERE rf.round_number = :round
            SQL, ['round' => $round]);

        $activity = $this->roundActivity($round);
        $reviewed = array_filter($activity, static fn (MemberActivity $a) => $a->reviews > 0);

        return new RoundSummary(
            $round,
            $meta['started_on'] ?? null,
            $meta['ended_on'] ?? null,
            count($films),
            array_sum(array_map(static fn (MemberActivity $a) => $a->ratings, $activity)),
            array_sum(array_map(static fn (MemberActivity $a) => $a->reviews, $activity)),
            $average !== null && $average['average'] !== null ? round((float) $average['average'], 1) : null,
            $films,
            $this->topFilms($qualified, static fn (RatedFilm $f) => $f->average, true),
            $this->topFilms($qualified, static fn (RatedFilm $f) => $f->average, false),
            $this->topFilms($qualified, static fn (RatedFilm $f) => $f->stdDev, true),
            $this->topFilms($qualified, static fn (RatedFilm $f) => $f->stdDev, false),
            $activity,
            $this->topActivity($activity, static fn (MemberActivity $a) => (float) $a->ratings, true),
            $this->topActivity($reviewed, static fn (MemberActivity $a) => (float) $a->reviews, true),
            $this->topActivity($activity, static fn (MemberActivity $a) => $a->average ?? 0.0, true),
            $this->topActivity($activity, static fn (MemberActivity $a) => $a->average ?? 0.0, false),
            $this->roundBestPicks($round),
            $this->roundHotTakes($round),
        );
    }

    public function filmDetail(string $slug): ?FilmDetail
    {
        $header = $this->fetchOne(<<<SQL
                SELECT f.slug, f.title, f.letterboxd_rating, rf.round_number, rf.picked_by, rf.picked_on
                FROM films f
                LEFT JOIN round_films rf ON rf.film_slug = f.slug
                WHERE f.slug = :slug
                LIMIT 1
            SQL, ['slug' => $slug]);

        if ($header === null) {
            return null;
        }

        $ratingRows = $this->fetchAll(<<<SQL
                SELECT m.username, m.display_name, r.score
                FROM ratings r
                JOIN members m ON m.username = r.member_username
                WHERE r.film_slug = :slug
                ORDER BY r.score DESC, m.display_name
            SQL, ['slug' => $slug]);

        $scores = array_map(static fn (array $r) => (int) $r['score'], $ratingRows);
        $average = $scores === [] ? null : round(array_sum($scores) / count($scores), 1);
        $spread = $scores === [] ? null : max($scores) - min($scores);

        $ratings = array_map(
            static fn (array $r) => new MemberScore($r['username'], $r['display_name'], (int) $r['score']),
            $ratingRows,
        );

        $reviews = array_map(
            static fn (array $r) => new MemberReview(
                $r['username'],
                $r['display_name'],
                $r['score'] !== null ? (int) $r['score'] : null,
                $r['body'],
            ),
            $this->fetchAll(<<<SQL
                    SELECT m.username, m.display_name, rt.score, rv.body
                    FROM reviews rv
                    JOIN members m       ON m.username = rv.member_username
                    LEFT JOIN ratings rt ON rt.film_slug = rv.film_slug AND rt.member_username = rv.member_username
                    WHERE rv.film_slug = :slug
                    ORDER BY rt.score IS NULL, rt.score DESC, m.display_name
                SQL, ['slug' => $slug]),
        );

        $notWatched = array_map(
            static fn (array $r) => new MemberName($r['username'], $r['display_name']),
            $this->fetchAll(<<<SQL
                    SELECT username, display_name FROM members
                    WHERE status = 'active'
                      AND username NOT IN (SELECT member_username FROM ratings WHERE film_slug = :slug)
                    ORDER BY display_name
                SQL, ['slug' => $slug]),
        );

        return new FilmDetail(
            $header['slug'],
            $header['title'],
            $header['round_number'] !== null ? (int) $header['round_number'] : null,
            $header['picked_by'],
            $header['picked_on'],
            $average,
            $spread,
            $header['letterboxd_rating'] !== null ? round((float) $header['letterboxd_rating'] * 2, 1) : null,
            $ratings,
            $reviews,
            $notWatched,
        );
    }

    public function latestRatedFilm(): ?FilmDetail
    {
        $latest = null;
        foreach ($this->films() as $film) {
            if ($film->votes < $this->quorum || $film->pickedOn === null) {
                continue;
            }

            if ($latest === null || $film->pickedOn > $latest->pickedOn) {
                $latest = $film;
            }
        }

        return $latest === null ? null : $this->filmDetail($latest->slug);
    }

    public function pickerSpotlight(string $from, string $to): ?MemberSpotlight
    {
        $latest = $this->fetchOne(<<<SQL
                SELECT rf.round_number, rf.film_slug, rf.picked_on, m.username, m.display_name, m.telegram_user_id
                FROM round_films rf
                LEFT JOIN members m ON m.username = rf.picked_by
                ORDER BY rf.picked_on DESC, rf.round_number DESC, rf.position DESC
                LIMIT 1
            SQL, []);

        if ($latest === null || $latest['username'] === null || $latest['picked_on'] < $from || $latest['picked_on'] > $to) {
            return null;
        }

        $username = $latest['username'];
        $pick = null;
        $earlier = [];
        foreach ($this->picksOf($username) as $film) {
            if ($film->round === (int) $latest['round_number'] && $film->slug === $latest['film_slug']) {
                $pick = $film;
            } else {
                $earlier[] = $film;
            }
        }

        if ($pick === null) {
            return null;
        }

        $qualified = array_values(array_filter($earlier, fn (ListedFilm $f): bool => $f->votes >= $this->quorum));
        $best = $this->extremePicks($qualified, true);
        $worst = $this->extremePicks($qualified, false);

        $rated = $this->ratingsOf($username);
        $scores = array_map(static fn (array $r): int => $r['film']->score, $rated);

        $matches = $this->tasteMatches()[$username] ?? [];
        $agreement = static fn (TasteMatch $m): int => $m->agreement;
        $closest = $this->ties($matches, $agreement, true);
        $farthest = $this->ties($matches, $agreement, false);

        $leanings = [];
        foreach ($rated as $r) {
            if ($r['others'] !== null) {
                $leanings[] = $r['film']->score - $r['others'];
            }
        }

        return new MemberSpotlight(
            $username,
            $latest['display_name'],
            $latest['telegram_user_id'] !== null ? (int) $latest['telegram_user_id'] : null,
            $pick,
            array_last($earlier),
            $this->favoritesOf($rated),
            $best,
            $worst === $best ? [] : $worst,
            $this->curatorStats()[$username]['average'] ?? null,
            $this->clubPicksAverage(),
            count($scores),
            $scores === [] ? null : round(array_sum($scores) / count($scores), 1),
            $leanings === [] ? null : round(array_sum($leanings) / count($leanings), 1),
            $this->hotTakesOf($rated),
            $closest,
            $farthest === $closest ? [] : $farthest,
        );
    }

    /**
     * For every two active members, the share of the films both rated on which they agreed:
     * each scored it above their own average, or each below. Generous and strict raters
     * still agree when they liked the same film. Each match also names the shared film they
     * scored most alike, the higher pair winning a tie, and the one they scored furthest apart.
     *
     * Only films picked in $year count when one is given.
     *
     * @return array<string, TasteMatch[]>
     */
    public function tasteMatches(?int $year = null): array
    {
        $inYear = $year === null ? '' : 'AND r.film_slug IN (SELECT film_slug FROM round_films WHERE substr(picked_on, 1, 4) = :year)';
        $rows = $this->fetchAll(<<<SQL
                SELECT m.username, m.display_name, r.film_slug, f.title, r.score
                FROM members m
                JOIN ratings r ON r.member_username = m.username
                JOIN films f   ON f.slug = r.film_slug
                WHERE m.status = 'active' {$inYear}
                ORDER BY m.position NULLS LAST, m.display_name, f.title
            SQL, $year === null ? [] : ['year' => (string) $year]);

        $names = [];
        $titles = [];
        $scores = [];
        foreach ($rows as $r) {
            $names[$r['username']] = $r['display_name'];
            $titles[$r['film_slug']] = $r['title'];
            $scores[$r['username']][$r['film_slug']] = (int) $r['score'];
        }

        $averages = array_map(static fn (array $s): float => array_sum($s) / count($s), $scores);

        $matches = [];
        foreach ($scores as $member => $mine) {
            $matches[$member] = [];
            foreach ($scores as $other => $theirs) {
                $shared = array_intersect_key($mine, $theirs);
                if ($member === $other || count($shared) < max(1, $this->minSharedFilms)) {
                    continue;
                }

                $agreed = 0;
                $films = [];
                foreach ($shared as $slug => $score) {
                    if (($score - $averages[$member]) * ($theirs[$slug] - $averages[$other]) > 0) {
                        ++$agreed;
                    }
                    $films[] = new SharedFilm((string) $slug, $titles[$slug], $score, $theirs[$slug]);
                }

                $gap = static fn (SharedFilm $f): int => abs($f->mine - $f->theirs);
                usort($films, static fn (SharedFilm $a, SharedFilm $b): int => [$gap($a), $b->mine + $b->theirs] <=> [$gap($b), $a->mine + $a->theirs]);
                $together = $films[0];
                usort($films, static fn (SharedFilm $a, SharedFilm $b): int => $gap($b) <=> $gap($a));

                $matches[$member][] = new TasteMatch($other, $names[$other], (int) round($agreed / count($shared) * 100), count($shared), $together, $films[0]);
            }
            usort($matches[$member], static fn (TasteMatch $a, TasteMatch $b): int => $b->agreement <=> $a->agreement);
        }

        return $matches;
    }

    /**
     * Nothing is being watched once the newest pick's round has ended, from the day after its
     * ended_on, or once two weeks have passed since the pick: no film runs longer than that.
     */
    private function nowWatching(string $today): ?FilmDetail
    {
        $latest = $this->fetchOne(<<<SQL
                SELECT rf.film_slug, rf.picked_on, rd.ended_on
                FROM round_films rf
                JOIN rounds rd ON rd.number = rf.round_number
                ORDER BY rf.picked_on DESC, rf.round_number DESC, rf.position DESC
                LIMIT 1
            SQL, []);

        if ($latest === null) {
            return null;
        }

        $ended = $latest['ended_on'] !== null && $latest['ended_on'] < $today;
        $expired = new \DateTimeImmutable($latest['picked_on'])->modify('+14 days')->format('Y-m-d') <= $today;
        if ($ended || $expired) {
            return null;
        }

        return $this->filmDetail($latest['film_slug']);
    }

    /**
     * Active members who rated every film of every finished round.
     *
     * @return MemberName[]
     */
    private function completionists(): array
    {
        return array_map(
            static fn (array $r) => new MemberName($r['username'], $r['display_name']),
            $this->pdo->query(<<<SQL
                    WITH finished AS (
                        SELECT rf.film_slug
                        FROM round_films rf
                        JOIN rounds rd ON rd.number = rf.round_number
                        WHERE rd.ended_on IS NOT NULL
                    )
                    SELECT m.username, m.display_name
                    FROM members m
                    WHERE m.status = 'active'
                      AND EXISTS (SELECT 1 FROM finished)
                      AND NOT EXISTS (
                        SELECT 1 FROM finished fi
                        WHERE NOT EXISTS (
                            SELECT 1 FROM ratings r
                            WHERE r.film_slug = fi.film_slug AND r.member_username = m.username
                        )
                      )
                    ORDER BY m.display_name
                SQL)->fetchAll(),
        );
    }

    /**
     * @return HotTake[]
     */
    private function allTimeHotTakes(): array
    {
        $takes = array_map(
            static fn (array $r) => new HotTake(
                $r['display_name'],
                $r['title'],
                (int) $r['score'],
                round((float) $r['film_average'], 1),
            ),
            $this->pdo->query(<<<SQL
                    SELECT m.display_name, f.title, r.score, a.average AS film_average
                    FROM ratings r
                    JOIN films f   ON f.slug     = r.film_slug
                    JOIN members m ON m.username = r.member_username
                    JOIN (
                        SELECT film_slug, AVG(score) AS average, COUNT(*) AS votes
                        FROM ratings
                        GROUP BY film_slug
                    ) a ON a.film_slug = r.film_slug
                    WHERE a.votes >= {$this->quorum}
                    ORDER BY m.display_name
                SQL)->fetchAll(),
        );

        $deviation = static fn (HotTake $t): float => abs($t->score - $t->filmAverage);
        $takes = $this->ties($takes, $deviation, true);

        return $takes !== [] && $deviation($takes[0]) > 0.0 ? $takes : [];
    }

    /**
     * Every item that shares the highest (or lowest) value.
     *
     * @template T
     *
     * @param T[]                      $items
     * @param callable(T): (int|float) $metric
     *
     * @return list<T>
     */
    private function ties(array $items, callable $metric, bool $highest): array
    {
        if ($items === []) {
            return [];
        }

        $values = array_map($metric, $items);
        $target = $highest ? max($values) : min($values);

        return array_values(array_filter($items, static fn ($item): bool => $metric($item) === $target));
    }

    private function clubPicksAverage(): ?float
    {
        $average = $this->pdo->query(<<<SQL
                SELECT AVG(film_average) FROM (
                    SELECT AVG(r.score) AS film_average
                    FROM round_films rf
                    JOIN ratings r ON r.film_slug = rf.film_slug
                    WHERE rf.picked_by IS NOT NULL
                    GROUP BY rf.round_number, rf.film_slug
                    HAVING COUNT(r.score) >= {$this->quorum}
                )
            SQL)->fetchColumn();

        return $average !== false && $average !== null ? round((float) $average, 1) : null;
    }

    /**
     * @return ListedFilm[]
     */
    private function picksOf(string $username): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT f.slug, f.title, rf.round_number, rf.picked_by, rf.position, rf.picked_on,
                       AVG(r.score) AS average, COUNT(r.score) AS votes
                FROM round_films rf
                JOIN films f        ON f.slug      = rf.film_slug
                LEFT JOIN ratings r ON r.film_slug = f.slug
                WHERE rf.picked_by = :username
                GROUP BY rf.round_number, f.slug
                ORDER BY rf.picked_on, rf.round_number, rf.position
            SQL, ['username' => $username]);

        return array_map(fn (array $f): ListedFilm => $this->toListedFilm($f), $rows);
    }

    /**
     * @param ListedFilm[] $picks
     *
     * @return ListedFilm[]
     */
    private function extremePicks(array $picks, bool $highest): array
    {
        if ($picks === []) {
            return [];
        }

        $averages = array_map(static fn (ListedFilm $f): float => (float) $f->average, $picks);
        $target = $highest ? max($averages) : min($averages);

        return array_values(array_filter($picks, static fn (ListedFilm $f): bool => (float) $f->average === $target));
    }

    /**
     * @return list<array{film: ScoredFilm, votes: int, others: ?float}>
     */
    private function ratingsOf(string $username): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT f.slug, f.title, r.score,
                       (SELECT AVG(o.score) FROM ratings o WHERE o.film_slug = r.film_slug) AS average,
                       (SELECT COUNT(*) FROM ratings o WHERE o.film_slug = r.film_slug) AS votes,
                       (SELECT AVG(o.score) FROM ratings o
                        WHERE o.film_slug = r.film_slug AND o.member_username <> r.member_username) AS others
                FROM ratings r
                JOIN films f ON f.slug = r.film_slug
                WHERE r.member_username = :username
                ORDER BY f.title
            SQL, ['username' => $username]);

        return array_map(
            static fn (array $r): array => [
                'film' => new ScoredFilm($r['slug'], $r['title'], (int) $r['score'], round((float) $r['average'], 1)),
                'votes' => (int) $r['votes'],
                'others' => $r['others'] !== null ? (float) $r['others'] : null,
            ],
            $rows,
        );
    }

    /**
     * @param list<array{film: ScoredFilm, votes: int, others: ?float}> $rated
     *
     * @return ScoredFilm[]
     */
    private function favoritesOf(array $rated): array
    {
        if ($rated === []) {
            return [];
        }

        $films = array_column($rated, 'film');
        $top = max(array_map(static fn (ScoredFilm $f): int => $f->score, $films));
        $favorites = array_values(array_filter($films, static fn (ScoredFilm $f): bool => $f->score === $top));

        usort($favorites, static fn (ScoredFilm $a, ScoredFilm $b): int => $a->average <=> $b->average ?: strcmp($a->title, $b->title));

        return $favorites;
    }

    /**
     * @param list<array{film: ScoredFilm, votes: int, others: ?float}> $rated
     *
     * @return ScoredFilm[]
     */
    private function hotTakesOf(array $rated): array
    {
        $films = array_column(array_filter($rated, fn (array $r): bool => $r['votes'] >= $this->quorum), 'film');
        if ($films === []) {
            return [];
        }

        $deviation = static fn (ScoredFilm $f): float => abs($f->score - $f->average);
        $target = max(array_map($deviation, $films));

        if ($target <= 0.0) {
            return [];
        }

        return array_values(array_filter($films, static fn (ScoredFilm $f): bool => $deviation($f) === $target));
    }

    /**
     * @param array<string,mixed> $f
     * @param MemberScore[]|null  $ratings
     */
    private function toListedFilm(array $f, ?array $ratings = null): ListedFilm
    {
        return new ListedFilm(
            $f['slug'],
            $f['title'],
            $f['average'] !== null ? round((float) $f['average'], 1) : null,
            (int) $f['votes'],
            $f['round_number'] !== null ? (int) $f['round_number'] : null,
            $f['picked_by'],
            $f['position'] !== null ? (int) $f['position'] : null,
            $f['picked_on'],
            $ratings,
        );
    }

    /**
     * @return RatedFilm[]
     */
    private function ratedFilms(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT f.slug, f.title, r.score
                FROM films f
                JOIN ratings r ON r.film_slug = f.slug
            SQL)->fetchAll();

        /** @var array<string, array{title: string, scores: list<int>}> $byFilm */
        $byFilm = [];
        foreach ($rows as $row) {
            $byFilm[$row['slug']]['title'] = $row['title'];
            $byFilm[$row['slug']]['scores'][] = (int) $row['score'];
        }

        $films = [];
        foreach ($byFilm as $slug => $film) {
            $scores = $film['scores'];

            if (count($scores) < $this->quorum) {
                continue;
            }

            $films[] = new RatedFilm(
                $slug,
                $film['title'],
                round(array_sum($scores) / count($scores), 1),
                count($scores),
                max($scores) - min($scores),
                $this->populationStdDev($scores),
            );
        }

        return $films;
    }

    /**
     * @return array{films: ListedFilm[], qualified: RatedFilm[]}
     */
    private function filmsInRound(int $round): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT rf.position, f.slug, f.title, rf.picked_by, rf.picked_on, r.score
                FROM round_films rf
                JOIN films f        ON f.slug      = rf.film_slug
                LEFT JOIN ratings r ON r.film_slug = f.slug
                WHERE rf.round_number = :round
                ORDER BY rf.position
            SQL, ['round' => $round]);

        /** @var array<string, array{title: string, pickedBy: ?string, pickedOn: ?string, position: int, scores: list<int>}> $byFilm */
        $byFilm = [];
        foreach ($rows as $row) {
            $slug = $row['slug'];

            $byFilm[$slug]['title'] = $row['title'];
            $byFilm[$slug]['pickedBy'] = $row['picked_by'];
            $byFilm[$slug]['pickedOn'] = $row['picked_on'];
            $byFilm[$slug]['position'] = (int) $row['position'];
            $byFilm[$slug]['scores'] ??= [];

            if ($row['score'] !== null) {
                $byFilm[$slug]['scores'][] = (int) $row['score'];
            }
        }

        $films = [];
        $qualified = [];
        foreach ($byFilm as $slug => $film) {
            $scores = $film['scores'];
            $average = $scores === [] ? null : round(array_sum($scores) / count($scores), 1);

            $films[] = new ListedFilm(
                $slug,
                $film['title'],
                $average,
                count($scores),
                $round,
                $film['pickedBy'],
                $film['position'],
                $film['pickedOn'],
                null,
            );

            if (count($scores) >= $this->quorum) {
                $qualified[] = new RatedFilm(
                    $slug,
                    $film['title'],
                    (float) $average,
                    count($scores),
                    max($scores) - min($scores),
                    $this->populationStdDev($scores),
                );
            }
        }

        return ['films' => $films, 'qualified' => $qualified];
    }

    /**
     * @param RatedFilm[]                         $films
     * @param callable(RatedFilm, RatedFilm): int $comparator
     */
    private function pickFilm(array $films, callable $comparator): ?RatedFilm
    {
        if ($films === []) {
            return null;
        }

        usort($films, $comparator);

        return $films[0];
    }

    /**
     * @param RatedFilm[]                $films
     * @param callable(RatedFilm): float $metric
     *
     * @return RatedFilm[]
     */
    private function topFilms(array $films, callable $metric, bool $highest): array
    {
        if ($films === []) {
            return [];
        }

        $values = array_map($metric, $films);
        $target = $highest ? max($values) : min($values);

        return array_values(array_filter($films, static fn (RatedFilm $f) => $metric($f) === $target));
    }

    /**
     * @param list<int> $scores
     */
    private function populationStdDev(array $scores): float
    {
        $n = count($scores);
        $mean = array_sum($scores) / $n;

        $variance = 0.0;
        foreach ($scores as $score) {
            $variance += ($score - $mean) ** 2;
        }
        $variance /= $n;

        return round(sqrt($variance), 2);
    }

    /**
     * @param MemberStats[] $members
     *
     * @return MemberStats[]
     */
    private function mostActiveMembers(array $members): array
    {
        $watched = array_filter($members, static fn (MemberStats $m) => $m->watched > 0);

        return $this->topMembers($watched, static fn (MemberStats $m) => (float) $m->watched);
    }

    /**
     * @param MemberStats[] $members
     *
     * @return MemberStats[]
     */
    private function bestCurators(array $members): array
    {
        $qualified = array_filter(
            $members,
            fn (MemberStats $m) => $m->picks >= $this->minCuratorPicks && $m->pickedAverage !== null,
        );

        return $this->topMembers($qualified, static fn (MemberStats $m) => (float) $m->pickedAverage);
    }

    /**
     * @param MemberStats[]                $members
     * @param callable(MemberStats): float $metric
     *
     * @return MemberStats[]
     */
    private function topMembers(array $members, callable $metric): array
    {
        if ($members === []) {
            return [];
        }

        $values = array_map($metric, $members);
        $target = max($values);

        return array_values(array_filter($members, static fn (MemberStats $m) => $metric($m) === $target));
    }

    /**
     * @return MemberActivity[]
     */
    private function roundActivity(int $round): array
    {
        $rows = $this->fetchAll(<<<SQL
                WITH picked AS (SELECT film_slug FROM round_films WHERE round_number = :round),
                     scored AS (SELECT member_username AS username, score FROM ratings
                                WHERE film_slug IN (SELECT film_slug FROM picked)),
                     written AS (SELECT member_username AS username FROM reviews
                                 WHERE film_slug IN (SELECT film_slug FROM picked)),
                     took_part AS (SELECT username FROM scored UNION SELECT username FROM written)
                SELECT m.username, m.display_name,
                       (SELECT COUNT(*) FROM scored s  WHERE s.username = p.username) AS ratings,
                       (SELECT COUNT(*) FROM written w WHERE w.username = p.username) AS reviews,
                       (SELECT AVG(s.score) FROM scored s WHERE s.username = p.username) AS average
                FROM took_part p
                JOIN members m ON m.username = p.username
                ORDER BY ratings DESC, reviews DESC, m.display_name
            SQL, ['round' => $round]);

        return array_map(
            static fn (array $r) => new MemberActivity(
                $r['username'],
                $r['display_name'],
                (int) $r['ratings'],
                (int) $r['reviews'],
                $r['average'] !== null ? round((float) $r['average'], 1) : null,
            ),
            $rows,
        );
    }

    /**
     * @param MemberActivity[]                $activity
     * @param callable(MemberActivity): float $metric
     *
     * @return MemberActivity[]
     */
    private function topActivity(array $activity, callable $metric, bool $highest): array
    {
        if ($activity === []) {
            return [];
        }

        $values = array_map($metric, $activity);
        $target = $highest ? max($values) : min($values);

        return array_values(array_filter($activity, static fn (MemberActivity $a) => $metric($a) === $target));
    }

    /**
     * @return RoundPick[]
     */
    private function roundBestPicks(int $round): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT m.display_name, f.title, AVG(r.score) AS film_average
                FROM round_films rf
                JOIN films f   ON f.slug     = rf.film_slug
                JOIN members m ON m.username = rf.picked_by
                JOIN ratings r ON r.film_slug = rf.film_slug
                WHERE rf.picked_by IS NOT NULL AND rf.round_number = :round
                GROUP BY rf.film_slug
                HAVING COUNT(r.score) >= {$this->quorum}
            SQL, ['round' => $round]);

        $picks = array_map(
            static fn (array $r) => new RoundPick(
                $r['display_name'],
                $r['title'],
                round((float) $r['film_average'], 1),
            ),
            $rows,
        );

        if ($picks === []) {
            return [];
        }

        $target = max(array_map(static fn (RoundPick $p) => $p->average, $picks));

        return array_values(array_filter($picks, static fn (RoundPick $p) => $p->average === $target));
    }

    /**
     * @return HotTake[]
     */
    private function roundHotTakes(int $round): array
    {
        $rows = $this->fetchAll(<<<SQL
                SELECT m.display_name, f.title, r.score, avgs.average AS film_average
                FROM ratings r
                JOIN round_films rf ON rf.film_slug = r.film_slug AND rf.round_number = :round
                JOIN films f        ON f.slug       = r.film_slug
                JOIN members m      ON m.username   = r.member_username
                JOIN (
                    SELECT r2.film_slug, AVG(r2.score) AS average, COUNT(r2.score) AS votes
                    FROM ratings r2
                    JOIN round_films rf2 ON rf2.film_slug = r2.film_slug AND rf2.round_number = :innerRound
                    GROUP BY r2.film_slug
                ) avgs ON avgs.film_slug = r.film_slug
                WHERE avgs.votes >= {$this->quorum}
                ORDER BY m.display_name
            SQL, ['round' => $round, 'innerRound' => $round]);

        $takes = array_map(
            static fn (array $r) => new HotTake(
                $r['display_name'],
                $r['title'],
                (int) $r['score'],
                round((float) $r['film_average'], 1),
            ),
            $rows,
        );

        if ($takes === []) {
            return [];
        }

        $deviation = static fn (HotTake $t): float => abs($t->score - $t->filmAverage);
        $target = max(array_map($deviation, $takes));

        if ($target <= 0.0) {
            return [];
        }

        return array_values(array_filter($takes, static fn (HotTake $t) => $deviation($t) === $target));
    }

    /**
     * @return array<string, array{picks: int, average: float}>
     */
    private function curatorStats(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT rf.picked_by, AVG(r.score) AS film_average
                FROM round_films rf
                JOIN ratings r ON r.film_slug = rf.film_slug
                WHERE rf.picked_by IS NOT NULL
                GROUP BY rf.round_number, rf.film_slug
                HAVING COUNT(r.score) >= {$this->quorum}
            SQL)->fetchAll();

        $byCurator = [];
        foreach ($rows as $row) {
            $byCurator[$row['picked_by']][] = (float) $row['film_average'];
        }

        $stats = [];
        foreach ($byCurator as $username => $averages) {
            $stats[$username] = [
                'picks' => count($averages),
                'average' => round(array_sum($averages) / count($averages), 1),
            ];
        }

        return $stats;
    }

    /**
     * @return array<string, MemberScore[]>
     */
    private function allRatingsGrouped(): array
    {
        $rows = $this->pdo->query(<<<SQL
                SELECT r.film_slug, m.username, m.display_name, r.score
                FROM ratings r
                JOIN members m ON m.username = r.member_username
                ORDER BY r.score DESC, m.display_name
            SQL)->fetchAll();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['film_slug']][] = new MemberScore(
                $row['username'],
                $row['display_name'],
                (int) $row['score'],
            );
        }

        return $grouped;
    }

    /**
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>|null
     */
    private function fetchOne(string $sql, array $params): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $params
     *
     * @return list<array<string,mixed>>
     */
    private function fetchAll(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }
}
