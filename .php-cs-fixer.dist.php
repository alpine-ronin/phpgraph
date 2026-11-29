<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/tools'])
    ->exclude('Fixtures')
    ->notPath('Vendor/internal-classes.php')
    ->append([__DIR__ . '/bin/phpgraph']);

// PHP CS Fixer 3.95 reads syntax up to PHP 8.5 and refuses to run on 8.6 (bin/dev, CI) without this.
return (new PhpCsFixer\Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        'single_line_empty_body' => false,
        'declare_strict_types' => true,
        'function_declaration' => ['closure_fn_spacing' => 'one'],
        'no_unused_imports' => true,
        'ordered_imports' => true,
    ])
    ->setFinder($finder);
