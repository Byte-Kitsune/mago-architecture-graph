<?php

declare(strict_types=1);

namespace ByteKitsune\MagoArchitectureGraph\Analyzer;

use ByteKitsune\MagoNative\Engine;
use ByteKitsune\MagoNative\Parser;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Syntax trees with resolved names. Files announced with expect() are parsed by the native engine in
 * parallel batches; every other file, and every file of the PHP backend, is parsed when it is needed.
 */
final class SyntaxTrees
{
    private const BATCH_FILES = 64;
    private const BATCH_BYTES = 4 * 1024 * 1024;

    private readonly object $parser;
    /** @var array<string, true> */
    private array $expected = [];
    /** @var array<string, string> Engine replies that have not been used yet. */
    private array $replies = [];

    /** @param \Closure(string): string $contents Source text of a path. */
    public function __construct(private readonly \Closure $contents)
    {
        $this->parser = Parser::create();
    }

    /** @param iterable<string> $paths Files that are about to be parsed, in this order. */
    public function expect(iterable $paths): void
    {
        if (!$this->parser instanceof Parser) return;
        foreach ($paths as $path) if (!isset($this->replies[$path])) $this->expected[$path] = true;
    }

    /** @return list<\PhpParser\Node\Stmt> */
    public function parse(string $path): array
    {
        if (isset($this->expected[$path])) $this->load($path);
        $reply = $this->replies[$path] ?? null;
        unset($this->replies[$path], $this->expected[$path]);
        if ($reply !== null) return Parser::fromReply($reply);
        $statements = $this->parser->parse(($this->contents)($path)) ?? [];
        // The native frontend already emits resolved names.
        return $this->parser instanceof Parser ? $statements : (new NodeTraverser(new NameResolver()))->traverse($statements);
    }

    private function load(string $first): void
    {
        $sources = [];
        $bytes = 0;
        foreach ([$first => true] + $this->expected as $path => $_) {
            $path = (string) $path;
            $source = ($this->contents)($path);
            if ($sources !== [] && $bytes + strlen($source) > self::BATCH_BYTES) break;
            unset($this->expected[$path]);
            // Such a file must fail on its own, not together with its batch.
            if (strlen($source) > self::BATCH_BYTES || preg_match('//u', $source) !== 1) continue;
            $bytes += strlen($source);
            $sources[] = ['file' => $path, 'source' => $source];
            if (count($sources) >= self::BATCH_FILES) break;
        }
        foreach (Engine::asts($sources) as $index => $reply) $this->replies[$sources[$index]['file']] = $reply;
    }
}
