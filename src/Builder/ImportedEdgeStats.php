<?php

declare(strict_types=1);

namespace PhpGraph\Builder;

use PhpGraph\Values;

/**
 * The edges read from the files phpgraph.yaml lists under `edges` (ImportedEdges): how many joined the graph.
 */
final readonly class ImportedEdgeStats
{
    /**
     * @param int          $files        files read
     * @param int          $edges        edges added to the graph
     * @param int          $skippedCount edges left out: an end not in the graph, an edge to itself, an unknown relation or confidence
     * @param list<string> $skipped      the first of them, with why
     * @param list<string> $unreadable   listed files missing or not valid JSON
     * @param int          $assigned     files assigned to a service
     * @param int          $known        edges the graph had already, from the code
     */
    public function __construct(
        public int $files = 0,
        public int $edges = 0,
        public int $skippedCount = 0,
        public array $skipped = [],
        public array $unreadable = [],
        public int $assigned = 0,
        public int $known = 0,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->files === 0 && $this->unreadable === [];
    }

    /**
     * @param array<mixed> $data as written by toArray()
     */
    public static function fromArray(array $data): self
    {
        $strings = static fn (string $key): array => array_values(array_filter(\is_array($data[$key] ?? null) ? $data[$key] : [], 'is_string'));

        return new self(
            Values::number($data['files'] ?? 0),
            Values::number($data['edges'] ?? 0),
            Values::number($data['skippedCount'] ?? 0),
            $strings('skipped'),
            $strings('unreadable'),
            Values::number($data['assigned'] ?? 0),
            Values::number($data['known'] ?? 0),
        );
    }

    /**
     * @return array{files: int, edges: int, skippedCount: int, skipped: list<string>, unreadable: list<string>, assigned: int, known: int}
     */
    public function toArray(): array
    {
        return [
            'files' => $this->files,
            'edges' => $this->edges,
            'skippedCount' => $this->skippedCount,
            'skipped' => $this->skipped,
            'unreadable' => $this->unreadable,
            'assigned' => $this->assigned,
            'known' => $this->known,
        ];
    }
}
