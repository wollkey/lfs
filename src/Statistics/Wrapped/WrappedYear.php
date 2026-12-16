<?php

declare(strict_types=1);

namespace App\Statistics\Wrapped;

final readonly class WrappedYear
{
    /**
     * @param MemberYear[] $members
     * @param ?string      $clubOpensOn while set, the club's year is held back: it gives the ceremony away
     */
    public function __construct(
        public int $year,
        public ?ClubYear $club,
        public array $members,
        public ?string $clubOpensOn = null,
    ) {
    }
}
