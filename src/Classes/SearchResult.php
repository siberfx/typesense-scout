<?php

namespace Siberfx\Typesense\Classes;

use ArrayAccess;
use Countable;
use LogicException;

/**
 * Typed view of a Typesense search response. Array access still reads the raw
 * response (`$result['found']`), so it can replace an array in existing code.
 *
 * @implements ArrayAccess<string, mixed>
 */
final class SearchResult implements ArrayAccess, Countable
{
    /**
     * @param  list<array>  $hits
     * @param  list<array>  $groupedHits
     * @param  list<array>  $facetCounts
     */
    public function __construct(
        public readonly int $found,
        public readonly int $outOf,
        public readonly int $page,
        public readonly int $searchTimeMs,
        public readonly array $hits,
        public readonly array $groupedHits,
        public readonly array $facetCounts,
        private readonly array $raw,
    ) {}

    public static function fromArray(array $response): self
    {
        return new self(
            (int) ($response['found'] ?? 0),
            (int) ($response['out_of'] ?? 0),
            (int) ($response['page'] ?? 1),
            (int) ($response['search_time_ms'] ?? 0),
            array_values($response['hits'] ?? []),
            array_values($response['grouped_hits'] ?? []),
            array_values($response['facet_counts'] ?? []),
            $response,
        );
    }

    /**
     * The matched documents, in result order. For grouped results, the first
     * hit of each group.
     *
     * @return list<array>
     */
    public function documents(): array
    {
        $hits = $this->groupedHits !== []
            ? array_map(static fn (array $group): array => $group['hits'][0] ?? [], $this->groupedHits)
            : $this->hits;

        return array_values(array_filter(array_map(static fn (array $hit): ?array => $hit['document'] ?? null, $hits)));
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (array $document): string => (string) ($document['id'] ?? ''), $this->documents());
    }

    /**
     * Facet values and counts for one field, e.g. ['red' => 4, 'blue' => 2].
     *
     * @return array<string, int>
     */
    public function facet(string $field): array
    {
        foreach ($this->facetCounts as $facet) {
            if (($facet['field_name'] ?? null) === $field) {
                $counts = [];
                foreach ($facet['counts'] ?? [] as $count) {
                    $counts[(string) ($count['value'] ?? '')] = (int) ($count['count'] ?? 0);
                }

                return $counts;
            }
        }

        return [];
    }

    public function isEmpty(): bool
    {
        return $this->found === 0;
    }

    /** Number of hits (or groups) in this page. */
    public function count(): int
    {
        return $this->groupedHits !== [] ? count($this->groupedHits) : count($this->hits);
    }

    public function toArray(): array
    {
        return $this->raw;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->raw[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->raw[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('A search result is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('A search result is read-only.');
    }
}
