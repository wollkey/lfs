<?php

declare(strict_types=1);

namespace App\Statistics;

final readonly class FilmDetail
{
    /**
     * @param ?float         $letterboxd Letterboxd's average on the club's 1-10 scale
     * @param MemberScore[]  $ratings
     * @param MemberReview[] $reviews
     * @param MemberName[]   $notWatched
     */
    public function __construct(
        public string $slug,
        public string $title,
        public ?int $round,
        public ?string $pickedBy,
        public ?string $pickedOn,
        public ?float $average,
        public ?int $spread,
        public ?float $letterboxd,
        public array $ratings,
        public array $reviews,
        public array $notWatched,
    ) {
    }
}
