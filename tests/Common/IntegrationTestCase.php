<?php

declare(strict_types=1);

namespace App\Tests\Common;

use App\Domain\Film;
use App\Domain\Member;
use App\Domain\MemberStatus;
use App\Domain\Review;
use App\Domain\Round;
use App\Persistence\Connection;
use App\Persistence\FilmRepository;
use App\Persistence\MemberRepository;
use App\Persistence\Migrator;
use App\Persistence\RatingRepository;
use App\Persistence\ReviewRepository;
use App\Persistence\RoundRepository;
use App\Statistics\Statistics;
use App\Statistics\TasteMatch;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    protected \PDO $pdo;
    protected MemberRepository $members;
    protected FilmRepository $films;
    protected RoundRepository $rounds;
    protected RatingRepository $ratings;
    protected ReviewRepository $reviews;

    protected function setUp(): void
    {
        $this->pdo = Connection::open(':memory:');
        new Migrator($this->pdo, LFS_ROOT.'/migrations')->migrate();

        $this->members = new MemberRepository($this->pdo);
        $this->films = new FilmRepository($this->pdo);
        $this->rounds = new RoundRepository($this->pdo);
        $this->ratings = new RatingRepository($this->pdo);
        $this->reviews = new ReviewRepository($this->pdo);
    }

    protected function statistics(int $quorum = 5): Statistics
    {
        return new Statistics($this->pdo, $quorum);
    }

    protected function givenMembers(string ...$usernames): void
    {
        foreach ($usernames as $i => $username) {
            $this->givenMember($username, position: $i + 1);
        }
    }

    protected function givenMember(
        string $username,
        MemberStatus $status = MemberStatus::Active,
        ?int $position = null,
        ?string $displayName = null,
    ): void {
        $this->members->save(new Member($username, $displayName ?? ucfirst($username), $status, $position));
    }

    protected function givenRound(int $number, ?string $startedOn = null, ?string $endedOn = null): void
    {
        $this->rounds->save(new Round($number, $startedOn, $endedOn));
    }

    /**
     * @param array<string,int> $scores
     */
    protected function givenFilmRatedBy(string $slug, array $scores): void
    {
        $this->films->save(new Film($slug, ucfirst($slug)));

        foreach ($scores as $username => $score) {
            $this->ratings->setRating($slug, $username, $score);
        }
    }

    protected function givenReview(string $slug, string $username, string $body = 'Отзыв'): void
    {
        $this->reviews->save(new Review($slug, $username, $body));
    }

    /**
     * @param TasteMatch[] $matches
     *
     * @return list<array{string, int, int}>
     */
    protected function agreements(array $matches): array
    {
        return array_map(static fn (TasteMatch $m): array => [$m->username, $m->agreement, $m->shared], $matches);
    }
}
