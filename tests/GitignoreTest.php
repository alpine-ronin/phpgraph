<?php

declare(strict_types=1);

namespace PhpGraph\Tests;

use PhpGraph\Builder\GraphBuilder;
use PhpGraph\Builder\SourceFiles;
use PhpGraph\Graph\Confidence;
use PhpGraph\Graph\Relation;
use PhpGraph\Mcp\McpServer;
use PhpGraph\Project\ProjectConfig;
use PhpGraph\Project\ProjectGraph;
use PhpGraph\Query\GraphQueryProvider;
use PhpGraph\Tests\Support\Dig;
use PhpGraph\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only the analysed project's .gitignore rules apply, never those of a repository above it; and a graph left empty
 * by those rules says so.
 */
final class GitignoreTest extends TestCase
{
    use TemporaryProject;

    public function testAParentRepositoryIgnoringTheProjectDoesNotEmptyTheGraph(): void
    {
        mkdir($this->root . '/.git');
        $this->write([
            '.gitignore' => "/var/\n",
            'var/bench/app/.gitignore' => "/generated/\n*.local.php\n!keep.local.php\n",
            'var/bench/app/src/Order.php' => 'namespace App; class Order {}',
            'var/bench/app/src/Draft.local.php' => 'namespace App; class Draft {}',
            'var/bench/app/src/keep.local.php' => 'namespace App; class Kept {}',
            'var/bench/app/generated/Proxy.php' => 'namespace App; class Proxy {}',
            'var/bench/app/src/Legacy/.gitignore' => "Old.php\n",
            'var/bench/app/src/Legacy/Old.php' => 'namespace App\Legacy; class Old {}',
        ]);

        $result = (new GraphBuilder())->build($this->root . '/var/bench/app');
        $directory = getcwd();
        chdir($this->root . '/var');
        $relative = (new GraphBuilder())->build('bench/app');
        chdir((string) $directory);

        self::assertSame(array_keys($result->graph->nodes()), array_keys($relative->graph->nodes()), 'a relative root reads the same files');
        self::assertNotNull($result->graph->node('App\Order'));
        self::assertNotNull($result->graph->node('App\Kept'), 'a negated rule re-includes the file');
        self::assertNull($result->graph->node('App\Draft'));
        self::assertNull($result->graph->node('App\Proxy'));
        self::assertNull($result->graph->node('App\Legacy\Old'), 'a nested .gitignore applies below its directory');
        self::assertSame(0, $result->phpFilesNotRead);
    }

    public function testAGraphEmptiedByTheRulesSaysSo(): void
    {
        $this->write([
            '.gitignore' => "src/\n",
            'src/Order.php' => 'namespace App; class Order {}',
        ]);

        $project = ProjectGraph::reusingSavedOptions($this->root, $this->root . '/phpgraph-out', null, checkInterval: 0.0);
        $server = new McpServer(GraphQueryProvider::forProject($project));
        $call = static fn (string $tool, array $arguments = []): string => Dig::text($server->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]],
        ), 'result', 'content', 0, 'text');

        self::assertStringContainsString('Empty graph: no PHP file was read, yet the directory holds 1 PHP files', $call('overview'));
        self::assertStringStartsWith('Empty graph', $call('get_node', ['name' => 'Order']));
    }

    public function testIncludedPathsAreReadAlthoughIgnored(): void
    {
        $this->write([
            '.gitignore' => "/lib/model/om/\n/cache/\n",
            'phpgraph.yaml' => "include:\n  - lib/model/om\n",
            'lib/model/om/BaseOrder.php' => 'abstract class BaseOrder { public function save(): void {} }',
            'lib/model/Order.php' => 'class Order extends BaseOrder {}',
            'lib/Cart.php' => 'class Cart { public function checkout(Order $order): void { $order->save(); } }',
            'cache/Compiled.php' => 'class Compiled {}',
        ]);

        $result = (new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build();

        self::assertNotNull($result->graph->node('BaseOrder'));
        self::assertTrue($this->hasEdge($result->graph, 'Cart::checkout', 'BaseOrder::save', Relation::Calls, Confidence::Inferred));
        self::assertNull($result->graph->node('Compiled'), 'the other rules still apply');
        self::assertNotSame(
            SourceFiles::fingerprint($this->root),
            SourceFiles::fingerprint($this->root, include: ['lib/model/om']),
            'an included file is part of the fingerprint',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsOutsideTheProject(): iterable
    {
        yield 'parent' => ['../shared'];
        yield 'absolute' => ['/shared'];
        yield 'parent, backslash' => ['lib\\..\\..\\shared'];
        yield 'drive letter' => ['C:\\shared'];
        yield 'root, backslash' => ['\\shared'];
        yield 'the root itself' => ['./'];
    }

    #[DataProvider('pathsOutsideTheProject')]
    public function testIncludeTakesPathsInsideTheProject(string $path): void
    {
        $this->write(['phpgraph.yaml' => 'include: [' . json_encode($path, \JSON_THROW_ON_ERROR) . "]\n"]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('include must be a list of paths inside the project');
        ProjectConfig::load($this->root);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsOfOnePath(): iterable
    {
        yield 'leading dot' => ['./lib/model/om'];
        yield 'dot between' => ['lib/./model/om'];
        yield 'doubled and trailing separators' => ['lib//model/om/'];
        yield 'backslashes' => ['lib\\model\\om'];
    }

    #[DataProvider('spellingsOfOnePath')]
    public function testAnIncludedPathIsReadHoweverItIsSpelled(string $path): void
    {
        $this->write([
            '.gitignore' => "/lib/model/om/\n",
            'phpgraph.yaml' => 'include: [' . json_encode($path, \JSON_THROW_ON_ERROR) . "]\n",
            'lib/model/om/BaseOrder.php' => 'abstract class BaseOrder {}',
        ]);

        self::assertSame(['lib/model/om'], ProjectConfig::load($this->root)->include);
        self::assertNotNull((new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build()->graph->node('BaseOrder'));
    }
}
