<?php

declare(strict_types=1);

namespace App\Telegram\Card;

use App\Telegram\Cell;
use App\Telegram\Post;

final readonly class StandingsCard
{
    private const int HERO = 440;
    private const int ROW = 118;
    private const int BOTTOM = 28;
    private const int RIGHT = CardChrome::WIDTH - CardChrome::MARGIN;
    private const int NAME_LEFT = CardChrome::MARGIN + 52;
    private const int POSTER_WIDTH = 60;
    private const int POSTER_GAP = 28;
    private const int VALUE_WIDTH = 130;

    public function __construct(
        private CardChrome $chrome = new CardChrome(),
    ) {
    }

    public function render(Post $post): string
    {
        $rows = $post->table !== null ? $post->table->rows : [];
        $headers = $post->table !== null ? $post->table->headers : [];
        [$label, $title] = $this->chrome->heading($post->title);

        $parts = [
            $this->chrome->open(self::HERO + count($rows) * self::ROW + self::BOTTOM),
            $this->chrome->hero($post->images[0] ?? null, self::HERO),
            $this->chrome->masthead($label),
            $this->chrome->line(CardChrome::MARGIN - 2, 396, 84, CardChrome::TEXT, 600, $title, 800),
            $this->chrome->text(self::RIGHT, 396, 20, CardChrome::MUTED, 'end', CardChrome::OSWALD, 600, mb_strtoupper($headers[2] ?? ''), 'letter-spacing="1"'),
        ];

        foreach ($rows as $index => $row) {
            $parts[] = $this->row($index, $row);
        }

        $parts[] = $this->chrome->close();

        return implode("\n", $parts);
    }

    /**
     * @param list<Cell> $row
     */
    private function row(int $index, array $row): string
    {
        [$rank, $name, $value, $note] = $row;

        $top = self::HERO + $index * self::ROW;
        $unrated = $value->text === '—';
        $left = self::NAME_LEFT + ($name->image !== null ? self::POSTER_WIDTH + self::POSTER_GAP : 0);

        return implode('', [
            $index > 0 ? $this->chrome->rule($top) : '',
            $this->chrome->text(CardChrome::MARGIN, $top + 72, 36, $index === 0 ? CardChrome::ACCENT : CardChrome::DIM, 'start', CardChrome::OSWALD, 600, $rank->text),
            $this->chrome->photo($name->image, self::NAME_LEFT, $top + 14, self::POSTER_WIDTH, 90, $unrated ? 0.5 : 1.0),
            $this->chrome->line($left, $top + 56, 34, $unrated ? CardChrome::MUTED : CardChrome::TEXT, 500, $name->text, self::RIGHT - self::VALUE_WIDTH - $left),
            $this->chrome->text($left, $top + 91, 21, CardChrome::MUTED, 'start', CardChrome::OSWALD, 400, $note->text),
            $this->chrome->text(
                self::RIGHT,
                $top + 76,
                50,
                match (true) {
                    $unrated => CardChrome::DIM,
                    $index === 0 => CardChrome::ACCENT,
                    default => CardChrome::TEXT,
                },
                'end',
                CardChrome::OSWALD,
                600,
                $value->text,
            ),
        ]);
    }
}
