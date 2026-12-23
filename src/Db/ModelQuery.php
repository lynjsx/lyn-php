<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;
use InvalidArgumentException;
use Lyn\Runtime\RpcError;

/**
 * Typed fluent query builder for Lyn ORM Models.
 * Wraps Lyn\Db\Query, hydrates Model instances, applies soft-delete scopes, and batch eager-loads relations.
 *
 * @template TModel of Model
 */
final class ModelQuery
{
    private Query $query;

    /** @var list<string> */
    private array $eagerLoad = [];

    private bool $includeTrashed = false;
    private bool $onlyTrashed = false;

    /**
     * @param class-string<TModel> $modelClass
     */
    public function __construct(
        private readonly string $modelClass,
    ) {
        $this->query = Db::table($modelClass::tableName(), $modelClass::connectionForClass());
    }

    /** @param string|list<string> $columns */
    public function select(string|array ...$columns): self
    {
        $clone = clone $this;
        $clone->query = $this->query->select(...$columns);
        return $clone;
    }

    public function distinct(): self
    {
        $clone = clone $this;
        $clone->query = $this->query->distinct();
        return $clone;
    }

    public function where(string|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        $clone = clone $this;
        $clone->query = func_num_args() === 2
            ? $this->query->where($column, $operator)
            : $this->query->where($column, $operator, $value);
        return $clone;
    }

    public function orWhere(string|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        $clone = clone $this;
        $clone->query = func_num_args() === 2
            ? $this->query->orWhere($column, $operator)
            : $this->query->orWhere($column, $operator, $value);
        return $clone;
    }

    /** @param list<mixed> $values */
    public function whereIn(string $column, array $values): self
    {
        $clone = clone $this;
        $clone->query = $this->query->whereIn($column, $values);
        return $clone;
    }

    /** @param list<mixed> $values */
    public function whereNotIn(string $column, array $values): self
    {
        $clone = clone $this;
        $clone->query = $this->query->whereNotIn($column, $values);
        return $clone;
    }

    public function whereNull(string $column): self
    {
        $clone = clone $this;
        $clone->query = $this->query->whereNull($column);
        return $clone;
    }

    public function whereNotNull(string $column): self
    {
        $clone = clone $this;
        $clone->query = $this->query->whereNotNull($column);
        return $clone;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $clone = clone $this;
        $clone->query = $this->query->orderBy($column, $direction);
        return $clone;
    }

    public function latest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'DESC');
    }

    public function oldest(string $column = 'created_at'): self
    {
        return $this->orderBy($column, 'ASC');
    }

    public function limit(int $limit): self
    {
        $clone = clone $this;
        $clone->query = $this->query->limit($limit);
        return $clone;
    }

    public function offset(int $offset): self
    {
        $clone = clone $this;
        $clone->query = $this->query->offset($offset);
        return $clone;
    }

    /**
     * Eager-loads one or more relations (supports nested dot notation: 'posts.comments').
     */
    public function with(string ...$relations): self
    {
        $clone = clone $this;
        foreach ($relations as $rel) {
            if (!in_array($rel, $clone->eagerLoad, true)) {
                $clone->eagerLoad[] = $rel;
            }
        }
        return $clone;
    }

    /** Includes soft-deleted records in results. */
    public function withTrashed(): self
    {
        $clone = clone $this;
        $clone->includeTrashed = true;
        $clone->onlyTrashed = false;
        return $clone;
    }

    /** Returns only soft-deleted records. */
    public function onlyTrashed(): self
    {
        $clone = clone $this;
        $clone->onlyTrashed = true;
        $clone->includeTrashed = false;
        return $clone;
    }

    /**
     * Executes the query, hydrates Model instances, and batch-loads eager relations.
     *
     * @return list<TModel>
     */
    public function get(): array
    {
        $rows = $this->scopedQuery()->get();
        /** @var list<TModel> $models */
        $models = array_map(
            fn (array $row): Model => ($this->modelClass)::hydrate($row),
            $rows,
        );

        if ($models !== [] && $this->eagerLoad !== []) {
            $this->runEagerLoads($models);
        }

        return $models;
    }

    /** @return TModel|null */
    public function first(): ?Model
    {
        $models = $this->limit(1)->get();
        return $models[0] ?? null;
    }

    /**
     * @return TModel
     * @throws RpcError 404 when no matching record exists
     */
    public function firstOrFail(): Model
    {
        $found = $this->first();
        if ($found === null) {
            throw new RpcError($this->shortClassName() . ' not found', 404);
        }
        return $found;
    }

    /** @return TModel|null */
    public function find(int|string $id): ?Model
    {
        return $this->where(($this->modelClass)::primaryKeyName(), $id)->first();
    }

    /**
     * @return TModel
     * @throws RpcError 404 when record is not found
     */
    public function findOrFail(int|string $id): Model
    {
        $found = $this->find($id);
        if ($found === null) {
            throw new RpcError($this->shortClassName() . ' not found', 404);
        }
        return $found;
    }

    public function count(string $column = '*'): int
    {
        return $this->scopedQuery()->count($column);
    }

    public function exists(): bool
    {
        return $this->scopedQuery()->exists();
    }

    public function value(string $column): mixed
    {
        return $this->scopedQuery()->value($column);
    }

    /** @return array<int|string, mixed> */
    public function pluck(string $column, ?string $keyColumn = null): array
    {
        return $this->scopedQuery()->pluck($column, $keyColumn);
    }

    /**
     * Paginates hydrated models (with eager loads applied).
     *
     * @return array{items: list<TModel>, total: int, page: int, perPage: int, lastPage: int, hasMore: bool}
     */
    public function paginate(int $perPage = 15, int $page = 1): array
    {
        $perPage = max(1, min(1000, $perPage));
        // A page past PHP_INT_MAX / perPage would overflow the offset to a float (a TypeError), e.g. ?page=9223372036854775807
        $page = max(1, min($page, intdiv(PHP_INT_MAX, $perPage)));
        $total = $this->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $items = $this->limit($perPage)->offset(($page - 1) * $perPage)->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'lastPage' => $lastPage,
            'hasMore' => $page < $lastPage,
        ];
    }

    /** @param array<string, mixed> $values */
    public function update(array $values): int
    {
        return $this->scopedQuery()->update($values);
    }

    /** Soft-deletes matching records if the model uses soft deletes, otherwise deletes permanently. */
    public function delete(): int
    {
        if (($this->modelClass)::usesSoftDeletes()) {
            return $this->scopedQuery()->update([
                ($this->modelClass)::deletedAtColumn() => gmdate('Y-m-d H:i:s'),
            ]);
        }
        return $this->scopedQuery()->delete();
    }

    /** Permanently deletes matching records, in the trash or not; after onlyTrashed() only those in the trash. */
    public function forceDelete(): int
    {
        return ($this->onlyTrashed ? $this->scopedQuery() : $this->query)->delete();
    }

    private function scopedQuery(): Query
    {
        if (!($this->modelClass)::usesSoftDeletes()) {
            return $this->query;
        }
        $col = ($this->modelClass)::deletedAtColumn();
        if ($this->onlyTrashed) {
            return $this->query->together()->whereNotNull($col);
        }
        if ($this->includeTrashed) {
            return $this->query;
        }
        return $this->query->together()->whereNull($col);
    }

    /** @param list<TModel> $models */
    private function runEagerLoads(array $models): void
    {
        // Group top-level relation => list of nested sub-relations
        $grouped = [];
        foreach ($this->eagerLoad as $path) {
            $dot = strpos($path, '.');
            if ($dot === false) {
                $grouped[$path] ??= [];
            } else {
                $top = substr($path, 0, $dot);
                $rest = substr($path, $dot + 1);
                $grouped[$top][] = $rest;
            }
        }

        $sample = $models[0];
        foreach ($grouped as $name => $nested) {
            // Checked before calling: with() names can come from a request (?include=), and calling first
            // would let 'delete' delete the row before the type check below
            if (!($this->modelClass)::isRelationMethod($name)) {
                throw new InvalidArgumentException("Unknown relation '{$name}' on {$this->modelClass}: relation methods must declare a " . Relation::class . ' return type');
            }
            $relation = $sample->{$name}();
            if (!$relation instanceof Relation) {
                throw new InvalidArgumentException("Method {$this->modelClass}::{$name}() must return a " . Relation::class);
            }
            $relation->eagerLoad($models, $name, $nested);
        }
    }

    private function shortClassName(): string
    {
        $pos = strrpos($this->modelClass, '\\');
        return $pos === false ? $this->modelClass : substr($this->modelClass, $pos + 1);
    }
}
