<?php

declare(strict_types=1);

namespace Jtech\Support;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

class Collection implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable
{
    /** @var array<int|string, mixed> */
    protected array $items = [];

    public function __construct(mixed $items = [])
    {
        if ($items instanceof self) {
            $this->items = $items->all();
        } elseif ($items instanceof Traversable) {
            $this->items = iterator_to_array($items);
        } elseif (is_array($items)) {
            $this->items = $items;
        } elseif ($items !== null) {
            $this->items = [$items];
        }
    }

    public static function make(mixed $items = []): self
    {
        return new self($items);
    }

    public function all(): array
    {
        return $this->items;
    }

    public function isEmpty(): bool
    {
        return empty($this->items);
    }

    public function isNotEmpty(): bool
    {
        return !$this->isEmpty();
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function values(): self
    {
        return new self(array_values($this->items));
    }

    public function keys(): self
    {
        return new self(array_keys($this->items));
    }

    // ---------------------------------------------------------
    // Query-like Filtering
    // ---------------------------------------------------------

    public function where(string $key, mixed $operator = null, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        return $this->filter(function ($item) use ($key, $operator, $value): bool {
            $retrieved = data_get($item, $key);

            return match ($operator) {
                '=', '==' => $retrieved == $value,
                '==='     => $retrieved === $value,
                '!=', '<>' => $retrieved != $value,
                '!=='     => $retrieved !== $value,
                '<'       => $retrieved < $value,
                '<='      => $retrieved <= $value,
                '>'       => $retrieved > $value,
                '>='      => $retrieved >= $value,
                'like'    => is_string($retrieved) && is_string($value)
                    && str_contains(strtolower($retrieved), strtolower(str_replace('%', '', $value))),
                default   => $retrieved == $value,
            };
        })->values();
    }

    public function whereIn(string $key, array $values, bool $strict = false): self
    {
        return $this->filter(
            fn($item) => in_array(data_get($item, $key), $values, $strict)
        )->values();
    }

    public function whereNotIn(string $key, array $values, bool $strict = false): self
    {
        return $this->filter(
            fn($item) => !in_array(data_get($item, $key), $values, $strict)
        )->values();
    }

    public function whereNull(string $key): self
    {
        return $this->filter(fn($item) => data_get($item, $key) === null)->values();
    }

    public function whereNotNull(string $key): self
    {
        return $this->filter(fn($item) => data_get($item, $key) !== null)->values();
    }

    public function filter(?callable $callback = null): self
    {
        if ($callback === null) {
            return new self(array_filter($this->items));
        }

        return new self(array_filter($this->items, $callback, ARRAY_FILTER_USE_BOTH));
    }

    public function reject(callable $callback): self
    {
        return $this->filter(fn($item, $key) => !$callback($item, $key));
    }

    // ---------------------------------------------------------
    // Transform & Grouping
    // ---------------------------------------------------------

    public function map(callable $callback): self
    {
        $keys = array_keys($this->items);
        $items = array_map($callback, $this->items, $keys);

        return new self(array_combine($keys, $items) ?: []);
    }

    public function pluck(string $value, ?string $key = null): self
    {
        return new self(Arr::pluck($this->items, $value, $key));
    }

    public function only(string|array $keys): self
    {
        $keys = (array) $keys;

        return $this->map(function ($item) use ($keys) {
            if (is_array($item)) {
                return Arr::only($item, $keys);
            }
            if (is_object($item) && method_exists($item, 'toArray')) {
                return Arr::only($item->toArray(), $keys);
            }
            return $item;
        });
    }

    public function groupBy(string|callable $groupBy): self
    {
        $results = [];

        foreach ($this->items as $key => $item) {
            $groupKey = is_callable($groupBy) ? $groupBy($item, $key) : data_get($item, $groupBy);
            $groupKey = (string) ($groupKey ?? '');
            $results[$groupKey][] = $item;
        }

        return new self(array_map(fn($group) => new self($group), $results));
    }

    public function keyBy(string|callable $keyBy): self
    {
        $results = [];

        foreach ($this->items as $key => $item) {
            $resolvedKey = is_callable($keyBy) ? $keyBy($item, $key) : data_get($item, $keyBy);
            $results[$resolvedKey] = $item;
        }

        return new self($results);
    }

    public function unique(string|callable|null $key = null): self
    {
        if ($key === null) {
            return new self(array_values(array_unique($this->items, SORT_REGULAR)));
        }

        $exists = [];

        return $this->filter(function ($item, $index) use ($key, &$exists): bool {
            $id = is_callable($key) ? $key($item, $index) : data_get($item, $key);
            if (in_array($id, $exists, true)) {
                return false;
            }
            $exists[] = $id;
            return true;
        })->values();
    }

    // ---------------------------------------------------------
    // Sorting & Slicing
    // ---------------------------------------------------------

    public function sortBy(string|callable $callback, bool $descending = false): self
    {
        $results = [];

        foreach ($this->items as $key => $item) {
            $results[$key] = is_callable($callback)
                ? $callback($item, $key)
                : data_get($item, $callback);
        }

        $descending ? arsort($results) : asort($results);

        foreach (array_keys($results) as $key) {
            $results[$key] = $this->items[$key];
        }

        return new self(array_values($results));
    }

    public function sortByDesc(string|callable $callback): self
    {
        return $this->sortBy($callback, true);
    }

    public function take(int $limit): self
    {
        if ($limit < 0) {
            return new self(array_slice($this->items, $limit));
        }

        return new self(array_slice($this->items, 0, $limit));
    }

    public function skip(int $count): self
    {
        return new self(array_slice($this->items, $count));
    }

    // ---------------------------------------------------------
    // Single Item & Aggregates
    // ---------------------------------------------------------

    public function first(?callable $callback = null, mixed $default = null): mixed
    {
        return Arr::first($this->items, $callback, $default);
    }

    public function last(?callable $callback = null, mixed $default = null): mixed
    {
        return Arr::last($this->items, $callback, $default);
    }

    public function sum(string|callable|null $callback = null): float|int
    {
        if ($callback === null) {
            return array_sum($this->items);
        }

        $total = 0;
        foreach ($this->items as $key => $item) {
            $total += is_callable($callback) ? $callback($item, $key) : data_get($item, $callback, 0);
        }

        return $total;
    }

    public function avg(string|callable|null $callback = null): float|int|null
    {
        $count = $this->count();
        if ($count === 0) {
            return null;
        }

        return $this->sum($callback) / $count;
    }

    // ---------------------------------------------------------
    // Serialization & Interfaces
    // ---------------------------------------------------------

    public function toArray(): array
    {
        return array_map(function ($value) {
            if ($value instanceof self) {
                return $value->toArray();
            }
            if (is_object($value) && method_exists($value, 'toArray')) {
                return $value->toArray();
            }
            return $value;
        }, $this->items);
    }

    public function toJson(int $options = 0): string
    {
        return (string) json_encode($this->jsonSerialize(), $options);
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->items);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->items[$offset]);
    }

    /**
     * Memecah collection menjadi beberapa potongan (sub-collection) berukuran $size.
     */
    public function chunk(int $size, bool $preserveKeys = false): self
    {
        if ($size <= 0) {
            return new self();
        }

        $chunks = [];
        foreach (array_chunk($this->items, $size, $preserveKeys) as $chunk) {
            $chunks[] = new self($chunk);
        }

        return new self($chunks);
    }

    /**
     * Mem-paginate collection dengan format standar yang kompatibel dengan Response::paginateResponse().
     *
     * @return array{data: array, current_page: int, per_page: int, total: int, last_page: int}
     */
    public function paginate(int|string $perPage = 15, int|string $page = 1): array
    {
        $perPage = max(1, (int) $perPage);
        $page    = max(1, (int) $page);
        $total   = $this->count();
        $offset  = ($page - 1) * $perPage;

        $items = array_slice($this->items, $offset, $perPage);

        return [
            'data'         => (new self($items))->values()->toArray(),
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $total,
            'last_page'    => max(1, (int) ceil($total / $perPage)),
        ];
    }
}
