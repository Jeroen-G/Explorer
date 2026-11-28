<?php

declare(strict_types=1);

namespace JeroenG\Explorer\Infrastructure\Elastic;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientInterface;
use JeroenG\Explorer\Application\Results;
use JeroenG\Explorer\Application\SearchCommandInterface;

class Finder
{
    /**
     * @param Client $client
     */
    public function __construct(
        private ClientInterface $client,
        private SearchCommandInterface $builder,
    ) {
    }

    public function find(): Results
    {
        $query = [
            'index' => $this->builder->getIndex(),
            'body' => $this->builder->buildQuery(),
        ];

        // The index may be null, in which case Elasticsearch searches across all indices.
        $rawResults = $this->client->search($query)->asArray(); // @phpstan-ignore argument.type

        return new Results($rawResults);
    }
}
