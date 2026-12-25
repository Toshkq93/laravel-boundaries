<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use PhpParser\Error;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * Finds the names a PHP file uses: classes in any position (new, static
 * calls, ::class, types, extends, attributes, catch, ...) and namespaced
 * functions and constants. An import counts only where it is used.
 *
 * Apart from that, finds the names in the signatures of the classes the file
 * declares: what a class shows to the code that uses it.
 */
class ReferenceFinder
{
    private readonly Parser $parser;

    private readonly NodeFinder $nodes;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
        $this->nodes = new NodeFinder;
    }

    public function find(string $file): FileReferences
    {
        $code = @file_get_contents($file);

        if ($code === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        try {
            $tree = (new NodeTraverser(new NameResolver))->traverse($this->parser->parse($code) ?? []);
        } catch (Error $e) {
            throw new RuntimeException("Cannot parse {$file}: {$e->getMessage()}", previous: $e);
        }

        $names = [];

        foreach ($this->nodes->findInstanceOf($tree, FullyQualified::class) as $node) {
            $name = $node->toString();
            $names[$name] = min($names[$name] ?? PHP_INT_MAX, $node->getStartLine());
        }

        asort($names);

        $signatures = [];

        foreach ($this->nodes->findInstanceOf($tree, ClassLike::class) as $class) {
            $signatures = [...$signatures, ...$this->signatures($class)];
        }

        return new FileReferences($names, $signatures);
    }

    /**
     * Names in the parents and in the public and protected members of a class.
     *
     * Parameters of the constructor count only when promoted to such a
     * property: dependencies injected into a class are not shown to its users.
     *
     * @return list<SignatureReference>
     */
    private function signatures(ClassLike $class): array
    {
        if ($class->namespacedName === null) {
            return []; // anonymous class
        }

        $owner = $class->namespacedName->toString();
        $short = $class->namespacedName->getLast();
        $references = [];

        $add = function (string $subject, Node ...$types) use (&$references, $owner): void {
            foreach ($this->nodes->findInstanceOf($types, FullyQualified::class) as $name) {
                $references[] = new SignatureReference($owner, $subject, $name->toString(), $name->getStartLine());
            }
        };

        if ($class instanceof Class_ || $class instanceof Interface_) {
            $parents = $class->extends;
            $add("{$short} extends", ...(is_array($parents) ? $parents : $this->given($parents)));
        }

        if ($class instanceof Class_ || $class instanceof Enum_) {
            $add("{$short} implements", ...$class->implements);
        }

        foreach ($class->stmts as $member) {
            if ($member instanceof Property && $this->isVisible($member->flags)) {
                $add("{$short}::\${$member->props[0]->name} exposes", ...$this->given($member->type));
            }

            if (! $member instanceof ClassMethod) {
                continue;
            }

            $constructor = $member->name->toLowerString() === '__construct';

            foreach ($member->params as $param) {
                if ($constructor && $param->isPromoted() && $this->isVisible($param->flags)) {
                    $name = $param->var instanceof Node\Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
                    $add("{$short}::\${$name} exposes", ...$this->given($param->type));
                } elseif (! $constructor && $this->isVisible($member->flags)) {
                    $add("{$short}::{$member->name}() exposes", ...$this->given($param->type));
                }
            }

            if ($this->isVisible($member->flags)) {
                $add("{$short}::{$member->name}() exposes", ...$this->given($member->returnType));
            }
        }

        return $references;
    }

    /**
     * @return list<Node>
     */
    private function given(?Node $node): array
    {
        return $node === null ? [] : [$node];
    }

    /** Public, protected, or without a modifier (which is public). */
    private function isVisible(int $flags): bool
    {
        return ($flags & Modifiers::PRIVATE) === 0;
    }
}
