<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Console\SeedCommand;
use App\Domain\Film;
use App\Domain\FilmDetails;
use App\Domain\MemberStatus;
use App\Letterboxd\FilmPage;
use App\Letterboxd\Parser\ActivityParser;
use App\Letterboxd\Parser\FilmPageParser;
use App\Letterboxd\Parser\FriendsRatingsParser;
use App\Letterboxd\Parser\ListParser;
use App\Letterboxd\Posters;
use App\Seeding\NewFilms;
use App\Seeding\ScrapedRatings;
use App\Tests\Common\IntegrationTestCase;
use App\Tests\Letterboxd\Jpeg;
use App\Tests\Letterboxd\RecordingDownloader;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(SeedCommand::class)]
#[CoversClass(NewFilms::class)]
#[CoversClass(ScrapedRatings::class)]
#[CoversClass(FilmPage::class)]
final class SeedCommandTest extends IntegrationTestCase
{
    private string $htmlDir;
    private string $posterDir;
    private RecordingDownloader $downloader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->htmlDir = sys_get_temp_dir().'/lfs-html-'.bin2hex(random_bytes(4));
        $this->posterDir = sys_get_temp_dir().'/lfs-posters-'.bin2hex(random_bytes(4));
        mkdir($this->htmlDir.'/friends', 0o775, true);
        mkdir($this->htmlDir.'/friends_activity', 0o775, true);

        $this->downloader = new RecordingDownloader([
            '/film/drive-2011/' => (string) file_get_contents(LFS_ROOT.'/tests/Letterboxd/Fixtures/film_page.html'),
            'a.ltrbxd.com' => Jpeg::bytes(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->htmlDir);
        $this->removeTree($this->posterDir);
    }

    public function testAddsTheScrapedFilmWithItsPickerSlotAndPoster(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka');
        $this->givenRoundFilm(6, 'city-lights', 1, 'wollkey');
        $this->givenPoster('city-lights');
        $this->givenFriendsPage('drive-2011');

        $console = $this->console();

        self::assertSame(Command::SUCCESS, $console->execute(['html-dir' => $this->htmlDir]));

        self::assertSame('Drive', $this->films->find('drive-2011')?->title);
        self::assertSame([6, 2, 'lenka_penka', $this->thisMonday()], $this->slot('drive-2011'));
        self::assertFileExists($this->posterDir.'/drive-2011.jpg');
        self::assertFileExists($this->posterDir.'/backdrops/drive-2011.jpg');
    }

    public function testBackfillsTheBackdropOfAFilmThatHasItsPoster(): void
    {
        $this->givenMembers('wollkey');
        $this->givenRoundFilm(6, 'drive-2011', 1, 'wollkey');
        $this->givenPoster('drive-2011');

        $console = $this->console();
        $console->execute(['html-dir' => $this->htmlDir]);

        self::assertFileExists($this->posterDir.'/backdrops/drive-2011.jpg');
        self::assertStringContainsString('Posters and backdrops: 1 films.', $console->getDisplay());
    }

    public function testSavesTheDetailsOfANewFilm(): void
    {
        $this->givenMembers('wollkey');
        $this->givenFriendsPage('drive-2011');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([2011, 100, 3.91], $this->details('drive-2011'));
        self::assertSame([
            ['director', 'Nicolas Winding Refn'],
            ['genre', 'Thriller'],
            ['genre', 'Drama'],
            ['genre', 'Crime'],
            ['country', 'USA'],
        ], $this->tags('drive-2011'));
    }

    public function testBackfillsTheDetailsOfAFilmAlreadyInTheClub(): void
    {
        $this->givenMembers('wollkey');
        $this->givenRoundFilm(6, 'drive-2011', 1, 'wollkey');
        $this->givenPoster('drive-2011');
        $this->givenRoundFilm(6, 'city-lights', 2);
        $this->givenPoster('city-lights');

        $console = $this->console();
        $console->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([2011, 100, 3.91], $this->details('drive-2011'));
        self::assertSame([null, null, null], $this->details('city-lights'));
        self::assertStringContainsString('Details: 1 films.', $console->getDisplay());
        self::assertStringContainsString('No release year for city-lights.', $console->getDisplay());
    }

    public function testRereadsAFilmReadBeforeTheRatingCountWasKept(): void
    {
        $this->givenMembers('wollkey');
        $this->givenRoundFilm(6, 'drive-2011', 1, 'wollkey');
        $this->givenPoster('drive-2011');
        $this->films->saveDetails('drive-2011', new FilmDetails(2011, 100, 3.91));

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame(2080267, $this->pdo->query("SELECT letterboxd_ratings FROM films WHERE slug = 'drive-2011'")->fetchColumn());
    }

    public function testStartsANewRoundOnceEveryActiveMemberHasPicked(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka');
        $this->givenRoundFilm(6, 'city-lights', 1, 'wollkey');
        $this->givenRoundFilm(6, 'stalker', 2, 'lenka_penka');
        $this->givenPoster('city-lights');
        $this->givenPoster('stalker');
        $this->givenFriendsPage('drive-2011');

        $console = $this->console();
        $console->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([7, 1, 'wollkey', $this->thisMonday()], $this->slot('drive-2011'));
    }

    public function testPickerIsWhoeverHasNotPickedInThisRoundYet(): void
    {
        $this->givenMembers('lenka_penka', 'christallisme', 'wollkey', 'psy667');
        $this->givenRoundFilm(6, 'city-lights', 1, 'lenka_penka');
        $this->givenRoundFilm(6, 'stalker', 2, 'christallisme');
        $this->givenPoster('city-lights');
        $this->givenPoster('stalker');
        $this->givenFriendsPage('drive-2011');

        $console = $this->console();
        $console->execute(['html-dir' => $this->htmlDir]);

        self::assertSame('wollkey', $this->slot('drive-2011')[2]);
        self::assertStringContainsString('picked by wollkey', $console->getDisplay());
    }

    public function testTheQueueGoesOnFromTheLastPickerPastThoseWhoMissedTheirTurn(): void
    {
        $this->givenMembers('lenka_penka', 'al1vka', 'atomic_rage', 'vans_von_trier');
        $this->givenRoundFilm(7, 'jaws', 1, 'lenka_penka');
        $this->givenRoundFilm(7, 'naked-gun', 2, 'atomic_rage');
        $this->givenPoster('jaws');
        $this->givenPoster('naked-gun');
        $this->givenFriendsPage('drive-2011');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame('vans_von_trier', $this->slot('drive-2011')[2]);
    }

    public function testThoseWhoMissedTheirTurnPickAtTheEndOfTheRound(): void
    {
        $this->givenMembers('lenka_penka', 'al1vka', 'atomic_rage', 'vans_von_trier');
        $this->givenRoundFilm(7, 'jaws', 1, 'lenka_penka');
        $this->givenRoundFilm(7, 'naked-gun', 2, 'atomic_rage');
        $this->givenRoundFilm(7, 'persona', 3, 'vans_von_trier');
        $this->givenPoster('jaws');
        $this->givenPoster('naked-gun');
        $this->givenPoster('persona');
        $this->givenFriendsPage('drive-2011');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([7, 4, 'al1vka', $this->thisMonday()], $this->slot('drive-2011'));
    }

    public function testFormerMembersAreOutOfTheRotation(): void
    {
        $this->givenMember('justdanya', MemberStatus::Former, 1);
        $this->givenMembers('lenka_penka', 'christallisme');
        $this->givenRoundFilm(6, 'city-lights', 1, 'lenka_penka');
        $this->givenPoster('city-lights');
        $this->givenFriendsPage('drive-2011');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame('christallisme', $this->slot('drive-2011')[2]);
    }

    public function testClearingAPositionTakesAMemberOutOfTheRotationAndTheRoundSize(): void
    {
        $this->givenMembers('lenka_penka', 'christallisme');
        $this->givenMember('wollkey', position: null);
        $this->givenRoundFilm(6, 'city-lights', 1, 'lenka_penka');
        $this->givenRoundFilm(6, 'stalker', 2, 'christallisme');
        $this->givenPoster('city-lights');
        $this->givenPoster('stalker');
        $this->givenFriendsPage('drive-2011');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([7, 1, 'lenka_penka', $this->thisMonday()], $this->slot('drive-2011'));
    }

    public function testPlacesAFilmThatTheListPageAlreadyInsertedIntoFilms(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka');
        $this->givenRoundFilm(6, 'city-lights', 1, 'wollkey');
        $this->givenPoster('city-lights');
        $this->givenFriendsPage('drive-2011');
        $this->films->save(new Film('drive-2011', 'Drive'));

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([6, 2, 'lenka_penka', $this->thisMonday()], $this->slot('drive-2011'));
    }

    public function testImportsRatingsFromFriendsAndActivity(): void
    {
        $this->givenMembers('atomic_rage', 'vika');
        $this->givenKnownFilm('citizen-kane');
        $this->givenKnownFilm('drive-2011');
        $this->givenFixture('friends/citizen-kane.html', 'friends_film.html');
        $this->givenFixture('friends_activity/vika.html', 'activity_pagination.html');

        self::assertSame(Command::SUCCESS, $this->console()->execute(['html-dir' => $this->htmlDir]));

        self::assertSame(7, $this->ratings->findScore('citizen-kane', 'atomic_rage'));
        self::assertSame(6, $this->ratings->findScore('drive-2011', 'vika'));
    }

    public function testPicksUpAChangedRatingOnAnOldFilm(): void
    {
        $this->givenMembers('atomic_rage');
        $this->givenKnownFilm('citizen-kane');
        $this->ratings->setRating('citizen-kane', 'atomic_rage', 3);
        $this->givenFixture('friends/citizen-kane.html', 'friends_film.html');

        $console = $this->console();
        $console->execute(['html-dir' => $this->htmlDir]);

        self::assertSame(7, $this->ratings->findScore('citizen-kane', 'atomic_rage'));
        self::assertStringContainsString('0 new, 1 changed', $console->getDisplay());
    }

    public function testRerunChangesNothing(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka', 'atomic_rage');
        $this->givenRoundFilm(6, 'city-lights', 1);
        $this->givenPoster('city-lights');
        $this->givenFriendsPage('drive-2011');
        $this->givenFixture('friends/citizen-kane.html', 'friends_film.html');
        $this->givenKnownFilm('citizen-kane');

        $first = $this->console();
        $first->execute(['html-dir' => $this->htmlDir]);

        $before = $this->dump();

        $second = $this->console();
        self::assertSame(Command::SUCCESS, $second->execute(['html-dir' => $this->htmlDir]));

        self::assertSame($before, $this->dump());
        self::assertStringContainsString('Ratings: nothing changed.', $second->getDisplay());
    }

    public function testRunsWithoutAListPage(): void
    {
        self::assertFileDoesNotExist($this->htmlDir.'/list.html');

        $this->givenMembers('wollkey', 'lenka_penka');
        $this->givenRoundFilm(6, 'city-lights', 1);
        $this->givenPoster('city-lights');
        $this->givenFriendsPage('drive-2011');

        $console = $this->console();

        self::assertSame(Command::SUCCESS, $console->execute(['html-dir' => $this->htmlDir]));
        self::assertNotNull($this->films->find('drive-2011'));
    }

    public function testKeepsAnExistingPickerPickDateAndReview(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka', 'atomic_rage');
        $this->givenRoundFilm(6, 'drive-2011', 2, 'wollkey', '2024-01-01');
        $this->givenPoster('drive-2011');
        $this->givenFriendsPage('drive-2011');
        $this->givenKnownFilm('citizen-kane');
        $this->givenFixture('friends/citizen-kane.html', 'friends_film.html');
        $this->givenReview('drive-2011', 'wollkey', 'kept');

        $this->console()->execute(['html-dir' => $this->htmlDir]);

        self::assertSame([6, 2, 'wollkey', '2024-01-01'], $this->slot('drive-2011'));
        self::assertSame('kept', $this->reviews->find('drive-2011', 'wollkey')?->body);
    }

    public function testSkipsRatersWhoAreNotClubMembers(): void
    {
        $this->givenMembers('atomic_rage');
        $this->givenKnownFilm('citizen-kane');
        $this->givenFixture('friends/citizen-kane.html', 'friends_film.html');

        $console = $this->console();
        self::assertSame(Command::SUCCESS, $console->execute(['html-dir' => $this->htmlDir]));

        self::assertSame(7, $this->ratings->findScore('citizen-kane', 'atomic_rage'));
        self::assertCount(1, $this->ratings->scores());
        self::assertStringContainsString('not a club member', $console->getDisplay());
    }

    public function testAFilmAddedMidweekIsDatedTheMondayItWasPickedOn(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka');

        $newFilms = new NewFilms(new FilmPage($this->downloader, new FilmPageParser()), $this->films, $this->members, $this->rounds);
        $newFilms->add('drive-2011', '2026-12-24');

        self::assertSame('2026-12-21', $this->slot('drive-2011')[3]);
    }

    private function thisMonday(): string
    {
        return new \DateTimeImmutable('monday this week')->format('Y-m-d');
    }

    private function givenKnownFilm(string $slug): void
    {
        $this->films->save(new Film($slug, ucfirst($slug)));
        $this->givenPoster($slug);
    }

    private function givenRoundFilm(
        int $round,
        string $slug,
        int $position,
        ?string $pickedBy = null,
        string $pickedOn = '2026-08-23',
    ): void {
        $this->films->save(new Film($slug, ucfirst($slug)));
        $this->givenRound($round);
        $this->rounds->addFilm($round, $slug, $pickedBy, $position, $pickedOn);
    }

    private function givenFriendsPage(string $slug): void
    {
        file_put_contents("{$this->htmlDir}/friends/{$slug}.html", '<html></html>');
    }

    private function givenFixture(string $target, string $fixture): void
    {
        copy(LFS_ROOT."/tests/Letterboxd/Fixtures/{$fixture}", "{$this->htmlDir}/{$target}");
    }

    private function givenPoster(string $slug): void
    {
        if (!is_dir($this->posterDir)) {
            mkdir($this->posterDir, 0o775, true);
        }
        file_put_contents("{$this->posterDir}/{$slug}.jpg", Jpeg::bytes());
    }

    /**
     * @return array{int, int, ?string, string}
     */
    private function slot(string $slug): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT round_number, position, picked_by, picked_on FROM round_films WHERE film_slug = :slug',
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();

        return [(int) $row['round_number'], (int) $row['position'], $row['picked_by'], $row['picked_on']];
    }

    /**
     * @return array{?int, ?int, ?float}
     */
    private function details(string $slug): array
    {
        $stmt = $this->pdo->prepare('SELECT release_year, runtime, letterboxd_rating FROM films WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();

        return [
            $row['release_year'] !== null ? (int) $row['release_year'] : null,
            $row['runtime'] !== null ? (int) $row['runtime'] : null,
            $row['letterboxd_rating'] !== null ? (float) $row['letterboxd_rating'] : null,
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    private function tags(string $slug): array
    {
        $stmt = $this->pdo->prepare('SELECT kind, name FROM film_tags WHERE film_slug = :slug ORDER BY rowid');
        $stmt->execute(['slug' => $slug]);

        return array_map(static fn (array $r): array => [(string) $r['kind'], (string) $r['name']], $stmt->fetchAll());
    }

    private function dump(): string
    {
        $tables = ['films', 'round_films', 'ratings'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $this->pdo->query("SELECT * FROM {$table}")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return (string) json_encode($rows);
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $path) {
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }

    private function console(): CommandTester
    {
        $filmPage = new FilmPage($this->downloader, new FilmPageParser());
        $posters = new Posters($this->downloader, $this->posterDir);

        $application = new Application();
        $application->addCommand(new SeedCommand(
            new ListParser(),
            new NewFilms($filmPage, $this->films, $this->members, $this->rounds),
            new ScrapedRatings(
                new ListParser(),
                new FriendsRatingsParser(),
                new ActivityParser(),
                $this->films,
                $this->members,
                $this->ratings,
            ),
            $filmPage,
            $posters,
            $this->films,
        ));

        return new CommandTester($application->find('seed'));
    }
}
