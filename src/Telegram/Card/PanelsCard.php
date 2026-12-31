<?php

declare(strict_types=1);

namespace App\Telegram\Card;

use App\Telegram\Cell;
use App\Telegram\Post;

final readonly class PanelsCard
{
    private const int HERO = 440;
    private const int HEADER = 220;
    private const int BAND = 236;
    private const int BAND_GAP = 8;
    private const int ROW = 128;
    private const int BOTTOM = 28;
    private const int RIGHT = CardChrome::WIDTH - CardChrome::MARGIN;
    private const int VALUE_WIDTH = 240;

    public function __construct(
        private CardChrome $chrome = new CardChrome(),
    ) {
    }

    public function render(Post $post): string
    {
        $rows = $post->table !== null ? $post->table->rows : [];
        $still = $post->images[0] ?? null;
        [$label, $title] = $this->chrome->heading($post->title);

        $banded = $still === null;
        $top = $banded ? self::HEADER : self::HERO;
        $stride = $banded ? self::BAND + self::BAND_GAP : self::ROW;

        $parts = [
            $this->chrome->open($top + count($rows) * $stride + ($banded ? -self::BAND_GAP : self::BOTTOM)),
            $banded ? '' : $this->chrome->hero($still, self::HERO),
            $this->chrome->masthead($label),
            $this->chrome->line(CardChrome::MARGIN - 2, $top - 44, 84, CardChrome::TEXT, 600, $title, self::RIGHT - CardChrome::MARGIN),
        ];

        foreach ($rows as $index => $row) {
            $y = $top + $index * $stride;
            $parts[] = $banded ? $this->band($row, $y) : $this->row($index, $row, $y);
        }

        $parts[] = $this->chrome->close();

        return implode("\n", $parts);
    }

    /**
     * @param list<Cell> $row
     */
    private function band(array $row, int $top): string
    {
        return $this->chrome->photo($row[1]->image, 0, $top, CardChrome::WIDTH, self::BAND)
            .sprintf('<rect y="%d" width="%d" height="%d" fill="url(#band)"/>', $top, CardChrome::WIDTH, self::BAND)
            .$this->award($row, $top + 96, 48, CardChrome::TEXT);
    }

    /**
     * @param list<Cell> $row
     */
    private function row(int $index, array $row, int $top): string
    {
        return ($index > 0 ? $this->chrome->rule($top) : '').$this->award($row, $top + 46, 38, CardChrome::MUTED);
    }

    /**
     * @param list<Cell> $row
     */
    private function award(array $row, int $baseline, int $size, string $labelFill): string
    {
        [$label, $winner, $value] = $row;
        $width = self::RIGHT - CardChrome::MARGIN - ($value->text === '' ? 0 : self::VALUE_WIDTH);

        return $this->chrome->text(CardChrome::MARGIN, $baseline, 21, $labelFill, 'start', CardChrome::OSWALD, 500, $label->text, 'letter-spacing="1"')
            .$this->chrome->line(CardChrome::MARGIN, $baseline + $size + 10, $size, CardChrome::TEXT, 600, $winner->text, $width)
            .$this->chrome->text(self::RIGHT, $baseline + $size + 10, $size, CardChrome::ACCENT, 'end', CardChrome::OSWALD, 600, $value->text);
    }
}
