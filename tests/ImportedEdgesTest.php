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
 * Edges a script of the project writes, for links resolved by name at run time, read from the files of phpgraph.yaml.
 */
final class ImportedEdgesTest extends TestCase
{
    use TemporaryProject;

    private const SOURCES = [
        'phpgraph.yaml' => "edges:\n  - var/edges/views.json\n",
        'application/controllers/Shop.php' => 'class Shop { public function show(): void {} }',
        'application/views/shop/show.php' => '$cart->total();',
        'lib/Cart.php' => 'class Cart { public function total(): int { return 0; } }',
    ];

    public function testEdgesJoinTheGraphAndUnknownEndsAreReported(): void
    {
        $this->write(self::SOURCES + ['var/edges/views.json' => json_encode(['edges' => [
            ['source' => 'Shop::show', 'target' => 'file:application/views/shop/show.php', 'relation' => 'references', 'via' => 'load->view', 'lines' => '1'],
            ['source' => '\Shop::show', 'target' => 'Cart::total', 'relation' => 'calls', 'confidence' => 'AMBIGUOUS'],
            ['source' => 'Shop::list', 'target' => 'Cart::total', 'relation' => 'calls'],
            ['source' => 'Shop::show', 'target' => 'Cart::total', 'relation' => 'renders'],
        ]], \JSON_THROW_ON_ERROR)]);

        $project = new ProjectGraph($this->root, $this->root . '/phpgraph-out');
        $result = $project->build();

        self::assertTrue($this->hasEdge($result->graph, 'Shop::show', 'file:application/views/shop/show.php', Relation::References, Confidence::Extracted));
        self::assertTrue($this->hasEdge($result->graph, 'Shop::show', 'Cart::total', Relation::Calls, Confidence::Ambiguous), 'a leading backslash is dropped');
        self::assertSame(['files' => 1, 'edges' => 2, 'skippedCount' => 2, 'skipped' => [
            'var/edges/views.json#2: Shop::list not in the graph',
            'var/edges/views.json#3: unknown relation "renders"',
        ], 'unreadable' => [], 'assigned' => 0, 'known' => 0], $result->importedEdges->toArray());

        $server = new McpServer(GraphQueryProvider::forProject(ProjectGraph::reusingSavedOptions($this->root, $this->root . '/phpgraph-out', null, checkInterval: 0.0)));
        $overview = Dig::text($server->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'overview', 'arguments' => []]],
        ), 'result', 'content', 0, 'text');
        self::assertStringContainsString('- 2 edges from 1 files.', $overview);
        self::assertStringContainsString('2 left out: var/edges/views.json#2: Shop::list not in the graph', $overview);
    }

    public function testNamesAreReadAsTheFileWritingThemReadsThem(): void
    {
        $this->write([
            'phpgraph.yaml' => "services:\n  - apps/api\n  - apps/shop\nedges:\n  - edges.json\n",
            'apps/api/Checkout.php' => 'class Checkout { public function start(): void {} public function taxRates(): void {} }',
            'apps/shop/Checkout.php' => 'class Checkout { public function start(): void {} }',
            'lib/Cart.php' => 'class Cart { public function total(): int { return 0; } }',
            'edges.json' => json_encode(['edges' => [
                ['source' => 'Checkout::start', 'target' => 'checkout::taxrates', 'relation' => 'calls', 'file' => 'apps/api/Checkout.php'],
                ['source' => 'Checkout::start', 'target' => 'Cart::total', 'relation' => 'calls', 'file' => 'apps/shop/Checkout.php'],
            ]], \JSON_THROW_ON_ERROR),
        ]);

        $result = (new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build();

        self::assertTrue($this->hasEdge($result->graph, 'apps/api@Checkout::start', 'apps/api@Checkout::taxRates', Relation::Calls));
        self::assertTrue($this->hasEdge($result->graph, 'apps/shop@Checkout::start', 'root@Cart::total', Relation::Calls), 'the root code is shared');
        self::assertSame(2, $result->importedEdges->edges);
    }

    public function testAFileAssignedToAServiceReadsItsNamesThere(): void
    {
        $this->write([
            'phpgraph.yaml' => "services:\n  - apps/api\n  - apps/shop\nedges:\n  - edges.json\n",
            'apps/api/Checkout.php' => 'class Checkout { public function taxRates(): void {} }',
            'apps/shop/Checkout.php' => 'class Checkout { public function taxRates(): void {} }',
            'test/ApiTest.php' => 'class ApiTest { public function testIt(Checkout $checkout): void { $checkout->taxRates(); } }',
            'test/OtherTest.php' => 'class OtherTest { public function testIt(Checkout $checkout): void { $checkout->taxRates(); } }',
            'edges.json' => json_encode(['services' => ['test/ApiTest.php' => 'apps/api', 'test/OtherTest.php' => 'apps/none']], \JSON_THROW_ON_ERROR),
        ]);

        $result = (new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build();

        self::assertTrue($this->hasEdge($result->graph, 'apps/api@ApiTest::testIt', 'apps/api@Checkout::taxRates', Relation::Calls));
        self::assertNotNull($result->graph->node('root@OtherTest'));
        self::assertSame(1, $result->importedEdges->assigned);
        self::assertSame(['edges.json: test/OtherTest.php: no service "apps/none"'], $result->importedEdges->skipped);
    }

    public function testAMissingFileIsReported(): void
    {
        $this->write(self::SOURCES);

        $result = (new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build();

        self::assertSame(['var/edges/views.json'], $result->importedEdges->unreadable);
    }

    public function testAnEdgeTheCodeShowsIsKeptAsFoundAndAnEdgeToItselfIsLeftOut(): void
    {
        $this->write([
            'phpgraph.yaml' => "edges:\n  - edges.json\n",
            'lib/Cart.php' => 'class Cart { public function total(): int { return 0; } public function show(): int { return $this->total(); } }',
            'edges.json' => json_encode(['edges' => [
                ['source' => 'Cart::show', 'target' => 'Cart::total', 'relation' => 'calls', 'lines' => '99'],
                ['source' => 'Cart::show', 'target' => 'Cart::show', 'relation' => 'calls'],
            ]], \JSON_THROW_ON_ERROR),
        ]);

        $result = (new ProjectGraph($this->root, $this->root . '/phpgraph-out'))->build();

        $calls = array_values(array_filter($result->graph->edges(), static fn ($edge): bool => $edge->source === 'Cart::show' && $edge->target === 'Cart::total'));
        self::assertSame([2], $calls[0]->lines(), 'the edge of the code is not changed');
        self::assertSame(0, $result->importedEdges->edges);
        self::assertSame(1, $result->importedEdges->known);
        self::assertSame(['edges.json#1: Cart::show to itself'], $result->importedEdges->skipped);
    }

    public function testARemovedImportLeavesNoLineOnTheEdgeOfTheCode(): void
    {
        $this->write([
            'lib/Cart.php' => 'class Cart { public function total(): int { return 0; } public function show(): int { return $this->total(); } }',
            'edges.json' => json_encode(['edges' => [['source' => 'Cart::show', 'target' => 'Cart::total', 'relation' => 'calls', 'lines' => '99']]], \JSON_THROW_ON_ERROR),
        ]);
        $builder = new GraphBuilder();
        $first = $builder->build($this->root, edgeFiles: ['edges.json']);

        $this->write(['edges.json' => json_encode(['edges' => []], \JSON_THROW_ON_ERROR)]);
        $second = $builder->build($this->root, previous: $first->state, edgeFiles: ['edges.json']);

        $calls = array_values(array_filter($second->graph->edges(), static fn ($edge): bool => $edge->source === 'Cart::show' && $edge->target === 'Cart::total'));
        self::assertSame([2], $calls[0]->lines());
    }

    public function testRoutesAreNamedAsWritten(): void
    {
        $this->write([
            'src/Pages.php' => 'use Symfony\\Component\\Routing\\Attribute\\Route; final class Pages {'
                . ' #[Route("/Foo", methods: ["GET"])] public function upper(): void {} #[Route("/foo", methods: ["GET"])] public function lower(): void {} }',
            'src/Menu.php' => 'final class Menu { public function render(): void {} }',
            'edges.json' => json_encode(['edges' => [
                ['source' => 'Menu::render', 'target' => 'route:src/Pages.php#GET /Foo', 'relation' => 'references'],
                ['source' => 'Menu::render', 'target' => 'route:src/Pages.php#GET /foo', 'relation' => 'references'],
            ]], \JSON_THROW_ON_ERROR),
        ]);

        $result = (new GraphBuilder())->build($this->root, edgeFiles: ['edges.json']);

        $targets = array_map(static fn ($edge): string => $edge->target, array_values(array_filter($result->graph->edges(), static fn ($edge): bool => $edge->source === 'Menu::render')));
        sort($targets);
        self::assertSame(['route:src/Pages.php#GET /Foo', 'route:src/Pages.php#GET /foo'], $targets);
    }

    public function testAnEdgeFileRewrittenAtTheSameSizeAndTimeChangesTheFingerprint(): void
    {
        $this->write(['edges.json' => json_encode(['services' => ['scripts/rates.php' => 'apps/api']], \JSON_THROW_ON_ERROR)]);
        touch($this->root . '/edges.json', 1_700_000_000);
        $before = SourceFiles::fingerprint($this->root, edgeFiles: ['edges.json']);

        $this->write(['edges.json' => json_encode(['services' => ['scripts/rates.php' => 'apps/web']], \JSON_THROW_ON_ERROR)]);
        touch($this->root . '/edges.json', 1_700_000_000);
        clearstatcache();

        self::assertNotSame($before, SourceFiles::fingerprint($this->root, edgeFiles: ['edges.json']));
    }

    public function testAChangedAssignmentIsReadByTheNextBuildOfTheProcess(): void
    {
        $services = ['apps/api', 'apps/shop'];
        $this->write([
            'apps/api/Checkout.php' => 'class Checkout { public static function taxRates(): void {} }',
            'apps/shop/Checkout.php' => 'class Checkout { public static function taxRates(): void {} }',
            'scripts/rates.php' => 'Checkout::taxRates();',
            'edges.json' => json_encode(['services' => ['scripts/rates.php' => 'apps/api']], \JSON_THROW_ON_ERROR),
        ]);
        $builder = new GraphBuilder();
        $first = $builder->build($this->root, services: $services, edgeFiles: ['edges.json']);

        $this->write(['edges.json' => json_encode(['services' => ['scripts/rates.php' => 'apps/shop']], \JSON_THROW_ON_ERROR)]);
        $second = $builder->build($this->root, services: $services, previous: $first->state, edgeFiles: ['edges.json']);

        self::assertTrue($this->calls($first->graph, 'apps/api@Checkout::taxRates'));
        self::assertTrue($this->calls($second->graph, 'apps/shop@Checkout::taxRates'));
        self::assertFalse($this->calls($second->graph, 'apps/api@Checkout::taxRates'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsOutsideTheProject(): iterable
    {
        yield 'absolute' => ['/tmp/edges.json'];
        yield 'parent' => ['var/../../edges.json'];
        yield 'parent, backslash' => ['..\\edges.json'];
        yield 'drive letter' => ['C:\\edges.json'];
        yield 'root, backslash' => ['\\edges.json'];
    }

    #[DataProvider('pathsOutsideTheProject')]
    public function testEdgeFilesAreInsideTheProject(string $path): void
    {
        $this->write(['phpgraph.yaml' => 'edges: [' . json_encode($path, \JSON_THROW_ON_ERROR) . "]\n"]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('edges must be a list of paths inside the project');
        ProjectConfig::load($this->root);
    }

    private function calls(\PhpGraph\Graph\Graph $graph, string $target): bool
    {
        foreach ($graph->edges() as $edge) {
            if ($edge->target === $target && $edge->relation === Relation::Calls && str_ends_with($edge->source, 'scripts/rates.php')) {
                return true;
            }
        }

        return false;
    }
}
