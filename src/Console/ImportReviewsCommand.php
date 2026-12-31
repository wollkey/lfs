<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\MemberStatus;
use App\Domain\Review;
use App\Domain\ReviewSource;
use App\Persistence\FilmRepository;
use App\Persistence\MemberRepository;
use App\Persistence\ReviewRepository;
use App\Persistence\RoundRepository;
use App\Reviewing\Classifier;
use App\Reviewing\Exception\ClassifierException;
use App\Reviewing\Verdict;
use App\Reviewing\Watermark;
use App\Telegram\Inbox\CapturedMessage;
use App\Telegram\Inbox\LogReader;
use App\Telegram\Inbox\MessageKind;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'reviews:import',
    description: 'Turn the captured Telegram messages into reviews.',
)]
final class ImportReviewsCommand extends Command
{
    private const string SKIP = '— пропустить';
    private const string NOT_A_REVIEW = '— не отзыв';

    public function __construct(
        private readonly LogReader $log,
        private readonly MemberRepository $members,
        private readonly FilmRepository $films,
        private readonly RoundRepository $rounds,
        private readonly ReviewRepository $reviews,
        private readonly Watermark $watermark,
        private readonly ?Classifier $classifier = null,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Show what would be imported without touching the database.')]
        bool $dryRun = false,
        #[Option(description: 'Walk every captured message again, not only the ones since the last run.')]
        bool $all = false,
        #[Option(description: 'Ask about every message, even the ones the model calls chatter.')]
        bool $askAll = false,
    ): int {
        $messages = $this->log->all();
        if ($messages === []) {
            $io->success('The capture log is empty. Nothing to import.');

            return Command::SUCCESS;
        }

        $titles = $this->filmTitles();
        $stored = $this->reviews->byTelegramMessage();
        $memberByTelegramId = $this->members->byTelegramId();
        $seen = $all ? 0 : $this->watermark->value();

        $unread = [];
        foreach ($this->onlyWritten($messages) as $message) {
            $known = $stored[$message->messageId] ?? null;
            if ($message->updateId <= $seen || ($known !== null && $known->body === $message->text)) {
                continue;
            }

            $unread[] = $message;
        }

        $verdicts = $this->readMinds($io, $unread, $titles);

        $imported = 0;
        $skipped = 0;
        $chatter = 0;
        foreach ($unread as $message) {
            $verdict = $verdicts[$message->messageId] ?? null;

            if (!$askAll && $verdict?->isReview === false) {
                ++$chatter;
                continue;
            }

            $username = $this->resolveMember($io, $message, $memberByTelegramId, $dryRun);
            $slug = $username === null ? null : $this->resolveFilm($io, $message, $username, $titles, $verdict);

            if ($username === null || $slug === null) {
                ++$skipped;
                continue;
            }

            if (!$dryRun) {
                $this->reviews->save($this->toReview($message, $slug, $username, $verdict));
            }
            ++$imported;

            $io->writeln(sprintf(
                '  <info>%s</info> %s → %s',
                isset($stored[$message->messageId]) ? '~' : '+',
                $titles[$slug],
                $username,
            ));
        }

        if (!$dryRun) {
            $latest = max(array_map(static fn (CapturedMessage $m): int => $m->updateId, $messages));
            $this->watermark->moveTo($latest);
            $io->writeln(sprintf('  <comment>просмотрено до #%d</comment> (%s)', $latest, $this->watermark->describe()));
        }

        $io->success(sprintf(
            '%s: отзывов %d, отсеяно моделью %d, пропущено %d.',
            $dryRun ? 'Пробный прогон' : 'Готово',
            $imported,
            $chatter,
            $skipped,
        ));

        return Command::SUCCESS;
    }

    /**
     * @param list<CapturedMessage> $messages
     *
     * @return list<CapturedMessage>
     */
    private function onlyWritten(array $messages): array
    {
        $latest = [];
        foreach ($messages as $message) {
            if ($message->kind === MessageKind::Pin || $message->text === '') {
                continue;
            }

            $known = $latest[$message->messageId] ?? null;
            if ($known === null || $known->updateId < $message->updateId) {
                $latest[$message->messageId] = $message;
            }
        }

        return array_values($latest);
    }

    /**
     * @param array<int, string> $memberByTelegramId
     */
    private function resolveMember(SymfonyStyle $io, CapturedMessage $message, array &$memberByTelegramId, bool $dryRun): ?string
    {
        $authorId = $message->authorId;
        if ($authorId === null) {
            return null;
        }

        if (isset($memberByTelegramId[$authorId])) {
            return $memberByTelegramId[$authorId];
        }

        $io->section(sprintf(
            'Незнакомый автор: %s (id %d)',
            $message->authorUsername ?? 'без username',
            $authorId,
        ));
        $io->writeln($this->preview($message->text));

        $labels = $this->memberLabels();
        $choice = $io->choice('Кто это?', [...array_keys($labels), self::SKIP], self::SKIP);
        if ($choice === self::SKIP) {
            return null;
        }

        $memberByTelegramId[$authorId] = $labels[$choice];
        if (!$dryRun) {
            $this->members->linkTelegram($labels[$choice], $authorId);
        }

        return $labels[$choice];
    }

    /**
     * @param list<CapturedMessage> $messages
     * @param array<string, string> $titles
     *
     * @return array<int, Verdict>
     */
    private function readMinds(SymfonyStyle $io, array $messages, array $titles): array
    {
        if ($this->classifier === null || $messages === []) {
            return [];
        }

        $catalogue = [];
        foreach ($this->rounds->picksNewestFirst() as $slug => $when) {
            $catalogue[$slug] = ($titles[$slug] ?? $slug).' — '.$when;
        }

        $io->writeln(sprintf('  <comment>читаю %d сообщений, это займёт несколько минут…</comment>', count($messages)));

        try {
            return $this->classifier->classify($messages, $catalogue);
        } catch (ClassifierException $e) {
            $io->warning('Классификатор недоступен, разбираем вручную: '.$e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, string> $titles
     */
    private function resolveFilm(SymfonyStyle $io, CapturedMessage $message, string $username, array $titles, ?Verdict $verdict): ?string
    {
        $io->section(sprintf('Отзыв от %s', $username));
        $io->writeln($this->preview($message->text));

        $recent = [];
        foreach (array_slice($this->rounds->picksNewestFirst(), 0, 12, true) as $slug => $when) {
            $recent[$titles[$slug] ?? $slug] = $slug;
        }

        $default = self::NOT_A_REVIEW;
        $guess = $verdict?->isReview === true ? $verdict->filmSlug : null;
        if ($guess !== null && isset($titles[$guess])) {
            $default = $titles[$guess];
            $recent[$default] = $guess;
        }

        $choice = $io->choice('Какой фильм?', [...array_keys($recent), self::NOT_A_REVIEW], $default);

        return $recent[$choice] ?? null;
    }

    private function toReview(CapturedMessage $message, string $slug, string $username, ?Verdict $verdict): Review
    {
        return new Review(
            $slug,
            $username,
            self::withoutTitleLine($message->text, $verdict !== null && $verdict->startsWithTitle),
            gmdate('Y-m-d', $message->date),
            ReviewSource::Telegram,
            $message->messageId,
        );
    }

    private static function withoutTitleLine(string $text, bool $startsWithTitle): string
    {
        if (!$startsWithTitle) {
            return $text;
        }

        $rest = ltrim(substr($text, (int) strpos($text."\n", "\n")));

        return $rest === '' ? $text : $rest;
    }

    /**
     * @return array<string, string>
     */
    private function filmTitles(): array
    {
        $titles = [];
        foreach ($this->films->all() as $film) {
            $titles[$film->slug] = $film->title;
        }

        return $titles;
    }

    /**
     * @return array<string, string>
     */
    private function memberLabels(): array
    {
        $labels = [];
        foreach ($this->members->all() as $member) {
            if ($member->status === MemberStatus::Active) {
                $labels[sprintf('%s (@%s)', $member->displayName, $member->username)] = $member->username;
            }
        }

        return $labels;
    }

    private function preview(string $text): string
    {
        $flat = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return '  <comment>'.(mb_strlen($flat) > 160 ? mb_substr($flat, 0, 160).'…' : $flat).'</comment>';
    }
}
