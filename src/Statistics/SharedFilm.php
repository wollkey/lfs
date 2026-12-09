<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * A film two members both rated, with each one's score: $mine is the member it is listed for.
 */
final readonly class SharedFilm
{
    public function __construct(
        public string $slug,
        public string $title,
        public int $mine,
        public int $theirs,
    ) {
    }
}
