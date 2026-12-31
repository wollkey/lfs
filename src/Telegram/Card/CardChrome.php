<?php

declare(strict_types=1);

namespace App\Telegram\Card;

final readonly class CardChrome
{
    public const int WIDTH = 1080;
    public const int MARGIN = 56;

    public const string BG = '#0e0e10';
    public const string BORDER = '#26262c';
    public const string ACCENT = '#e0a04d';
    public const string TEXT = '#e8e8ea';
    public const string MUTED = '#8a8a92';
    public const string DIM = '#5c5c63';
    public const string BEBAS = 'Bebas Neue';
    public const string OSWALD = 'Oswald';

    private const float FOCUS = 0.3;
    private const float GLYPH = 0.5;
    private const float CAPITAL = 0.62;
    private const float SMALLEST = 0.7;
    private const int BLURRED_WIDTH = 90;
    private const int BLUR_PASSES = 12;

    public function open(int $height): string
    {
        return implode("\n", [
            sprintf(
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="%d" height="%d" viewBox="0 0 %1$d %2$d">',
                self::WIDTH,
                $height,
            ),
            '<defs>',
            $this->shade('hero', 'x2="0" y2="1"', ['0' => 0.8, '0.25' => 0.25, '0.45' => 0.2, '0.78' => 0.82, '1' => 1.0]),
            $this->shade('band', 'x2="1" y2="0"', ['0' => 0.92, '0.45' => 0.72, '1' => 0.45]),
            '</defs>',
            sprintf('<rect width="%d" height="%d" fill="%s"/>', self::WIDTH, $height, self::BG),
        ]);
    }

    public function hero(?string $still, int $height): string
    {
        return $this->photo($still, 0, 0, self::WIDTH, $height)
            .sprintf('<rect width="%d" height="%d" fill="url(#hero)"/>', self::WIDTH, $height + 1);
    }

    public function masthead(string $label): string
    {
        return $this->text(self::MARGIN, 72, 30, self::TEXT, 'start', self::BEBAS, 400, 'LAST FRAME SOCIETY', 'letter-spacing="2"')
            .$this->text(self::WIDTH - self::MARGIN, 70, 22, self::TEXT, 'end', self::OSWALD, 600, mb_strtoupper($label), 'letter-spacing="3"');
    }

    public function photo(?string $path, int $x, int $y, int $width, int $height, float $opacity = 1.0): string
    {
        $size = $path !== null && is_file($path) ? getimagesize($path) : false;
        if ($path === null || $size === false) {
            return '';
        }

        $scale = max($width / $size[0], $height / $size[1]);
        $posterAsBackground = $size[1] > $size[0] && $width > $height;

        return sprintf(
            '<svg x="%d" y="%d" width="%d" height="%d"><image x="%s" y="%s" width="%s" height="%s" opacity="%s" xlink:href="data:image/jpeg;base64,%s"/></svg>',
            $x,
            $y,
            $width,
            $height,
            $this->num(($width - $size[0] * $scale) / 2),
            $this->num(($height - $size[1] * $scale) * self::FOCUS),
            $this->num($size[0] * $scale),
            $this->num($size[1] * $scale),
            $this->num($opacity),
            base64_encode($posterAsBackground ? $this->blurred($path) : (string) file_get_contents($path)),
        );
    }

    public function line(int|float $x, int|float $y, int $size, string $fill, int $weight, string $content, int $width): string
    {
        $glyph = mb_strtoupper($content) === $content ? self::CAPITAL : self::GLYPH;
        $fitting = (int) floor($width / (max(1, mb_strlen($content)) * $glyph));
        $size = min($size, max($fitting, (int) ceil($size * self::SMALLEST)));

        $room = (int) floor($width / ($size * $glyph));
        if (mb_strlen($content) > $room) {
            $content = rtrim(mb_substr($content, 0, $room - 1), ' ,.:').'…';
        }

        return $this->text($x, $y, $size, $fill, 'start', self::OSWALD, $weight, $content);
    }

    public function text(
        int|float $x,
        int|float $y,
        int $size,
        string $fill,
        string $anchor,
        string $family,
        int $weight,
        string $content,
        string $extra = '',
    ): string {
        return sprintf(
            '<text x="%s" y="%s" font-size="%d" fill="%s" text-anchor="%s" font-family="%s" font-weight="%d"%s>%s</text>',
            $this->num($x),
            $this->num($y),
            $size,
            $fill,
            $anchor,
            $family,
            $weight,
            $extra === '' ? '' : ' '.$extra,
            htmlspecialchars($content, ENT_QUOTES | ENT_XML1, 'UTF-8'),
        );
    }

    public function rule(int $y): string
    {
        return sprintf(
            '<line x1="%d" y1="%d" x2="%d" y2="%2$d" stroke="%s"/>',
            self::MARGIN,
            $y,
            self::WIDTH - self::MARGIN,
            self::BORDER,
        );
    }

    /**
     * @return array{string, string}
     */
    public function heading(string $title): array
    {
        $parts = array_map(trim(...), preg_split('/[^\p{L}\p{N}\s]+/u', $title, 2) ?: [$title]);

        return isset($parts[1]) ? [$parts[0], mb_ucfirst($parts[1])] : ['', $parts[0]];
    }

    public function close(): string
    {
        return '</svg>';
    }

    private function blurred(string $path): string
    {
        $poster = imagecreatefromjpeg($path);
        $small = $poster === false ? false : imagescale($poster, self::BLURRED_WIDTH);
        if ($small === false) {
            return '';
        }

        for ($pass = 0; $pass < self::BLUR_PASSES; ++$pass) {
            imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        }

        ob_start();
        imagejpeg($small, quality: 95);

        return (string) ob_get_clean();
    }

    /**
     * @param array<int|string, float> $stops
     */
    private function shade(string $id, string $direction, array $stops): string
    {
        $gradient = '';
        foreach ($stops as $offset => $opacity) {
            $gradient .= sprintf('<stop offset="%s" stop-color="%s" stop-opacity="%s"/>', $offset, self::BG, $this->num($opacity));
        }

        return sprintf('<linearGradient id="%s" x1="0" y1="0" %s>%s</linearGradient>', $id, $direction, $gradient);
    }

    private function num(int|float $value): string
    {
        return rtrim(rtrim(sprintf('%.2f', $value), '0'), '.');
    }
}
