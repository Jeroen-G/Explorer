<?php

declare(strict_types=1);

namespace JeroenG\Explorer\Infrastructure\Scout;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use JeroenG\Explorer\Application\DocumentAdapterInterface;
use JeroenG\Explorer\Application\Explored;
use JeroenG\Explorer\Application\IndexAdapterInterface;
use JeroenG\Explorer\Application\Operations\Bulk\BulkDeleteOperation;
use JeroenG\Explorer\Application\Operations\Bulk\BulkUpdateOperation;
use JeroenG\Explorer\Application\Results;
use JeroenG\Explorer\Domain\IndexManagement\IndexConfigurationRepositoryInterface;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\Engine;
use Psr\Log\LoggerInterface;
use Webmozart\Assert\Assert;

class ElasticEngine extends Engine
{
    private IndexConfigurationRepositoryInterface $indexConfigurationRepository;

    private IndexAdapterInterface $indexAdapter;

    private DocumentAdapterInterface $documentAdapter;

    private ?LoggerInterface $logger;

    private static array $lastQuery;

    public function __construct(
        IndexAdapterInterface $indexAdapter,
        DocumentAdapterInterface $documentAdapter,
        IndexConfigurationRepositoryInterface $indexConfigurationRepository,
        ?LoggerInterface $logger = null
    ) {
        $this->indexAdapter = $indexAdapter;
        $this->documentAdapter = $documentAdapter;
        $this->indexConfigurationRepository = $indexConfigurationRepository;
        $this->logger = $logger;
    }

    /**
     * Update the given model in the index.
     * The index is deduced from the first model in the collection.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<array-key, Model&Explored>  $models
     * @return void
     */
    public function update($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        /** @var Model&Explored $firstModel */
        $firstModel = $models->first();

        $indexConfiguration = $this->indexConfigurationRepository->findForIndex($firstModel->searchableAs());
        $this->indexAdapter->ensureIndex($indexConfiguration);

        $indexName = $indexConfiguration->getWriteIndexName();
        $this->documentAdapter->bulk(BulkUpdateOperation::from($models, $indexName, $this->logger));
    }

    /**
     * Remove the given models from the index in a single bulk request.
     * The index is deduced from the first model in the collection.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<array-key, Model&Explored>  $models
     * @return void
     */
    public function delete($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $firstModel = $models->first();
        $indexConfiguration = $this->indexConfigurationRepository->findForIndex($firstModel->searchableAs());
        $this->indexAdapter->ensureIndex($indexConfiguration);

        $indexName = $indexConfiguration->getWriteIndexName();
        $this->documentAdapter->bulk(BulkDeleteOperation::from($models, $indexName));
    }

    /**
     * Perform the given search on the engine.
     *
     * @param Builder<Model> $builder
     * @return Results
     */
    public function search(Builder $builder): Results
    {
        $normalizedBuilder = ScoutSearchCommandBuilder::wrap($builder);
        self::$lastQuery = $normalizedBuilder->buildQuery();
        return $this->documentAdapter->search($normalizedBuilder);
    }

    /**
     * Perform the given search on the engine.
     *
     * @param Builder<Model> $builder
     * @param  int  $perPage
     * @param  int  $page
     * @return Results
     */
    public function paginate(Builder $builder, $perPage, $page): Results
    {
        $offset = $perPage * ($page - 1);

        $normalizedBuilder = ScoutSearchCommandBuilder::wrap($builder);
        $normalizedBuilder->setOffset($offset);
        $normalizedBuilder->setLimit($perPage);
        self::$lastQuery = $normalizedBuilder->buildQuery();
        return $this->documentAdapter->search($normalizedBuilder);
    }

    /**
     * Pluck and return the primary keys of the given results.
     *
     * @param  mixed  $results
     * @return Collection<int, mixed>
     */
    public function mapIds($results): Collection
    {
        Assert::isInstanceOf($results, Results::class);

        return collect($results->hits())->pluck('_id')->values();
    }

    /**
     * Map the given results to instances of the given model.
     *
     * @param Builder<Model> $builder
     * @param  Results  $results
     * @param  Model  $model
     * @return Collection<int, Model>
     */
    public function map(Builder $builder, $results, $model): Collection
    {
        Assert::isInstanceOf($results, Results::class);

        if ($results->count() === 0) {
            return $model->newCollection();
        }

        $objectIds = $this->mapIds($results)->all();
        $objectIdPositions = array_flip($objectIds);
        $hits = $results->hits();

        return $model->getScoutModelsByIds(
            $builder,
            $objectIds
        )->filter(function ($model) use ($objectIds) {
            return in_array($model->getScoutKey(), $objectIds, false);
        })->map(function ($model) use ($hits, $objectIdPositions) {
            return $this->attachHighlight($model, $hits[$objectIdPositions[$model->getScoutKey()]]);
        })->sortBy(function ($model) use ($objectIdPositions) {
            return $objectIdPositions[$model->getScoutKey()];
        })->values();
    }

    /**
     * Map the given results to instances of the given model via a lazy collection.
     *
     * @param Builder<Model> $builder
     * @param  Results  $results
     * @param  Model  $model
     * @return LazyCollection<int, Model>
     */
    public function lazyMap(Builder $builder, $results, $model): LazyCollection
    {
        Assert::isInstanceOf($results, Results::class);

        if ($results->count() === 0) {
            return LazyCollection::make($model->newCollection());
        }

        $objectIds = $this->mapIds($results)->all();
        $objectIdPositions = array_flip($objectIds);
        $hits = $results->hits();

        return $model->getScoutModelsByIds(
            $builder,
            $objectIds
        )->lazy()->filter(function ($model) use ($objectIds) {
            return in_array($model->getScoutKey(), $objectIds, false);
        })->map(function ($model) use ($hits, $objectIdPositions) {
            return $this->attachHighlight($model, $hits[$objectIdPositions[$model->getScoutKey()]]);
        })->sortBy(function ($model) use ($objectIdPositions) {
            return $objectIdPositions[$model->getScoutKey()];
        })->values();
    }

    /**
     * Get the total count from a raw result returned by the engine.
     *
     * @param  Results  $results
     * @return int
     */
    public function getTotalCount($results): int
    {
        Assert::isInstanceOf($results, Results::class);

        return $results->count();
    }

    /**
     * Flush all of the model's records from the engine.
     *
     * @param  Model  $model
     * @return void
     */
    public function flush($model): void
    {
        $this->indexAdapter->flush($model->searchableAs());
    }

    public static function debug(): Debugger
    {
        return new Debugger(self::$lastQuery ?? []);
    }

    public function createIndex($name, array $options = []): void
    {
        $configuration = $this->indexConfigurationRepository->findForIndex($name);
        $this->indexAdapter->create($configuration);
    }

    public function deleteIndex($name): void
    {
        $configuration = $this->indexConfigurationRepository->findForIndex($name);
        $this->indexAdapter->delete($configuration);
    }

    /**
     * Delete all configured indexes.
     *
     * @return void
     */
    public function deleteAllIndexes()
    {
        $configs = $this->indexConfigurationRepository->getConfigurations();
        foreach ($configs as $config) {
            $this->indexAdapter->delete($config);
        }
    }

    private function attachHighlight(Model $model, array $hit): Model
    {
        if (isset($hit['highlight'])) {
            $model->withScoutMetadata('highlight', $hit['highlight']);
        }

        return $model;
    }
}
