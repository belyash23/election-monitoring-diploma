<?php

declare(strict_types=1);

namespace App\Integration\Provider;

use App\Integration\Value\PublicCommunity;
use App\Integration\Value\SearchOutcome;
use App\Integration\Value\SearchQuery;
use App\Integration\Value\SourceFetch;

interface SourceProviderInterface
{
    public function community(string $identifier): PublicCommunity;
    /** @param list<SourceFetch> $sources @return list<SearchOutcome> Unfiltered source snapshots. */
    public function fetch(array $sources): array;
    /** @param list<SearchQuery> $queries @return list<SearchOutcome> */
    public function search(array $queries): array;
}
