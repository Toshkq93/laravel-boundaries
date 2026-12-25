<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\FindingVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * Finds the names a PHP file uses: classes in any position (new, static
 * calls, ::class, types, extends, attributes, catch, ...) and namespaced
 * functions and constants. An import counts only where it is used.
 */
class ReferenceFinder
{
    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
    }

    /**
     * @return array<string, int> fully qualified name => line of its first use
     */
    public function find(string $file): array
    {
        $code = @file_get_contents($file);

        if ($code === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        try {
            $nodes = $this->parser->parse($code) ?? [];
            $names = new FindingVisitor(fn (Node $node): bool => $node instanceof FullyQualified);

            (new NodeTraverser(new NameResolver, $names))->traverse($nodes);
        } catch (Error $e) {
            throw new RuntimeException("Cannot parse {$file}: {$e->getMessage()}", previous: $e);
        }

        $references = [];

        foreach ($names->getFoundNodes() as $node) {
            if ($node instanceof FullyQualified) {
                $name = $node->toString();
                $references[$name] = min($references[$name] ?? PHP_INT_MAX, $node->getStartLine());
            }
        }

        return $references;
    }
}
