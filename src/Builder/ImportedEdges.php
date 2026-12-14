<?php

declare(strict_types=1);

namespace PhpGraph\Builder;

use PhpGraph\Graph\Confidence;
use PhpGraph\Graph\Edge;
use PhpGraph\Graph\Graph;
use PhpGraph\Graph\Relation;
use PhpGraph\Values;

/**
 * Edges a script of the project writes, for the links resolved by name at run time that phpgraph cannot read (a view
 * rendered by name, a service taken from a registry by key): JSON files listed under `edges` in phpgraph.yaml, `{"edges": [...]}`, each edge
 * as in graph.json: `source`, `target`, `relation`, and optionally `confidence` (EXTRACTED by default), `lines`, `via`,
 * and `file`, the file the relation is written in: its names are then read as code of that file reads them, the
 * class of its own service first in a multi-service repository, and in any case spelled as declared.
 *
 * A file may also assign files to a service (see services()).
 *
 * Read, never run: the edges join nodes the graph already has, an edge to an unknown node is left out and reported.
 */
final class ImportedEdges
{
    private const REPORTED = 10;

    /** @var array<string, array<mixed>|null> file => what it holds, null when it is missing or not valid JSON */
    private array $data = [];

    private int $assigned = 0;

    /** @var list<string> */
    private array $skipped = [];

    /**
     * @param list<string> $files paths relative to the root
     */
    public function __construct(private readonly string $root = '', private readonly array $files = [])
    {
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($root . '/' . $file), true);
            $this->data[$file] = \is_array($data) && (\is_array($data['edges'] ?? null) || \is_array($data['services'] ?? null)) ? $data : null;
        }
    }

    /**
     * @return array<string, mixed> file => the services it assigns, as written
     */
    public function assignments(): array
    {
        return array_map(static fn (?array $data): mixed => $data['services'] ?? null, $this->data);
    }

    /**
     * The services the files assign to files, `{"services": {"tests/Api/OrderTest.php": "services/api"}}`: test code
     * kept apart from the service it runs in, read as that service's code. Only in a repository of several services,
     * and only to one of them.
     */
    public function services(ServiceMap $services): ServiceMap
    {
        $assigned = [];
        foreach ($this->data as $file => $data) {
            foreach (\is_array($data['services'] ?? null) ? $data['services'] : [] as $path => $service) {
                if (!\is_string($service) || !\in_array($service, $services->names(), true)) {
                    $this->skipped[] = \sprintf('%s: %s: no service "%s"', $file, $path, Values::text($service));
                    continue;
                }
                $assigned[(string) $path] = $service;
            }
        }
        $this->assigned = \count($assigned);

        return $services->withFiles($assigned);
    }

    public function resolve(Graph $graph, NameCanonicalizer $names = new NameCanonicalizer(), ?ServiceMap $services = null): ImportedEdgeStats
    {
        $services ??= ServiceMap::single();
        $read = 0;
        $added = 0;
        $known = 0;
        /** @var array<string, true> $imported */
        $imported = [];
        $skipped = $this->skipped;
        $unreadable = [];
        foreach ($this->files as $file) {
            $data = $this->data[$file] ?? null;
            if ($data === null) {
                $unreadable[] = $file;
                continue;
            }
            ++$read;
            foreach (\is_array($data['edges'] ?? null) ? $data['edges'] : [] as $index => $entry) {
                $edge = \is_array($entry) ? $this->edge($entry, $file, $names, $services) : 'not a map';
                if (\is_string($edge)) {
                    $skipped[] = \sprintf('%s#%s: %s', $file, $index, $edge);
                    continue;
                }
                if (!$graph->hasNode($edge->source) || !$graph->hasNode($edge->target)) {
                    $skipped[] = \sprintf('%s#%s: %s not in the graph', $file, $index, $graph->hasNode($edge->source) ? $edge->target : $edge->source);
                    continue;
                }
                if ($edge->source === $edge->target) {
                    $skipped[] = \sprintf('%s#%s: %s to itself', $file, $index, $edge->source);
                    continue;
                }
                // An edge the code already shows is kept as found: the parser's edge is shared with the build state
                // reused by the next build. An edge imported twice gathers its lines.
                $key = $edge->key();
                if ($graph->hasEdge($key) && !isset($imported[$key])) {
                    ++$known;
                    continue;
                }
                if (!isset($imported[$key])) {
                    ++$added;
                }
                $imported[$key] = true;
                $graph->addEdge($edge);
            }
        }

        return new ImportedEdgeStats($read, $added, \count($skipped), \array_slice($skipped, 0, self::REPORTED), $unreadable, $this->assigned, $known);
    }

    /**
     * @param array<mixed> $entry
     *
     * @return Edge|string the edge, or why it is not one
     */
    private function edge(array $entry, string $file, NameCanonicalizer $names, ServiceMap $services): Edge|string
    {
        $source = ltrim(Values::text($entry['source'] ?? null), '\\');
        $target = ltrim(Values::text($entry['target'] ?? null), '\\');
        if ($source === '' || $target === '') {
            return 'source and target are required';
        }
        $written = Values::text($entry['file'] ?? null);
        $service = $written === '' ? '' : $services->serviceOf($written);
        $source = self::opaque($source) ? $source : $names->canonical($source, $service);
        $target = self::opaque($target) ? $target : $names->canonical($target, $service);
        $relation = Relation::tryFrom(Values::text($entry['relation'] ?? null));
        if ($relation === null) {
            return \sprintf('unknown relation "%s"', Values::text($entry['relation'] ?? null));
        }
        $confidence = Confidence::tryFrom(Values::text($entry['confidence'] ?? Confidence::Extracted->value));
        if ($confidence === null) {
            return \sprintf('unknown confidence "%s"', Values::text($entry['confidence'] ?? null));
        }
        $via = Values::text($entry['via'] ?? null);

        return new Edge($source, $target, $relation, $confidence, Values::text($entry['lines'] ?? null), $via !== '' ? $via : 'edges ' . $file);
    }

    /**
     * A route or an operation: its id is taken as written, `GET /Foo` and `GET /foo` being two routes.
     */
    private static function opaque(string $id): bool
    {
        return preg_match('{^([^@]+@)?(route|operation):}', $id) === 1;
    }
}
