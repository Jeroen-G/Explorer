<?php

declare(strict_types=1);

namespace JeroenG\Explorer\Tests\Unit;

use InvalidArgumentException;
use JeroenG\Explorer\Application\SearchCommand;
use JeroenG\Explorer\Domain\Query\Query;
use JeroenG\Explorer\Domain\Syntax\MatchAll;
use PHPUnit\Framework\TestCase;

final class SearchCommandTest extends TestCase
{
    public function test_it_builds_the_query(): void
    {
        $query = Query::with(new MatchAll());
        $command = new SearchCommand('index', $query);

        self::assertEquals($query->build(), $command->buildQuery());
    }

    public function test_it_needs_a_query_to_build(): void
    {
        $command = new SearchCommand('index');

        $this->expectException(InvalidArgumentException::class);
        $command->buildQuery();
    }
}
