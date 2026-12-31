<?php

declare(strict_types=1);

namespace App\Tests\Console;

use App\Console\ImportReviewsCommand;
use App\Domain\Film;
use App\Reviewing\Classifier;
use App\Reviewing\Verdict;
use App\Reviewing\Watermark;
use App\Telegram\Inbox\CapturedMessage;
use App\Telegram\Inbox\LogReader;
use App\Telegram\Inbox\MessageKind;
use App\Telegram\Inbox\MessageLog;
use App\Tests\Common\IntegrationTestCase;
use App\Tests\Reviewing\FixedVerdicts;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(ImportReviewsCommand::class)]
final class ImportReviewsCommandTest extends IntegrationTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/lfs-import-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testAnUnknownAuthorIsMappedOnceAndRemembered(): void
    {
        $this->givenClub();

        $this->given($this->message(4242, 'Мне не зашло совсем.'));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker')]));
        $console->setInputs(['Christallisme (@christallisme)', '']);

        self::assertSame(Command::SUCCESS, $console->execute([]));

        self::assertNotNull($this->reviews->find('stalker', 'christallisme'));
        self::assertSame([4242 => 'christallisme'], $this->members->byTelegramId());
    }

    public function testTheSameAuthorIsAskedAboutOnlyOncePerRun(): void
    {
        $this->givenClub();
        $this->films->save(new Film('alien', 'Alien'));
        $this->rounds->addFilm(6, 'alien', 'al1vka', 2, '2026-09-08');

        $this->given($this->message(4242, 'Первый отзыв.', messageId: 321));
        $this->given($this->message(4242, 'Второй отзыв.', messageId: 322));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker'), 322 => new Verdict(true, 'alien')]));
        $console->setInputs(['Christallisme (@christallisme)', '', '']);

        self::assertSame(Command::SUCCESS, $console->execute([]));

        self::assertNotNull($this->reviews->find('stalker', 'christallisme'));
        self::assertNotNull($this->reviews->find('alien', 'christallisme'));
    }

    public function testTheModelsGuessIsPreselectedSoEnterAcceptsIt(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, "Сталкер\n\nПовторный просмотр дался легче."));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker')]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertStringNotContainsString('неизвестен', $console->getDisplay());
        self::assertNotNull($this->reviews->find('stalker', 'christallisme'));
    }

    public function testTheTitleLineIsCutOffTheStoredReview(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, "Сталкер\n\nПовторный просмотр дался легче."));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker', true)]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame('Повторный просмотр дался легче.', $this->reviews->find('stalker', 'christallisme')?->body);
    }

    public function testATitleWovenIntoTheSentenceIsKept(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, "«Сталкер», поставила ему 2.5/5.\nВизуально красиво, но тяжело."));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker', false)]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertStringStartsWith('«Сталкер», поставила', (string) $this->reviews->find('stalker', 'christallisme')?->body);
    }

    public function testChatterTheModelDismissedIsNeverAskedAbout(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Во сколько сегодня собираемся смотреть?'));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(false, null)]));

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame([], $this->reviews->all());
        self::assertStringNotContainsString('Какой фильм?', $console->getDisplay());
        self::assertStringContainsString('отсеяно моделью 1', $console->getDisplay());
    }

    public function testAReminderWithAFilmLinkIsNotTakenForAReview(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(
            4242,
            'Сегодня обсуждаем https://letterboxd.com/film/stalker/',
            urls: ['https://letterboxd.com/film/stalker/'],
        ));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(false, 'stalker')]));

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame([], $this->reviews->all());
    }

    public function testDismissedChatterDoesNotEvenAskWhoWroteIt(): void
    {
        $this->givenClub();

        $this->given($this->message(4242, 'Во сколько сегодня собираемся смотреть?'));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(false, null)]));

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertStringNotContainsString('Кто это?', $console->getDisplay());
        self::assertSame([], $this->members->byTelegramId());
    }

    public function testAskAllPutsEveryMessageBackInFrontOfMe(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Во сколько сегодня собираемся смотреть?'));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(false, null)]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute(['--ask-all' => true]));
        self::assertStringContainsString('Какой фильм?', $console->getDisplay());
        self::assertSame([], $this->reviews->all());
    }

    public function testAnUnmatchedMessageIsOfferedForAManualChoice(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Досмотрел вчера, впечатления смешанные.'));

        $console = $this->console();
        $console->setInputs(['Stalker']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertNotNull($this->reviews->find('stalker', 'christallisme'));
    }

    public function testEnterMeansNotAReviewAndIsNeverAskedAgain(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Кто-нибудь помнит, во сколько мы договорились?'));

        $console = $this->console();
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
        self::assertSame([], $this->reviews->all());

        $second = $this->console();
        self::assertSame(Command::SUCCESS, $second->execute([]));
        self::assertStringNotContainsString('Какой фильм?', $second->getDisplay());
    }

    public function testAlreadyImportedMessagesAreLeftAlone(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Первый заход.'));

        $this->importAsStalker();

        $second = $this->console();
        self::assertSame(Command::SUCCESS, $second->execute([]));
        self::assertStringContainsString('отзывов 0', $second->getDisplay());
    }

    public function testAnEditedMessageOverwritesTheStoredReview(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Первый заход.'));
        $this->importAsStalker();

        $this->given($this->message(4242, 'Первый заход. Дополню: финал вытягивает.', kind: MessageKind::Edited, updateId: 999_999));
        $this->importAsStalker();

        self::assertSame('Первый заход. Дополню: финал вытягивает.', $this->reviews->find('stalker', 'christallisme')?->body);
    }

    public function testAMessageEditedBeforeTheFirstRunIsReadOnceInItsLatestForm(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Досмотрел вчера.', updateId: 10));
        $this->given($this->message(
            4242,
            'Досмотрел вчера, впечатления смешанные.',
            kind: MessageKind::Edited,
            updateId: 11,
        ));

        $classifier = new FixedVerdicts([321 => new Verdict(true, 'stalker')]);
        $console = $this->console($classifier);
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));

        self::assertSame([321], $classifier->seen);
        self::assertSame('Досмотрел вчера, впечатления смешанные.', $this->reviews->find('stalker', 'christallisme')?->body);
    }

    public function testADryRunTouchesNothing(): void
    {
        $this->givenClub();
        $this->givenLink('christallisme', 4242);

        $this->given($this->message(4242, 'Отзыв, который не должен сохраниться.'));

        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker')]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute(['--dry-run' => true]));
        self::assertSame([], $this->reviews->all());
        self::assertStringContainsString('Пробный прогон', $console->getDisplay());
    }

    private function givenClub(): void
    {
        $this->givenMembers('christallisme', 'al1vka');
        $this->givenRound(6);
        $this->films->save(new Film('stalker', 'Stalker'));
        $this->rounds->addFilm(6, 'stalker', 'christallisme', 1, '2026-09-05');
    }

    private function givenLink(string $username, int $telegramUserId): void
    {
        $this->members->linkTelegram($username, $telegramUserId);
    }

    private function given(CapturedMessage $message): void
    {
        new MessageLog($this->dir)->append($message);
    }

    private function importAsStalker(): void
    {
        $console = $this->console(new FixedVerdicts([321 => new Verdict(true, 'stalker')]));
        $console->setInputs(['']);

        self::assertSame(Command::SUCCESS, $console->execute([]));
    }

    /**
     * @param list<string> $urls
     */
    private function message(
        int $authorId,
        string $text,
        ?int $replyTo = null,
        array $urls = [],
        MessageKind $kind = MessageKind::Message,
        int $messageId = 321,
        ?int $updateId = null,
    ): CapturedMessage {
        return new CapturedMessage(
            $kind,
            $updateId ?? $authorId + $messageId + ($replyTo ?? 0),
            -100,
            $messageId,
            1_789_041_600,
            $authorId,
            'christallisme',
            $text,
            $urls,
            [],
            $replyTo,
        );
    }

    private function console(?Classifier $classifier = null): CommandTester
    {
        $command = new ImportReviewsCommand(
            new LogReader($this->dir),
            $this->members,
            $this->films,
            $this->rounds,
            $this->reviews,
            new Watermark($this->dir.'/imported-through.txt'),
            $classifier,
        );

        new Application()->addCommand($command);

        return new CommandTester($command);
    }
}
