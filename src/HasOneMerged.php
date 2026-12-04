<?php

declare(strict_types=1);

namespace Korridor\LaravelHasManyMerged;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Concerns\CanBeOneOfMany;
use Illuminate\Database\Eloquent\Relations\Concerns\SupportsDefaultModels;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use WeakMap;

/**
 * Returns a single related model that matches any of the foreign keys.
 * Without ofMany() it behaves like Laravel's hasOne: combine it with an ordering (for example ->latest())
 * for lazy loading, or use latestOfMany(), oldestOfMany() or ofMany() to pick one specific model per parent
 * that is also respected by eager loading and existence queries.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @extends HasOneOrManyMerged<TRelatedModel, TDeclaringModel, ?TRelatedModel>
 */
class HasOneMerged extends HasOneOrManyMerged
{
    use CanBeOneOfMany;
    use SupportsDefaultModels;

    /**
     * Name of the column that holds the value of the matched foreign key in the one of many subqueries.
     */
    public const ONE_OF_MANY_KEY = 'laravel_merged_key';

    /**
     * One query per foreign key and one of many subquery, used to build the union of all foreign keys.
     * The relationship constraints are added to these queries.
     *
     * @var list<array{query: Builder<*>, foreignKey: string}>
     */
    protected $oneOfManyForeignKeyQueries = [];

    /**
     * The value of the matched foreign key for every one of many result.
     *
     * @var WeakMap<object, mixed>|null
     */
    protected $oneOfManyKeys;

    /**
     * Initialize the relation on a set of models.
     * Info: From HasOne class.
     *
     * @param  array<int, TDeclaringModel>  $models
     * @param  string  $relation
     * @return array<int, TDeclaringModel>
     */
    public function initRelation(array $models, $relation)
    {
        foreach ($models as $model) {
            $model->setRelation($relation, $this->getDefaultModelFor($model));
        }

        return $models;
    }

    /**
     * Match the eagerly loaded results to their parents.
     * Without ofMany() the first model per parent (in query order) is used.
     *
     * @param  array<int, TDeclaringModel>  $models
     * @param  Collection<int, TRelatedModel>  $results
     * @param  string  $relation
     * @return array<int, TDeclaringModel>
     */
    public function match(array $models, Collection $results, $relation)
    {
        $dictionary = $this->isOneOfMany ? $this->buildOneOfManyDictionary($results) : $this->buildDictionary($results);

        foreach ($models as $model) {
            $key = $model->getAttribute($this->localKey);
            if ((is_int($key) || is_string($key)) && isset($dictionary[$key])) {
                $model->setRelation($relation, $dictionary[$key][0]);
            }
        }

        return $models;
    }

    /**
     * Get the results of the relationship.
     *
     * @return ?TRelatedModel
     */
    public function getResults()
    {
        if ($this->getParentKey() === null) {
            return $this->getDefaultModelFor($this->parent);
        }

        if (! $this->isOneOfMany) {
            return $this->query->first() ?: $this->getDefaultModelFor($this->parent);
        }

        $this->addOneOfManyKeySelect();

        $result = $this->query->first();
        if ($result !== null) {
            $this->extractOneOfManyKey($result);
        }

        return $result ?: $this->getDefaultModelFor($this->parent);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param  string[]  $columns
     * @return Collection<int, TRelatedModel>
     */
    public function get($columns = ['*'])
    {
        if (! $this->isOneOfMany) {
            return parent::get($columns);
        }

        $this->addOneOfManyKeySelect();

        $results = parent::get($columns);

        foreach ($results as $result) {
            $this->extractOneOfManyKey($result);
        }

        return $results;
    }

    /**
     * Select the matched foreign key of the one of many subquery.
     * It is needed to match the results to their parents, because a related model can be the selected model
     * of several parents (one per foreign key).
     *
     * @return void
     */
    protected function addOneOfManyKeySelect(): void
    {
        $keyColumn = $this->qualifySubSelectColumn(self::ONE_OF_MANY_KEY);
        $selectedColumns = $this->query->getQuery()->columns;

        // An unqualified * would also select the columns of the joined one of many subquery.
        if ($selectedColumns === null || $selectedColumns === ['*']) {
            $this->query->select([$this->related->qualifyColumn('*'), $keyColumn]);
        } elseif (! in_array($keyColumn, $selectedColumns, true)) {
            $this->query->addSelect($keyColumn);
        }
    }

    /**
     * Remove the matched foreign key from the attributes of the result and remember it for matching.
     *
     * @param  TRelatedModel  $result
     * @return void
     */
    protected function extractOneOfManyKey(Model $result): void
    {
        $attributes = $result->getAttributes();

        if (array_key_exists(self::ONE_OF_MANY_KEY, $attributes)) {
            $this->oneOfManyKeys ??= new WeakMap();
            $this->oneOfManyKeys->offsetSet($result, $attributes[self::ONE_OF_MANY_KEY]);
            unset($attributes[self::ONE_OF_MANY_KEY]);
            $result->setRawAttributes($attributes, true);
        }
    }

    /**
     * Set the base constraints on the relation query.
     * With ofMany() the constraints are added to the per foreign key queries of the one of many subqueries.
     *
     * @return void
     */
    public function addConstraints(): void
    {
        if (! $this->isOneOfMany) {
            parent::addConstraints();

            return;
        }

        if (static::$constraints) {
            foreach ($this->oneOfManyForeignKeyQueries as $foreignKeyQuery) {
                $foreignKeyQuery['query']->where($foreignKeyQuery['foreignKey'], '=', $this->getParentKey());
            }
        }
    }

    /**
     * Set the constraints for an eager load of the relation.
     * With ofMany() the constraints are added to the per foreign key queries of the one of many subqueries.
     *
     * @param  array<int, TDeclaringModel>  $models
     */
    public function addEagerConstraints(array $models): void
    {
        if (! $this->isOneOfMany) {
            parent::addEagerConstraints($models);

            return;
        }

        $whereIn = $this->whereInMethod($this->parent, $this->localKey);
        $keys = $this->getKeys($models, $this->localKey);

        foreach ($this->oneOfManyForeignKeyQueries as $foreignKeyQuery) {
            $foreignKeyQuery['query']->{$whereIn}($foreignKeyQuery['foreignKey'], $keys);
        }
    }

    /**
     * Add the constraints for an internal relationship existence query.
     * With ofMany() only the selected model of each parent is considered.
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  Builder<TDeclaringModel>  $parentQuery
     * @param  array|mixed  $columns
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $query = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        if ($this->isOneOfMany) {
            $this->mergeOneOfManyJoinsTo($query);

            $query->whereColumn(
                $this->qualifySubSelectColumn(self::ONE_OF_MANY_KEY),
                '=',
                $this->getQualifiedParentKeyName()
            );
        }

        return $query;
    }

    /**
     * Get the column the one of many subqueries are grouped by.
     * Info: Required by CanBeOneOfMany trait.
     *
     * @return string
     */
    public function getOneOfManySubQuerySelectColumns()
    {
        return self::ONE_OF_MANY_KEY;
    }

    /**
     * Let the one of many subquery select from the union of one query per foreign key instead of the related table.
     * Each query of the union selects the value of its foreign key as ONE_OF_MANY_KEY column and the union is aliased
     * with the related table name without schema (see getOneOfManyUnionAlias()).
     * Info: Required by CanBeOneOfMany trait.
     *
     * @param  Builder<*>  $query
     * @param  string|null  $column
     * @param  string|null  $aggregate
     * @return void
     */
    public function addOneOfManySubQueryConstraints(Builder $query, $column = null, $aggregate = null): void
    {
        $foreignKeyQueries = [];
        foreach ($this->foreignKeys as $foreignKey) {
            $foreignKeyQuery = (clone $this->related)->newQuery()
                ->withoutGlobalScopes($this->removedScopes())
                ->select([$this->related->qualifyColumn('*'), $foreignKey . ' as ' . self::ONE_OF_MANY_KEY])
                ->whereNotNull($foreignKey);

            $foreignKeyQueries[] = $foreignKeyQuery;
            $this->oneOfManyForeignKeyQueries[] = [
                'query' => $foreignKeyQuery,
                'foreignKey' => $foreignKey,
            ];
        }

        // Global scopes are already applied to the per foreign key queries.
        $query->withoutGlobalScopes();

        // The union is built right before the query is executed, so that constraints that are added later
        // (for example eager loading constraints) are included.
        $alias = $this->getOneOfManyUnionAlias();
        $query->beforeQuery(function (QueryBuilder $query) use ($foreignKeyQueries, $alias): void {
            $union = array_shift($foreignKeyQueries)?->toBase();
            foreach ($foreignKeyQueries as $foreignKeyQuery) {
                $union?->unionAll($foreignKeyQuery->toBase());
            }

            if ($union !== null) {
                $query->fromSub($union, $alias);
            }
        });

        $query->addSelect($query->qualifyColumn(self::ONE_OF_MANY_KEY));
    }

    /**
     * Get a new one of many subquery, grouped by the given column.
     * Info: Overrides the method of the CanBeOneOfMany trait, because the subquery selects from the union of the per
     * foreign key queries (aliased with getOneOfManyUnionAlias()) instead of the related table, so its columns have
     * to be qualified with that alias.
     *
     * @param  string|string[]  $groupBy
     * @param  string|string[]|null  $columns  A single column before Laravel 10.x added composite ofMany joins
     * @param  string|null  $aggregate
     * @return Builder<*>
     */
    protected function newOneOfManySubQuery($groupBy, $columns = null, $aggregate = null)
    {
        $subQuery = (clone $this->query->getModel())
            ->setTable($this->getOneOfManyUnionAlias())
            ->newQuery()
            ->withoutGlobalScopes($this->removedScopes());

        foreach ((array) $groupBy as $group) {
            $subQuery->groupBy($subQuery->qualifyColumn($group));
        }

        $grammar = $subQuery->getQuery()->getGrammar();
        foreach (array_values((array) $columns) as $index => $column) {
            $aggregatedColumn = $grammar->wrap($subQuery->qualifyColumn($column));
            // Like in the CanBeOneOfMany trait: the columns of previous subqueries are equal within a group.
            $aggregatedColumn = $index === 0 ? $aggregate . '(' . $aggregatedColumn . ')' : 'min(' . $aggregatedColumn . ')';

            // Safe raw SQL: ofMany() only accepts MIN and MAX as aggregate and the columns are wrapped by the grammar.
            // The literal-string error of PHPStan is ignored in phpstan.neon.
            $subQuery->selectRaw($aggregatedColumn . ' as ' . $grammar->wrap($column . '_aggregate'));
        }

        $this->addOneOfManySubQueryConstraints($subQuery, null, $aggregate);

        return $subQuery;
    }

    /**
     * Get the alias of the union of the per foreign key queries in the one of many subqueries.
     * It is the related table name without schema (for example "messages" for "archive.messages"),
     * because an alias cannot be qualified.
     *
     * @return string
     */
    protected function getOneOfManyUnionAlias(): string
    {
        $segments = explode('.', $this->related->getTable());

        return end($segments);
    }

    /**
     * Add join query constraints for one of many relationships.
     * Info: Required by CanBeOneOfMany trait, the constraints are added in addOneOfManyJoinSubQuery().
     * Never called, because addOneOfManyJoinSubQuery() is overridden.
     *
     * @codeCoverageIgnore
     *
     * @param  JoinClause  $join
     * @return void
     */
    public function addOneOfManyJoinSubQueryConstraints(JoinClause $join): void
    {
    }

    /**
     * Add the join subquery to the given query on the given columns.
     * Info: Overrides the method of the CanBeOneOfMany trait, because the subqueries (unlike the relation query)
     * also have to be joined on the matched foreign key.
     *
     * @param  Builder<*>  $parent
     * @param  Builder<*>  $subQuery
     * @param  string|string[]  $on  A single column before Laravel 10.x added composite ofMany joins
     * @return void
     */
    protected function addOneOfManyJoinSubQuery(Builder $parent, Builder $subQuery, $on): void
    {
        $joinOnKey = $parent !== $this->query;

        $parent->beforeQuery(function (QueryBuilder $query) use ($parent, $subQuery, $on, $joinOnKey): void {
            $subQuery->applyBeforeQueryCallbacks();

            // The parent is either the relation query (the related table) or a one of many subquery (the union alias).
            $parentModel = $parent->getModel();

            $query->joinSub($subQuery, $this->relationName, function (JoinClause $join) use ($on, $joinOnKey, $parentModel): void {
                foreach ((array) $on as $onColumn) {
                    $join->on(
                        $this->qualifySubSelectColumn($onColumn . '_aggregate'),
                        '=',
                        $parentModel->qualifyColumn($onColumn)
                    );
                }

                if ($joinOnKey) {
                    $join->on(
                        $this->qualifySubSelectColumn(self::ONE_OF_MANY_KEY),
                        '=',
                        $parentModel->qualifyColumn(self::ONE_OF_MANY_KEY)
                    );
                }
            });
        });
    }

    /**
     * Build the model dictionary of one of many results keyed by the matched foreign key.
     *
     * @param  Collection<int, TRelatedModel>  $results
     * @return array<array-key, list<TRelatedModel>>
     */
    protected function buildOneOfManyDictionary(Collection $results): array
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $this->oneOfManyKeys !== null && isset($this->oneOfManyKeys[$result])
                ? $this->oneOfManyKeys[$result]
                : null;
            if (is_int($key) || is_string($key)) {
                $dictionary[$key][] = $result;
            }
        }

        return $dictionary;
    }

    /**
     * Guess the relationship's name via backtrace.
     * Info: Overrides the method of the CanBeOneOfMany trait, because older Laravel versions do not detect
     * the closure names of PHP 8.4+ ({closure:...}).
     *
     * @return string
     */
    protected function guessRelationship()
    {
        $relation = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['function'];

        return str_contains($relation, '{closure') ? $this->related->getTable() : $relation;
    }

    /**
     * Get the default model (see withDefault()) or null if no default is set.
     *
     * @param  TDeclaringModel  $parent
     * @return ?TRelatedModel
     */
    protected function getDefaultModelFor(Model $parent): ?Model
    {
        /** @var ?TRelatedModel $default */
        $default = $this->getDefaultFor($parent);

        return $default;
    }

    /**
     * Make a new related instance for the given model.
     * No foreign key is set, because it is ambiguous which of the foreign keys should be used.
     *
     * @param  TDeclaringModel  $parent
     * @return TRelatedModel
     */
    protected function newRelatedInstanceFor(Model $parent)
    {
        return $this->related->newInstance();
    }
}
