<?php

declare(strict_types=1);

namespace App\Telegram\Card;

use App\Telegram\Post;

final readonly class SpotlightCard
{
    private const int HEIGHT = 810;
    private const int HERO = 720;
    private const int TEXT_WIDTH = CardChrome::WIDTH - 2 * CardChrome::MARGIN;

    public function __construct(
        private CardChrome $chrome = new CardChrome(),
    ) {
    }

    public function render(Post $post): string
    {
        $row = $post->table !== null ? ($post->table->rows[0] ?? []) : [];
        $name = mb_strtoupper($row[0]->text ?? '');
        $film = $row[1]->text ?? '';

        return implode("\n", [
            $this->chrome->open(self::HEIGHT),
            $this->chrome->hero($post->images[0] ?? null, self::HERO),
            $this->chrome->masthead($this->chrome->heading($post->title)[1]),
            $this->chrome->text(CardChrome::MARGIN - 6, 690, $this->nameSize($name), CardChrome::ACCENT, 'start', CardChrome::OSWALD, 600, $name),
            $this->chrome->line(CardChrome::MARGIN, 758, 34, CardChrome::TEXT, 500, $film, self::TEXT_WIDTH),
            $this->chrome->close(),
        ]);
    }

    private function nameSize(string $name): int
    {
        return (int) min(180, floor(self::TEXT_WIDTH / (max(1, mb_strlen($name)) * 0.62)));
    }
}
