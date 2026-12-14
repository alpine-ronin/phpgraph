<?php

declare(strict_types=1);

namespace PhpGraph\Project;

use PhpGraph\Builder\ActionMapping;
use PhpGraph\Builder\SourceFiles;
use PhpGraph\Project\Rules\RuleSet;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The optional phpgraph.yaml at the project root: the conventions phpgraph cannot detect, the same for every
 * framework.
 *
 *     services:            # the services of a multi-service repository, instead of detecting them
 *       - services/billing
 *       - services/shipping
 *     actions:             # routing files of the project's own making: see ActionMapping
 *       - file: Framework/actions.xml
 *         controller_file: '{dir}/control/{name}CTRL.php'
 *     rules:               # the project's own rules, checked by `phpgraph check`: see Rules\RuleSet
 *       dependencies: [...]
 *     include:             # paths read although .gitignore ignores them: generated code the project calls
 *       - lib/model/om
 *     edges:               # edges a tool of the project writes: see Builder\ImportedEdges
 *       - var/phpgraph/actions.json
 */
final readonly class ProjectConfig
{
    /**
     * @param list<string>|null   $services service directories relative to the root, null to detect them
     * @param list<ActionMapping> $actions  routing files mapping action codes to controller methods
     * @param list<string>        $include  paths relative to the root read although .gitignore ignores them
     * @param list<string>        $edges    JSON files of edges relative to the root, added to the graph
     */
    public function __construct(public ?array $services = null, public array $actions = [], public RuleSet $rules = new RuleSet(), public array $include = [], public array $edges = [])
    {
    }

    public static function load(string $root): self
    {
        $path = $root . '/' . SourceFiles::CONFIG;
        if (!is_file($path)) {
            return new self();
        }

        try {
            $data = Yaml::parseFile($path);
        } catch (ParseException $exception) {
            throw new \RuntimeException(sprintf('%s is not valid YAML: %s', SourceFiles::CONFIG, $exception->getMessage()), 0, $exception);
        }
        if ($data === null) {
            return new self();
        }
        if (!\is_array($data)) {
            throw new \RuntimeException(sprintf('%s must be a map of settings.', SourceFiles::CONFIG));
        }

        $unknown = array_diff(array_keys($data), ['services', 'actions', 'rules', 'include', 'edges']);
        if ($unknown !== []) {
            throw new \RuntimeException(sprintf('%s: unknown setting "%s". Known: services, actions, rules, include, edges.', SourceFiles::CONFIG, implode('", "', $unknown)));
        }

        $services = $data['services'] ?? null;
        if ($services !== null && (!\is_array($services) || array_filter($services, static fn (mixed $service): bool => !\is_string($service)) !== [])) {
            throw new \RuntimeException(sprintf('%s: services must be a list of directories.', SourceFiles::CONFIG));
        }

        $actions = $data['actions'] ?? [];
        if (!\is_array($actions) || array_filter($actions, static fn (mixed $entry): bool => !\is_array($entry)) !== []) {
            throw new \RuntimeException(sprintf('%s: actions must be a list of routing files, each a map (file, controller_file...).', SourceFiles::CONFIG));
        }

        $include = self::paths($data['include'] ?? [], 'include');
        $edges = self::paths($data['edges'] ?? [], 'edges');

        /** @var array<string>|null $services */
        return new self(
            $services === null ? null : array_values($services),
            array_values(array_map(static fn (array $entry): ActionMapping => ActionMapping::fromArray($entry, SourceFiles::CONFIG), array_filter($actions, 'is_array'))),
            RuleSet::fromArray($data['rules'] ?? null, SourceFiles::CONFIG),
            $include,
            $edges,
        );
    }

    /**
     * @return list<string>
     */
    private static function paths(mixed $paths, string $key): array
    {
        $normalized = [];
        foreach (\is_array($paths) ? $paths : [null] as $path) {
            // Inside the project on every system: not absolute (`/x`, `\x`, `C:x`), no `..` between either separator.
            $parts = \is_string($path) && preg_match('{^([/\\\\]|[a-z]:)}i', $path) !== 1 ? array_diff(preg_split('{[/\\\\]}', $path) ?: [], ['', '.']) : [];
            if ($parts === [] || \in_array('..', $parts, true)) {
                throw new \RuntimeException(sprintf('%s: %s must be a list of paths inside the project, relative to its root.', SourceFiles::CONFIG, $key));
            }
            $normalized[] = implode('/', $parts);
        }

        return $normalized;
    }
}
