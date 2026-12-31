<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Console\AssignPickersCommand;
use App\Domain\Film;
use App\Tests\Common\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(AssignPickersCommand::class)]
final class AssignPickersCommandTest extends IntegrationTestCase
{
    public function testAssignsAndMarksExternalSoNeitherIsAskedAgain(): void
    {
        $this->givenMembers('wollkey', 'lenka_penka');
        $this->givenRound(1);
        $this->givenRoundFilm('external', 1);
        $this->givenRoundFilm('new', 2);

        $console = $this->console();
        $console->setInputs(['— mark as external (never ask again)', 'Wollkey (@wollkey)']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame([], $this->rounds->filmsWithoutPicker());
        self::assertNull($this->pickedBy('external'));
        self::assertSame('wollkey', $this->pickedBy('new'));
    }

    public function testSkipForNowLeavesTheFilmInTheWorklist(): void
    {
        $this->givenMembers('wollkey');
        $this->givenRound(1);
        $this->givenRoundFilm('later', 1);

        $console = $this->console();
        $console->setInputs(['— skip for now (decide later)']);

        self::assertSame(Command::SUCCESS, $console->execute([]));

        $remaining = $this->rounds->filmsWithoutPicker();
        self::assertCount(1, $remaining);
        self::assertSame('later', $remaining[0]['slug']);
    }

    public function testCorrectsThePickerOfTheNewestFilmOnceEveryFilmHasOne(): void
    {
        $this->givenMembers('al1vka', 'atomic_rage', 'wollkey');
        $this->givenRound(1);
        $this->givenRoundFilm('paper-moon', 1, 'wollkey');
        $this->givenRoundFilm('naked-gun', 2, 'al1vka');

        $console = $this->console();
        $console->setInputs(['Atomic_rage (@atomic_rage)']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame('atomic_rage', $this->pickedBy('naked-gun'));
        self::assertSame('wollkey', $this->pickedBy('paper-moon'));
    }

    public function testEnterKeepsThePickerOfTheNewestFilm(): void
    {
        $this->givenMembers('al1vka', 'atomic_rage');
        $this->givenRound(1);
        $this->givenRoundFilm('naked-gun', 1, 'atomic_rage');

        $console = $this->console();
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame('atomic_rage', $this->pickedBy('naked-gun'));
    }

    private function givenRoundFilm(string $slug, int $position, ?string $pickedBy = null): void
    {
        $this->films->save(new Film($slug, ucfirst($slug)));
        $this->rounds->addFilm(1, $slug, $pickedBy, $position, '2025-01-06');
    }

    private function pickedBy(string $slug): ?string
    {
        $stmt = $this->pdo->prepare('SELECT picked_by FROM round_films WHERE film_slug = :slug');
        $stmt->execute(['slug' => $slug]);

        return $stmt->fetchColumn() ?: null;
    }

    private function console(): CommandTester
    {
        $application = new Application();
        $application->addCommand(new AssignPickersCommand($this->members, $this->rounds));

        return new CommandTester($application->find('rounds:pick'));
    }
}
