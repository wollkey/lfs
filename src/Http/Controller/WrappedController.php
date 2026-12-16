<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Http\NotFound;
use App\Statistics\Ceremony\Ceremony;
use App\Statistics\Ceremony\InvalidNominations;
use App\Statistics\Wrapped\Wrapped;
use App\Statistics\Wrapped\WrappedYear;

final readonly class WrappedController
{
    public function __construct(
        private Wrapped $wrapped,
        private Ceremony $ceremony,
    ) {
    }

    /**
     * @throws InvalidNominations
     */
    public function __invoke(string $year): WrappedYear
    {
        return $this->wrapped->year((int) $year, $this->ceremony->opensOn((int) $year))
            ?? throw new NotFound("No films picked in {$year}.");
    }
}
