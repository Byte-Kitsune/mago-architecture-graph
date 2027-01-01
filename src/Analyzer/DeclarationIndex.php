<?php

declare(strict_types=1);

namespace ByteKitsune\MagoArchitectureGraph\Analyzer;

use ByteKitsune\MagoNative\Engine;
use Mago\Sdk\Analyzer\FileAnalysis;
use Mago\Sdk\Analyzer\LifecycleContext;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

if (!class_exists(Engine::class, false)) require_once dirname(__DIR__) . '/NativeEngine.php';

/** Names only: detect ambiguous class and function declarations of the graph's source files. */
final class DeclarationIndex
{
    private const BATCH_FILES = 256;
    private const BATCH_BYTES = 8_388_608;

    /** @var array<string, true> */
    private array $seen = [];
    /** @var array<string, true> */
    private array $seenFunctions = [];
    /** @var array<string, array{string, int, string}> */
    private array $duplicates = [];
    /** @var array<string, array{string, int, string}> */
    private array $duplicateFunctions = [];
    /** @var list<array{string, int, string}> */
    private array $unknown = [];

    /** @param iterable<FileAnalysis> $files in path order; of two equal declarations the later one is the duplicate */
    public static function build(iterable $files, LifecycleContext $context): self
    {
        $index = new self();
        $native = Engine::enabled();
        $batch = [];
        $bytes = 0;
        foreach ($files as $file) {
            $context->cancellation->throwIfCancelled();
            // The analysis keeps every fetched snapshot; a copy lets this one go after its batch.
            $source = (clone $file)->getSourceFile();
            // JSON carries UTF-8 only.
            $batch[] = [$source, $native && $file->size <= self::BATCH_BYTES && preg_match('//u', $source->contents) === 1];
            $bytes += $file->size;
            if (count($batch) < self::BATCH_FILES && $bytes < self::BATCH_BYTES) continue;
            $index->add($batch);
            $batch = [];
            $bytes = 0;
        }
        $index->add($batch);
        return $index;
    }

    /** @param list<array{SourceFile, bool}> $batch */
    private function add(array $batch): void
    {
        $sources = [];
        foreach ($batch as [$source, $native]) if ($native) $sources[] = ['file' => $source->path, 'source' => $source->contents];
        $results = $sources === [] ? [] : Engine::declarations($sources);
        foreach ($batch as [$source, $native]) {
            $record = $native ? (array_shift($results)['result'] ?? null) : null;
            $this->record($source->path, $record ?? self::fromSnapshot($source));
        }
    }

    /** @param array{classes: list<array{?string, int}>, functions: list<array{?string, int}>, errors: list<int>} $record */
    private function record(string $path, array $record): void
    {
        foreach ($record['errors'] as $start) $this->unknown[] = [$path, $start, 'syntax error'];
        foreach ($record['classes'] as [$name, $start]) {
            if ($name === null) {
                $this->unknown[] = [$path, $start, 'unknown'];
                continue;
            }
            $key = strtolower($name);
            if (isset($this->seen[$key])) $this->duplicates[$key] ??= [$path, $start, $name];
            else $this->seen[$key] = true;
        }
        foreach ($record['functions'] as [$name, $start]) {
            if ($name === null) {
                $this->unknown[] = [$path, $start, 'unknown function'];
                continue;
            }
            $key = strtolower($name);
            if (isset($this->seenFunctions[$key])) $this->duplicateFunctions[$key] ??= [$path, $start, $name];
            else $this->seenFunctions[$key] = true;
        }
    }

    /** The same facts from Mago's own syntax snapshot, for the PHP backend and sources the engine cannot take. */
    private static function fromSnapshot(SourceFile $source): array
    {
        $errors = [];
        foreach ([NodeKind::Error, NodeKind::MissingTerminator, NodeKind::ClassLikeMemberMissingSelector, NodeKind::ClassLikeConstantMissingSelector] as $kind) {
            foreach ($source->getNodes($kind) as $error) $errors[] = $error->span->start;
        }
        $named = static function (NodeKind $kind) use ($source): array {
            $result = [];
            foreach ($source->getNodes($kind) as $declaration) {
                $name = null;
                foreach ($source->getChildren($declaration) as $child) {
                    if ($child->kind !== NodeKind::LocalIdentifier) continue;
                    $name = $source->getResolvedName($child)?->name;
                    break;
                }
                $result[] = [$name, $declaration->span->start];
            }
            return $result;
        };
        return [
            'classes' => [...$named(NodeKind::Class_), ...$named(NodeKind::Interface), ...$named(NodeKind::Trait), ...$named(NodeKind::Enum)],
            'functions' => $named(NodeKind::Function),
            'errors' => $errors,
        ];
    }

    public function isDuplicate(string $name): bool { return isset($this->duplicates[strtolower($name)]); }

    public function isDuplicateFunction(string $name): bool { return isset($this->duplicateFunctions[strtolower($name)]); }

    /** @return list<array{string, int, string}> */
    public function problems(): array
    {
        $problems = array_values($this->duplicates);
        foreach ($this->duplicateFunctions as $duplicate) $problems[] = $duplicate;
        foreach ($this->unknown as $unknown) $problems[] = $unknown;
        usort($problems, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return $problems;
    }
}
