<?php

declare(strict_types=1);

namespace App\Tests\Telegram;

use App\Telegram\Card\StandingsCard;
use App\Telegram\Cell;
use App\Telegram\Post;
use App\Telegram\Table;
use App\Tests\Letterboxd\Jpeg;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StandingsCard::class)]
final class StandingsCardTest extends TestCase
{
    public function testRendersFilmsTitleAndSubtitleAsSvg(): void
    {
        $post = new Post('Круг 5 🎬 итоги недели', new Table(
            ['#', 'Фильм', 'Балл', 'Голосов'],
            [$this->row('1', 'Stalker', '8.9', '8'), $this->row('2', 'Drive', '7.8', '5')],
        ));

        $svg = new StandingsCard()->render($post);

        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('</svg>', $svg);
        self::assertStringContainsString('Stalker', $svg);
        self::assertStringContainsString('Drive', $svg);
        self::assertStringContainsString('LAST FRAME SOCIETY', $svg);
        self::assertStringContainsString('>КРУГ 5<', $svg);
        self::assertStringContainsString('>Итоги недели<', $svg);
    }

    public function testEscapesXmlSpecialCharacters(): void
    {
        $post = new Post('Круг 1', new Table(
            ['#', 'Фильм', 'Балл', 'Голосов'],
            [$this->row('1', 'Tom & Jerry <3', '9.0', '4')],
        ));

        $svg = new StandingsCard()->render($post);

        self::assertStringContainsString('Tom &amp; Jerry &lt;3', $svg);
        self::assertStringNotContainsString('Tom & Jerry <3', $svg);
    }

    public function testShortensATitleThatDoesNotFitTheRow(): void
    {
        $title = 'Dr. Strangelove or: How I Learned to Stop Worrying and Love the Bomb';

        $svg = new StandingsCard()->render(new Post('Круг 2 🎬 итоги недели', new Table(
            ['#', 'Фильм', 'Балл', 'Голосов'],
            [$this->row('1', $title, '9.0', '4')],
        )));

        self::assertStringContainsString('Dr. Strangelove or: How I Learned', $svg);
        self::assertStringContainsString('…', $svg);
        self::assertStringNotContainsString($title, $svg);
    }

    public function testEmbedsTheLeadersStillAndTheThumbnailOfEachFilm(): void
    {
        $image = sys_get_temp_dir().'/lfs-card-'.bin2hex(random_bytes(4)).'.jpg';
        file_put_contents($image, Jpeg::bytes());

        try {
            $svg = new StandingsCard()->render(new Post(
                'Круг 2 🎬 итоги недели',
                new Table(['#', 'Фильм', 'Балл', 'Голосов'], [
                    [new Cell('1'), new Cell('Stalker', image: $image), new Cell('8.9'), new Cell('8 оценок')],
                    [new Cell('2'), new Cell('Drive', image: $image.'.missing'), new Cell('7.8'), new Cell('5 оценок')],
                ]),
                images: [$image],
            ));
        } finally {
            unlink($image);
        }

        self::assertSame(2, substr_count($svg, 'data:image/jpeg;base64,'));
    }

    /**
     * @return list<Cell>
     */
    private function row(string $rank, string $film, string $score, string $votes): array
    {
        return [new Cell($rank), new Cell($film), new Cell($score), new Cell($votes)];
    }
}
