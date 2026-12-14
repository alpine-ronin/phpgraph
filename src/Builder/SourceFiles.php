<?php

declare(strict_types=1);

namespace PhpGraph\Builder;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The files a build reads, and a fingerprint telling whether any of them changed since.
 */
final class SourceFiles
{
    public const DEFAULT_EXCLUDES = ['vendor', 'node_modules', 'var', '.git', 'phpgraph-out'];

    public const CONFIG = 'phpgraph.yaml';

    /** @var array<string, bool> path => whether it is an OpenAPI document, read once */
    private static array $openApi = [];

    /**
     * The extensions of the source files in other languages, by language.
     */
    private const LANGUAGES = [
        'ts' => 'TypeScript', 'tsx' => 'TypeScript', 'js' => 'JavaScript', 'jsx' => 'JavaScript', 'mjs' => 'JavaScript',
        'cjs' => 'JavaScript', 'vue' => 'Vue', 'svelte' => 'Svelte', 'java' => 'Java', 'kt' => 'Kotlin', 'kts' => 'Kotlin',
        'go' => 'Go', 'py' => 'Python', 'rb' => 'Ruby', 'cs' => 'C#', 'rs' => 'Rust', 'swift' => 'Swift', 'scala' => 'Scala',
        'dart' => 'Dart', 'ex' => 'Elixir', 'exs' => 'Elixir', 'c' => 'C', 'cpp' => 'C++', 'cc' => 'C++',
    ];

    /**
     * PHP sources, the composer.json files locating vendor/ directories, the YAML routing files (Symfony): those whose
     * path mentions routes or routing, and the YAML and XML files of a config directory, where Symfony declares its
     * services; the API schemas: OpenAPI (Swagger) documents in YAML or JSON, and protobuf files.
     *
     * @param list<string> $excludePatterns
     * @param list<string> $include         paths read although .gitignore ignores them
     */
    private static function finder(string $root, array $excludePatterns = [], array $include = []): Finder
    {
        $gitignore = new ProjectGitignore($root, $include);
        $finder = Finder::create()
            ->files()
            ->in($root)
            ->name('*.php')
            ->name('composer.json')
            ->name('*.yaml')
            ->name('*.yml')
            ->name('*.xml')
            ->name('*.json')
            ->name('*.proto')
            ->notName('*.blade.php')
            ->exclude(self::DEFAULT_EXCLUDES)
            // The project's own .gitignore rules, not those of a repository above it (see ProjectGitignore).
            ->filter(static fn (SplFileInfo $file): bool => !$gitignore->isIgnored($file->getPathname()))
            ->filter(static function (SplFileInfo $file): bool {
                $name = $file->getFilename();
                if (str_ends_with($name, '.json')) {
                    return $name === 'composer.json' || self::isOpenApi($file->getPathname());
                }

                return !self::isConfiguration($name)
                    || self::isRouting($file->getRelativePathname())
                    || self::isInConfigDirectory($file->getRelativePathname())
                    || self::isOpenApi($file->getPathname());
            });

        foreach ($excludePatterns as $pattern) {
            $finder->notPath($pattern);
        }

        return $finder;
    }

    /**
     * The files a build reads (see finder()) and the composer.lock files, in the order of their paths: listed once for
     * the fingerprint and the build.
     *
     * @param list<string> $excludePatterns
     * @param list<string> $include
     *
     * @return list<SplFileInfo>
     */
    public static function files(string $root, array $excludePatterns = [], array $include = []): array
    {
        return self::sorted(self::finder($root, $excludePatterns, $include)->name('composer.lock'));
    }

    /**
     * In the order of sortByName(), by real path (a symlinked file where it points: the first declaration wins), each
     * path resolved once: sortByName() resolves both files at each comparison, a third of the listing.
     *
     * @return list<SplFileInfo>
     */
    private static function sorted(Finder $finder): array
    {
        $files = iterator_to_array($finder);
        $paths = array_map(static fn (SplFileInfo $file): string => $file->getRealPath() ?: $file->getPathname(), $files);
        asort($paths, \SORT_STRING);

        return array_map(static fn (string $key): SplFileInfo => $files[$key], array_keys($paths));
    }

    /**
     * The source files of other languages the project holds, by language, most first: what the graph does not see.
     * Built and minified files and the project's ignored files are left out.
     *
     * @param list<string> $excludePatterns
     * @param list<string> $include
     *
     * @return array<string, int> language => files
     */
    public static function otherLanguages(string $root, array $excludePatterns = [], array $include = []): array
    {
        $gitignore = new ProjectGitignore($root, $include);
        $finder = Finder::create()
            ->files()
            ->in($root)
            ->name(array_map(static fn (string $extension): string => '*.' . $extension, array_keys(self::LANGUAGES)))
            ->notName(['*.min.js', '*.d.ts'])
            ->exclude([...self::DEFAULT_EXCLUDES, 'dist', 'build', 'target', 'coverage', 'bower_components'])
            ->filter(static fn (SplFileInfo $file): bool => !$gitignore->isIgnored($file->getPathname()));
        foreach ($excludePatterns as $pattern) {
            $finder->notPath($pattern);
        }

        $languages = [];
        foreach ($finder as $file) {
            $language = self::LANGUAGES[strtolower($file->getExtension())] ?? null;
            if ($language !== null) {
                $languages[$language] = ($languages[$language] ?? 0) + 1;
            }
        }
        arsort($languages);

        return $languages;
    }

    /**
     * PHP files of the directory, outside the default exclusions, whatever .gitignore and the exclude patterns say:
     * when a build reads none of them, the graph is empty because of those rules, not because there is no code.
     */
    public static function countPhpFiles(string $root): int
    {
        return Finder::create()->files()->in($root)->name('*.php')->exclude(self::DEFAULT_EXCLUDES)->ignoreDotFiles(false)->count();
    }

    /**
     * An OpenAPI or Swagger document: a YAML or JSON file starting with its `openapi` or `swagger` key.
     */
    public static function isOpenApi(string $path): bool
    {
        if (!isset(self::$openApi[$path])) {
            $head = @file_get_contents($path, false, null, 0, 4096);
            self::$openApi[$path] = \is_string($head) && preg_match('/^[\s{]*["\']?(openapi|swagger)["\']?\s*:/m', $head) === 1;
        }

        return self::$openApi[$path];
    }

    public static function isYaml(string $name): bool
    {
        return str_ends_with($name, '.yaml') || str_ends_with($name, '.yml');
    }

    /**
     * A YAML or XML file: routing or container configuration, read by the builder.
     */
    public static function isConfiguration(string $name): bool
    {
        return self::isYaml($name) || str_ends_with($name, '.xml');
    }

    public static function isRouting(string $relativePath): bool
    {
        return stripos($relativePath, 'rout') !== false;
    }

    private static function isInConfigDirectory(string $relativePath): bool
    {
        return preg_match('#(^|/)config/#i', str_replace('\\', '/', $relativePath)) === 1;
    }

    /**
     * Path, modification time and size of every source file, of the composer.lock files and of the installed
     * dependencies: changes when a file is added, removed, edited, or when dependencies are updated.
     *
     * @param list<string>        $excludePatterns
     * @param list<ActionMapping>    $actions the routing files of phpgraph.yaml and the files quoting their codes, read too
     * @param list<SplFileInfo>|null $files   listed by files(), when the caller has them already
     * @param list<string>           $include paths read although .gitignore ignores them
     * @param list<string>           $edgeFiles the JSON files of edges of phpgraph.yaml
     */
    public static function fingerprint(string $root, array $excludePatterns = [], array $actions = [], ?array $files = null, array $include = [], array $edgeFiles = []): string
    {
        $hash = hash_init('xxh128');
        $config = $root . '/' . self::CONFIG;
        hash_update($hash, self::CONFIG . ':' . (@filemtime($config) ?: 0) . ':' . (@filesize($config) ?: 0) . "\n");
        foreach ($edgeFiles as $file) {
            // Their content: a script rewrites them within the same second, often at the same size.
            hash_update($hash, $file . ':' . (@hash_file('xxh128', $root . '/' . $file) ?: '') . "\n");
        }
        $extensions = [];
        foreach ($actions as $mapping) {
            hash_update($hash, $mapping->file . ':' . (@filemtime($root . '/' . $mapping->file) ?: 0) . ':' . (@filesize($root . '/' . $mapping->file) ?: 0) . "\n");
            foreach ($mapping->citedIn as $extension) {
                $extensions['*.' . $extension] = true;
            }
        }
        if ($extensions !== []) {
            $gitignore = new ProjectGitignore($root, $include);
            $finder = Finder::create()->files()->in($root)->name(array_keys($extensions))->exclude(self::DEFAULT_EXCLUDES)
                ->filter(static fn (SplFileInfo $file): bool => !$gitignore->isIgnored($file->getPathname()));
            foreach ($excludePatterns as $pattern) {
                $finder->notPath($pattern);
            }
            foreach (self::sorted($finder) as $file) {
                hash_update($hash, $file->getRelativePathname() . ':' . $file->getMTime() . ':' . $file->getSize() . "\n");
            }
        }

        foreach ($files ?? self::files($root, $excludePatterns, $include) as $file) {
            hash_update($hash, $file->getRelativePathname() . ':' . $file->getMTime() . ':' . $file->getSize() . "\n");

            if ($file->getFilename() === 'composer.json') {
                $installed = self::vendorDirectory($file->getPathname()) . '/composer/installed.json';
                hash_update($hash, $installed . ':' . (@filemtime($installed) ?: 0) . "\n");
            }
        }

        return hash_final($hash);
    }

    /**
     * The vendor directory of a composer.json: its `config.vendor-dir` (`lib/vendor` in symfony 1 projects), `vendor`
     * by default, read as Composer reads it: `~/` and a leading `$VAR` or `%VAR%` expanded, relative to the
     * composer.json unless absolute (`/deps`, `C:/deps`, `\\server\deps`).
     */
    public static function vendorDirectory(string $composerJson): string
    {
        $composer = json_decode((string) @file_get_contents($composerJson), true);
        $directory = \is_array($composer) && \is_array($composer['config'] ?? null) && \is_string($composer['config']['vendor-dir'] ?? null)
            ? rtrim($composer['config']['vendor-dir'], '/\\')
            : 'vendor';
        $directory = self::expandPath($directory);

        return preg_match('{^(/|\\\\\\\\|[a-z]:)}i', $directory) === 1 ? $directory : \dirname($composerJson) . '/' . $directory;
    }

    /**
     * Composer's Platform::expandPath(): `~/` is the home directory, a leading `$VAR` or `%VAR%` that variable (empty
     * when not set, `$HOME` falling back to `USERPROFILE`).
     */
    private static function expandPath(string $path): string
    {
        if (preg_match('{^~[\\\\/]}', $path) === 1) {
            $home = getenv('HOME') ?: getenv('USERPROFILE');

            return \is_string($home) && $home !== '' ? rtrim($home, '/\\') . substr($path, 1) : $path;
        }

        return (string) preg_replace_callback(
            '{^(\\$|(?P<percent>%))(?P<var>\\w++)(?(percent)%)(?P<path>.*)}',
            static function (array $match): string {
                $value = getenv($match['var']);
                if ($match['var'] === 'HOME' && ($value === false || $value === '')) {
                    $value = getenv('USERPROFILE');
                }

                return (string) $value . $match['path'];
            },
            $path,
        );
    }
}
