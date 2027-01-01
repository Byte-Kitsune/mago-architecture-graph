<?php

declare(strict_types=1);

namespace ByteKitsune\MagoArchitectureGraph\Analyzer;

if (!class_exists(\ByteKitsune\MagoNative\Engine::class, false)) require_once dirname(__DIR__) . '/NativeEngine.php';
if (!class_exists(\ByteKitsune\MagoNative\Parser::class, false)) require_once dirname(__DIR__) . '/NativeParser.php';


use ByteKitsune\MagoArchitectureGraph\ArchitectureGraphExtension;
use ByteKitsune\MagoArchitectureGraph\GraphPolicy;
use ByteKitsune\MagoArchitectureGraph\Policy;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;
use PhpParser\Node;
use PhpParser\NodeFinder;

/** Deterministic shortest paths through literal calls and proven service bindings. */
final class GraphHook implements AfterAnalysisHook
{
    /** Evidence prefix of an edge whose receiver type is expanded over its class hierarchy before traversal. */
    private const HIERARCHY_EVIDENCE = "hierarchy\0";

    private const MAX_GRAPH_EVIDENCE_BYTES = 4096;
    /** @var array<string, array<int, true>> */
    private array $serviceBoundPositions = [];

    /** @param array<string, string> $classBindings @param array<string, string> $serviceClassBindings @param array<string, array<int, ?string>> $serviceConstructorBindings */
    public function __construct(private readonly Policy $policy, private readonly array $classBindings = [], private readonly bool $serviceConfigurationComplete = true, private readonly array $serviceClassBindings = [], private readonly array $serviceConstructorBindings = [], private readonly ?\Closure $graphObserver = null, private readonly ?array $commentMarkers = null)
    {
        foreach ($serviceConstructorBindings as $id => $positions) {
            $class = strtolower($serviceClassBindings[$id]);
            foreach ($positions as $position => $_target) $this->serviceBoundPositions[$class][$position] = true;
        }
    }

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $graph = $this->policy->graph;
        if ($graph === null || !$graph->enabled) return;
        $finder = new NodeFinder();
        $comments = new CommentMetadata($this->commentMarkers);
        $files = [];
        foreach ($context->analysis->files as $file) {
            if (!str_ends_with($file->file, '.php')) continue;
            $path = $this->policy->relativePath($file->file);
            if ($path !== null && ($graph->sourceRoot === '' || str_starts_with($path, $graph->sourceRoot . '/')) && !$graph->excluded($path)) $files[$path] = $file;
        }
        ksort($files);
        $trees = new SyntaxTrees(static fn (string $path): string => $files[$path]->getSourceFile()->contents);
        $declarations = DeclarationIndex::build($files, $context);
        $nodes = [];
        $indexed = [];
        $duplicates = [];
        $unresolved = [];
        $aliasesByClass = [];
        $functionCoverage = [];
        $constructorTargets = [];
        $serviceVariants = [];
        $canonicalService = [];
        foreach ($this->serviceConstructorBindings as $id => $positions) {
            $class = strtolower($this->serviceClassBindings[$id]);
            $signature = json_encode($positions, JSON_THROW_ON_ERROR);
            $serviceVariants[$class][$signature] ??= $id;
            $canonicalService[$id] = $serviceVariants[$class][$signature];
        }
        foreach ($serviceVariants as $class => $variants) {
            if (count($variants) > 64) throw new \InvalidArgumentException("More than 64 constructor variants for {$class}.");
        }
        // PHP resolves an unqualified function call to the namespaced function if it exists, else to the global one.
        // With the complete function set known, calls that can only reach the global builtin are fully qualified,
        // so builtins such as array_map are recognized exactly as if written with a leading backslash.
        $functionExists = [];
        $freshNodes = []; // nodes indexed since the last declaring-method prefetch
        $qualifyGlobalFunctions = function (array $functionCalls) use (&$functionExists, $context): void {
            $calls = [];
            $names = [];
            foreach ($functionCalls as $call) {
                if (!$call->name instanceof Node\Name || $call->name->isFullyQualified() || !$call->name->isUnqualified()) continue;
                $namespaced = $call->name->getAttribute('namespacedName');
                $calls[] = [$call, $namespaced instanceof Node\Name ? $namespaced->toString() : null];
                foreach ([$namespaced instanceof Node\Name ? $namespaced->toString() : null, $call->name->toString()] as $name) {
                    if ($name !== null && !array_key_exists(strtolower($name), $functionExists)) $names[strtolower($name)] = $name;
                }
            }
            if ($names !== []) foreach ($context->codebase->checkMultipleFunctionsExist(array_values($names)) as $index => $exists) $functionExists[array_keys($names)[$index]] = $exists;
            foreach ($calls as [$call, $namespaced]) {
                if ($namespaced !== null && $functionExists[strtolower($namespaced)]) continue;
                if (!$functionExists[strtolower($call->name->toString())]) continue;
                $call->name = new Node\Name\FullyQualified($call->name->toString(), $call->name->getAttributes());
            }
        };
        $indexFile = function (string $path) use ($qualifyGlobalFunctions, &$nodes, &$freshNodes, &$indexed, &$duplicates, &$unresolved, &$aliasesByClass, &$functionCoverage, &$constructorTargets, $serviceVariants, $files, $context, $trees, $finder, $graph, $comments, $declarations): void {
            if (isset($indexed[$path])) return;
            $indexed[$path] = true;
            $context->cancellation->throwIfCancelled();
            $source = $files[$path]->getSourceFile();
            try {
                $statements = $trees->parse($path);
                [$classLikes, $enums, $functionCalls] = self::declarationsAndCalls($statements);
                $qualifyGlobalFunctions($functionCalls);
            } catch (\Throwable $error) {
                $unresolved[] = [$source->path, 0, 'PHP parse failed; graph coverage is incomplete: ' . self::parseFailure($error)];
                return;
            }
            if ($this->graphObserver !== null) $comments->index($statements, $path, $source->contents);
            $receiverTypes = [];
            foreach ($enums as $enum) {
                // An enum behaves as a final class for dispatch: its methods cannot be overridden.
                $asClass = new Node\Stmt\Class_($enum->name, ['flags' => \PhpParser\Modifiers::FINAL, 'implements' => $enum->implements, 'stmts' => $enum->stmts, 'attrGroups' => $enum->attrGroups], $enum->getAttributes());
                $asClass->namespacedName = $enum->namespacedName;
                $classLikes[] = $asClass;
            }
            // Every class shares the per-file results below; receiver types are fetched in one host request
            // per file instead of one per method. Misses (e.g. other service variants) are still queried below.
            $collected = [];
            $injected = [];
            $candidates = [];
            foreach ($classLikes as $class) {
                if (!$class->namespacedName instanceof Node\Name) continue;
                $className = $class->namespacedName->toString();
                if ($declarations->isDuplicate($className)) continue;
                $properties = $injected[spl_object_id($class) . ''] ??= $this->injectedProperties($class, $finder);
                foreach ($class->getMethods() as $method) {
                    foreach (($collected[spl_object_id($method)] ??= CallCollector::collect($method->stmts ?? []))[1] as $call) {
                        if (self::typedReceiverCandidate($call, $class, $className, $properties)) $candidates[] = $call;
                    }
                }
            }
            self::prefetchReceiverTypes($files[$path], $candidates, $receiverTypes);
            foreach ($classLikes as $class) {
                if (!$class->namespacedName instanceof Node\Name) continue;
                $className = $class->namespacedName->toString();
                if ($declarations->isDuplicate($className)) continue;
                $aliasesByClass[strtolower($className)] = self::asAlias($class);
                $variants = [null, ...array_values($serviceVariants[strtolower($className)] ?? [])];
                foreach ($variants as $serviceId) {
                    $properties = $injected[spl_object_id($class) . ($serviceId === null ? '' : "\0" . $serviceId)] ??= $this->injectedProperties($class, $finder, $serviceId);
                    foreach ($class->getMethods() as $method) {
                        $symbol = $className . '::' . $method->name->toString();
                        $key = self::nodeKey($symbol, $serviceId);
                        if (isset($nodes[$key]) || isset($duplicates[$key])) {
                            $unresolved[] = [$source->path, $method->getStartFilePos(), "Duplicate method symbol {$symbol}"];
                            unset($nodes[$key]);
                            $duplicates[$key] = true;
                            continue;
                        }
                        $calls = [];
                        $methodUnresolved = [];
                        [$staticCalls, $instanceCalls, $functionCalls, $creations, $indirect] = $collected[spl_object_id($method)] ??= CallCollector::collect($method->stmts ?? []);
                        foreach ($indirect as $call) $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Nested or indirect dispatch in {$symbol} is not modeled"];
                        foreach ($staticCalls as $call) {
                            $relative = $call->class instanceof Node\Name ? strtolower($call->class->toString()) : '';
                            if ($call->name instanceof Node\Identifier && $relative === 'parent' && $class->extends instanceof Node\Name) {
                                // parent:: binds exactly to the parent's declaration; inheritance is resolved with the target.
                                $parentClass = ($class->extends->getAttribute('resolvedName') ?? $class->extends)->toString();
                                $calls[] = self::edge($symbol, $parentClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, 'parent method call');
                                continue;
                            }
                            if ($call->name instanceof Node\Identifier && $relative === 'static') {
                                $calls[] = self::edge($symbol, $className . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, self::HIERARCHY_EVIDENCE . 'static::' . $call->name->toString(), $serviceId);
                                continue;
                            }
                            if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier || in_array($relative, ['static', 'parent'], true)) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic or relative static call in {$symbol}"];
                                continue;
                            }
                            $targetClass = strtolower($call->class->toString()) === 'self' ? $className : ($call->class->getAttribute('resolvedName') ?? $call->class)->toString();
                            $calls[] = self::edge($symbol, $targetClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, $call->getAttribute('eagerCallback') ? 'literal static callback' : 'explicit static call', strtolower($call->class->toString()) === 'self' ? $serviceId : null);
                        }
                        $consumedLookups = [];
                        $localServiceCalls = $this->straightLineContainerCalls($method->stmts ?? [], $properties, $graph);
                        if ($localServiceCalls !== null) {
                            [$lookup, $localCalls, $targetClass, $id] = $localServiceCalls;
                            $consumedLookups[spl_object_id($lookup)] = true;
                            foreach ($localCalls as $localCall) {
                                $consumedLookups[spl_object_id($localCall)] = true;
                                $evidence = count($localCalls) === 1 && $localCall->args === [] ? 'Symfony single-use local service ID ' : 'Symfony straight-line local service ID ';
                                $calls[] = self::edge($symbol, $targetClass . '::' . $localCall->name->toString(), $path, $source->path, $source->contents, $localCall, $evidence . $id . ' -> ' . $targetClass, $id);
                            }
                        }
                        $localConstructedCalls = self::straightLineConstructedCalls($method->stmts ?? [], $graph);
                        if ($localConstructedCalls !== null) {
                            [$targetClass, $localCalls] = $localConstructedCalls;
                            foreach ($localCalls as $localCall) {
                                $consumedLookups[spl_object_id($localCall)] = true;
                                $calls[] = self::edge($symbol, $targetClass . '::' . $localCall->name->toString(), $path, $source->path, $source->contents, $localCall, 'straight-line local instance of ' . $targetClass);
                            }
                        }
                        $typedReceivers = [];
                        foreach ($instanceCalls as $call) {
                            if (isset($consumedLookups[spl_object_id($call)])) continue;
                            if (!$call->name instanceof Node\Identifier) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic instance method call in {$symbol}"];
                                continue;
                            }
                            if ($call->var instanceof Node\Expr\MethodCall && self::isContainerGet($call->var, $properties)) {
                                $lookup = $call->var;
                                $consumedLookups[spl_object_id($lookup)] = true;
                                $target = $this->containerTarget($lookup, $graph);
                                if ($target === null) {
                                    $methodUnresolved[] = [$source->path, $lookup->getStartFilePos(), "Unproven Symfony container lookup in {$symbol}"];
                                    continue;
                                }
                                [$targetClass, $id] = $target;
                                $calls[] = self::edge($symbol, $targetClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, 'Symfony literal service ID ' . $id . ' -> ' . $targetClass, $id);
                                continue;
                            }
                            if ($call instanceof Node\Expr\MethodCall && self::isContainerGet($call, $properties)) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Symfony container lookup result escapes immediate call in {$symbol}"];
                                continue;
                            }
                            $binding = self::receiverBinding($call->var, $call->name->toString(), $class, $className, $properties);
                            if ($binding === null) {
                                $typedReceivers[] = $call;
                                continue;
                            }
                            [$targetClass, $evidence, $targetService] = $binding;
                            if ($call->getAttribute('eagerCallback')) $evidence = 'literal instance callback via ' . $evidence;
                            $calls[] = self::edge($symbol, $targetClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, $evidence, $targetService ?? ($call->var instanceof Node\Expr\Variable && $call->var->name === 'this' ? $serviceId : null));
                        }
                        // Fallback: Mago's inferred receiver type, accepted only when it names concrete class-likes.
                        // A $this receiver is dispatched over the class hierarchy below; its inferred type is not used.
                        $inferredCalls = array_filter($typedReceivers, static fn (Node\Expr $call): bool => !($call->var instanceof Node\Expr\Variable && $call->var->name === 'this'));
                        $inferred = $inferredCalls === [] ? [] : self::inferredReceiverClasses($files[$path], $inferredCalls, $receiverTypes);
                        foreach ($typedReceivers as $index => $call) {
                            if ($call->var instanceof Node\Expr\Variable && $call->var->name === 'this') {
                                // Overridable $this dispatch: expanded to every declaration in the class hierarchy.
                                $calls[] = self::edge($symbol, $className . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, self::HIERARCHY_EVIDENCE . '$this->' . $call->name->toString(), $serviceId);
                                continue;
                            }
                            if ($inferred[$index] === null) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Unresolved instance receiver in {$symbol}"];
                                continue;
                            }
                            foreach ($inferred[$index] as $targetClass) {
                                $evidence = self::HIERARCHY_EVIDENCE . 'Mago inferred receiver type ' . $targetClass;
                                if ($call->getAttribute('eagerCallback')) $evidence = 'literal instance callback via ' . $evidence;
                                $calls[] = self::edge($symbol, $targetClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, $evidence);
                            }
                        }
                        foreach ($creations as $creation) {
                            if (!$creation->class instanceof Node\Name || in_array(strtolower($creation->class->toString()), ['static', 'parent'], true)) {
                                $methodUnresolved[] = [$source->path, $creation->getStartFilePos(), "Dynamic or relative construction in {$symbol}"];
                                continue;
                            }
                            $targetClass = strtolower($creation->class->toString()) === 'self' ? $className : ($creation->class->getAttribute('resolvedName') ?? $creation->class)->toString();
                            if (!$graph->withinRoot($targetClass)) continue;
                            $target = self::constructorTarget($targetClass, $context, $constructorTargets);
                            if (is_string($target) && !$graph->withinRoot(explode('::', $target, 2)[0])) continue; // inherited vendor constructor, like any call outside the root
                            if ($target === null) {
                                $methodUnresolved[] = [$source->path, $creation->getStartFilePos(), "Constructor target is outside the modeled source graph: {$targetClass}"];
                                continue;
                            }
                            if ($target !== false) $calls[] = self::edge($symbol, $target, $path, $source->path, $source->contents, $creation, 'literal constructor call');
                        }
                        foreach ($functionCalls as $call) {
                            if ($call->isPartialFunctionApplication()) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "First-class function callable in {$symbol} is not an invocation"];
                                continue;
                            }
                            if (!$call->name instanceof Node\Name) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic function invocation in {$symbol}"];
                                continue;
                            }
                            $function = strtolower(ltrim($call->name->toString(), '\\'));
                            if (!in_array($function, ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'], true)) {
                                if (in_array($function, ['array_map', 'array_filter', 'array_walk', 'array_walk_recursive', 'usort', 'uasort', 'uksort', 'preg_replace_callback', 'register_shutdown_function', 'set_error_handler'], true)) {
                                    $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Callback-dispatching function {$function} in {$symbol} is not modeled"];
                                } elseif (($target = $this->functionTarget($call->name, self::namespaceOf($className), $graph, $context, $functionCoverage)) === null) {
                                    $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Named function call {$function} in {$symbol} is not modeled"];
                                } elseif ($target !== false) {
                                    $calls[] = self::edge($symbol, 'function:' . $target, $path, $source->path, $source->contents, $call, 'project function call');
                                }
                                continue;
                            }
                            // A namespaced function can shadow a PHP builtin. Only an
                            // explicit global call proves the dispatch semantics.
                            if (!$call->name->isFullyQualified() || $call->args === [] || $call->args[0]->name !== null || $call->args[0]->unpack) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Unproven callback invocation in {$symbol}"];
                                continue;
                            }
                            $target = self::callbackTarget($call->args[0]->value, $class, $className, $properties);
                            if ($target === null) {
                                $methodUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic callback target in {$symbol}"];
                                continue;
                            }
                            [$targetSymbol, $evidence, $targetService] = $target;
                            $calls[] = self::edge($symbol, $targetSymbol, $path, $source->path, $source->contents, $call, $evidence, $targetService ?? (str_contains($evidence, 'this') ? $serviceId : null));
                        }
                        $freshNodes[] = $key;
                        $nodes[$key] = ['symbol' => $symbol, 'class' => $className, 'service_id' => $serviceId, 'path' => $path, 'file' => $source->path, 'line' => $method->getStartLine(), 'position' => $method->getStartFilePos(), 'column' => self::column($source->contents, $method->getStartFilePos()) + 1, 'static' => $method->isStatic(), 'calls' => $calls, 'unresolved' => $methodUnresolved, 'bounded_recursion' => RecursionProof::bounded($class, $method, $className)];
                    }
                }
            }
            // Only namespace-level functions are callable symbols. Nested
            // declarations have execution-dependent availability.
            foreach ($statements as $statement) {
                $topLevel = $statement instanceof Node\Stmt\Namespace_ ? $statement->stmts : [$statement];
                foreach ($topLevel as $declaration) {
                    if (!$declaration instanceof Node\Stmt\Function_ || !$declaration->namespacedName instanceof Node\Name) continue;
                    $name = $declaration->namespacedName->toString();
                    if ($declarations->isDuplicateFunction($name)) continue;
                    $symbol = 'function:' . $name;
                    $key = strtolower($symbol);
                    if (isset($nodes[$key]) || isset($duplicates[$key])) {
                        $unresolved[] = [$source->path, $declaration->getStartFilePos(), "Duplicate function symbol {$name}"];
                        unset($nodes[$key]);
                        $duplicates[$key] = true;
                        continue;
                    }
                    $calls = [];
                    $functionUnresolved = [];
                    [$staticCalls, $instanceCalls, $functionCalls, $creations, $indirect] = CallCollector::collect($declaration->stmts);
                    foreach ([...$indirect, ...$instanceCalls] as $call) $functionUnresolved[] = [$source->path, $call->getStartFilePos(), "Unproven dispatch in {$symbol}"];
                    foreach ($staticCalls as $call) {
                        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier || in_array(strtolower($call->class->toString()), ['self', 'static', 'parent'], true)) {
                            $functionUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic or relative static call in {$symbol}"];
                            continue;
                        }
                        $targetClass = ($call->class->getAttribute('resolvedName') ?? $call->class)->toString();
                        $calls[] = self::edge($symbol, $targetClass . '::' . $call->name->toString(), $path, $source->path, $source->contents, $call, 'explicit static call');
                    }
                    foreach ($creations as $creation) {
                        if (!$creation->class instanceof Node\Name || in_array(strtolower($creation->class->toString()), ['self', 'static', 'parent'], true)) {
                            $functionUnresolved[] = [$source->path, $creation->getStartFilePos(), "Dynamic or relative construction in {$symbol}"];
                            continue;
                        }
                        $targetClass = ($creation->class->getAttribute('resolvedName') ?? $creation->class)->toString();
                        if (!$graph->withinRoot($targetClass)) continue;
                        $target = self::constructorTarget($targetClass, $context, $constructorTargets);
                        if (is_string($target) && !$graph->withinRoot(explode('::', $target, 2)[0])) continue;
                        if ($target === null) {
                            $functionUnresolved[] = [$source->path, $creation->getStartFilePos(), "Constructor target is outside the modeled source graph: {$targetClass}"];
                            continue;
                        }
                        if ($target !== false) $calls[] = self::edge($symbol, $target, $path, $source->path, $source->contents, $creation, 'literal constructor call');
                    }
                    foreach ($functionCalls as $call) {
                        if ($call->isPartialFunctionApplication() || !$call->name instanceof Node\Name) {
                            $functionUnresolved[] = [$source->path, $call->getStartFilePos(), "Dynamic or deferred function call in {$symbol}"];
                            continue;
                        }
                        $function = strtolower(ltrim($call->name->toString(), '\\'));
                        if (in_array($function, ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'array_map', 'array_filter', 'array_walk', 'array_walk_recursive', 'usort', 'uasort', 'uksort', 'preg_replace_callback', 'register_shutdown_function', 'set_error_handler'], true)) {
                            $functionUnresolved[] = [$source->path, $call->getStartFilePos(), "Callback dispatch in {$symbol} is not modeled"];
                            continue;
                        }
                        $target = $this->functionTarget($call->name, self::namespaceOf($name), $graph, $context, $functionCoverage);
                        if ($target === null) $functionUnresolved[] = [$source->path, $call->getStartFilePos(), "Named function call {$function} in {$symbol} is not modeled"];
                        elseif ($target !== false) $calls[] = self::edge($symbol, 'function:' . $target, $path, $source->path, $source->contents, $call, 'project function call');
                    }
                    $freshNodes[] = $key;
                    $nodes[$key] = ['symbol' => $symbol, 'class' => '', 'path' => $path, 'file' => $source->path, 'line' => $declaration->getStartLine(), 'position' => $declaration->getStartFilePos(), 'column' => self::column($source->contents, $declaration->getStartFilePos()) + 1, 'static' => false, 'calls' => $calls, 'unresolved' => $functionUnresolved, 'bounded_recursion' => false];
                }
            }
        };
        $scopePaths = array_values(array_filter(array_map(strval(...), array_keys($files)), fn (string $path): bool => $this->graphObserver !== null || $graph->possibleScopePath($path)));
        $trees->expect($scopePaths);
        foreach ($scopePaths as $path) $indexFile($path);
        $starts = [];
        $startCaptures = [];
        foreach ($nodes as $key => $node) {
            $scope = $graph->scopeFor($node['path'], $node['class']);
            if ($scope !== null && (($node['service_id'] ?? null) !== null || !isset($serviceVariants[strtolower($node['class'])]))) {
                $starts[$key] = $scope['id'];
                $startCaptures[$key] = $scope['captures'] ?? [];
            }
        }
        ksort($starts);
        foreach ($declarations->problems() as [$file, $position, $name]) $unresolved[] = [$file, $position, "Duplicate or unresolved declaration {$name}"];
        if (!$this->serviceConfigurationComplete && $starts !== []) {
            $first = $nodes[array_key_first($starts)];
            $unresolved[] = [$first['file'], $first['position'], 'Trusted Symfony service configuration is incomplete'];
        }
        $edges = [];
        $resolvedAliases = [];
        $resolveAlias = function (string $interface) use (&$resolvedAliases, &$aliasesByClass, $context, $files, $indexFile): ?string {
            $key = strtolower($interface);
            if (array_key_exists($key, $resolvedAliases)) return $resolvedAliases[$key];
            $metadata = $context->codebase->getInterface($interface);
            if ($metadata === null || $metadata->children === null || count($metadata->children) > 256) return $resolvedAliases[$key] = null;
            $children = $context->codebase->getMultipleClasses($metadata->children);
            $matches = [];
            $invalid = false;
            foreach ($children as $child) {
                if ($child === null) continue;
                $path = $this->policy->relativePath($child->location->file);
                if ($path === null || !isset($files[$path])) continue;
                $indexFile($path);
                $alias = $aliasesByClass[strtolower($child->name)] ?? null;
                if ($alias === false) $invalid = true;
                elseif (is_string($alias) && strcasecmp($alias, $interface) === 0) $matches[] = $child->originalName;
            }
            return $resolvedAliases[$key] = !$invalid && count($matches) === 1 ? $matches[0] : null;
        };
        $dispatchCache = [];
        $dispatchTargets = function (string $class, string $method) use (&$dispatchCache, $context): ?array {
            $key = strtolower($class . '::' . $method);
            if (array_key_exists($key, $dispatchCache)) return $dispatchCache[$key];
            $names = [$class, ...$context->codebase->getClassDescendants($class)];
            if (count($names) > 256) return $dispatchCache[$key] = null;
            $types = $context->codebase->getMultipleClassLikes($names);
            $declarations = $context->codebase->getMultipleDeclaringMethods(array_map(static fn (string $name) => new \Mago\Sdk\Analyzer\Metadata\MemberIdentifier($name, $method), $names));
            $targets = [];
            foreach ($names as $index => $name) {
                $type = $types[$index];
                if ($type === null || $type->hasIncompleteHierarchy()) return $dispatchCache[$key] = null;
                $declaringClass = $declarations[$index]?->identifier->class;
                if ($declaringClass === null) {
                    // Only an interface or abstract class may lack a body; a concrete class would dispatch to __call.
                    if ($type->kind === \Mago\Sdk\Analyzer\Metadata\ClassLikeKind::Interface || $type->flags->contains(\Mago\Sdk\Analyzer\Metadata\MetadataFlags::ABSTRACT)) continue;
                    return $dispatchCache[$key] = null;
                }
                $declaring = $context->codebase->getClassLike($declaringClass);
                if ($declaring === null) return $dispatchCache[$key] = null;
                if ($declaring->kind === \Mago\Sdk\Analyzer\Metadata\ClassLikeKind::Interface) continue;
                $targets[strtolower($declaring->originalName)] = $declaring->originalName;
            }
            return $dispatchCache[$key] = array_values($targets);
        };
        $targetKey = static fn (array $call): string => self::nodeKey($call['to'], $canonicalService[$call['service_id'] ?? ''] ?? null);
        $declaringMethods = [];
        // Declaring-method lookups are pure codebase queries. Each host query that misses the SDK cache costs time
        // proportional to that cache, so the lookups for every node indexed since the last prefetch (plus the batch
        // being expanded) are fetched together; the per-node lookup in $outgoing only queries what is still missing.
        $prefetchDeclaring = function (array $keys) use (&$declaringMethods, &$freshNodes, &$edges, &$nodes, &$indexed, $graph, $context, $files, $trees): void {
            $keys = [...$freshNodes, ...$keys];
            $freshNodes = [];
            $members = [];
            $interfaces = [];
            foreach ($keys as $key) {
                if (isset($edges[$key]) || !isset($nodes[$key])) continue;
                foreach ($nodes[$key]['calls'] as $call) {
                    if (str_starts_with($call['to'], 'function:') || str_starts_with($call['evidence'], self::HIERARCHY_EVIDENCE) || !$graph->withinRoot(self::targetType($call['to']))) continue;
                    // A property call may still be rewritten to an AsAlias target; its interface check is fetched here as well.
                    if (str_starts_with($call['evidence'], 'declared promoted property ') || str_starts_with($call['evidence'], 'constructor-attested property ')) $interfaces[strtolower(self::targetType($call['to']))] = self::targetType($call['to']);
                    if (!array_key_exists($call['to'], $declaringMethods)) $members[$call['to']] = true;
                }
            }
            foreach (array_chunk(array_values($interfaces), 4096) as $chunk) $context->codebase->getMultipleInterfaces($chunk);
            foreach (array_chunk(array_keys($members), 4096) as $chunk) {
                $metadata = $context->codebase->getMultipleDeclaringMethods(array_map(static function (string $member) {
                    [$class, $method] = explode('::', $member, 2);
                    return new \Mago\Sdk\Analyzer\Metadata\MemberIdentifier($class, $method);
                }, $chunk));
                $targets = [];
                foreach ($chunk as $index => $member) {
                    $declaringMethods[$member] = $metadata[$index] ?? null;
                    $path = isset($metadata[$index]) ? $this->policy->relativePath($metadata[$index]->location->file) : null;
                    if ($path !== null && isset($files[$path]) && !isset($indexed[$path])) $targets[] = $path;
                }
                $trees->expect($targets);
            }
        };
        $outgoing = function (string $key) use (&$edges, &$nodes, &$unresolved, &$declaringMethods, $graph, $context, $files, $indexFile, $resolveAlias, $targetKey, $dispatchTargets): array {
            if (isset($edges[$key])) return $edges[$key];
            foreach ($nodes[$key]['unresolved'] as $issue) $unresolved[] = $issue;
            $calls = array_values(array_filter($nodes[$key]['calls'], static fn ($call) => $graph->withinRoot(self::targetType($call['to']))));
            $expanded = [];
            foreach ($calls as $index => $call) {
                if (str_starts_with($call['evidence'], self::HIERARCHY_EVIDENCE)) {
                    // Dispatch on a receiver whose runtime class may be any descendant of the static type (an inferred
                    // value is not known to come from the container, so Symfony aliases do not apply): add an edge to
                    // every declaration a descendant can select.
                    unset($calls[$index]);
                    [$receiverType, $method] = explode('::', $call['to'], 2);
                    $targets = $dispatchTargets($receiverType, $method);
                    if ($targets === null) {
                        $unresolved[] = [$call['file'], $call['position'], 'Class hierarchy is incomplete or too large for dispatch of ' . $call['to']];
                        continue;
                    }
                    $evidence = substr($call['evidence'], strlen(self::HIERARCHY_EVIDENCE));
                    foreach ($targets as $declaring) {
                        $edge = $call;
                        $edge['to'] = $declaring . '::' . $method;
                        $edge['evidence'] = count($targets) === 1 && strcasecmp($declaring, $receiverType) === 0 ? $evidence : "class hierarchy dispatch of {$evidence} -> {$declaring}";
                        if (strcasecmp($declaring, $receiverType) !== 0) $edge['service_id'] = null;
                        if ($graph->withinRoot($declaring)) $expanded[] = $edge;
                    }
                    continue;
                }
                if (!str_starts_with($call['evidence'], 'declared promoted property ') && !str_starts_with($call['evidence'], 'constructor-attested property ')) continue;
                [$interface, $method] = explode('::', $call['to'], 2);
                if ($context->codebase->getInterface($interface) === null) continue;
                $concrete = $resolveAlias($interface);
                if ($concrete === null) {
                    $unresolved[] = [$call['file'], $call['position'], 'Symfony AsAlias is absent, ambiguous, or unsupported for ' . $interface];
                    unset($calls[$index]);
                    continue;
                }
                $calls[$index]['to'] = $concrete . '::' . $method;
                $calls[$index]['evidence'] = "Symfony AsAlias {$interface} -> {$concrete}";
            }
            $calls = [...array_values($calls), ...$expanded];
            $nodes[$key]['calls'] = $calls;
            if ($calls === []) return $edges[$key] = [];
            $methodCalls = array_values(array_filter($calls, static fn ($call) => !str_starts_with($call['to'], 'function:')));
            $missing = [];
            foreach ($methodCalls as $call) if (!array_key_exists($call['to'], $declaringMethods)) $missing[$call['to']] = true;
            if ($missing !== []) {
                $members = array_map(static function (string $member) {
                    [$class, $method] = explode('::', $member, 2);
                    return new \Mago\Sdk\Analyzer\Metadata\MemberIdentifier($class, $method);
                }, array_keys($missing));
                $fetched = $context->codebase->getMultipleDeclaringMethods($members);
                foreach (array_keys($missing) as $index => $member) $declaringMethods[$member] = $fetched[$index] ?? null;
            }
            $metadata = array_map(static fn (array $call) => $declaringMethods[$call['to']], $methodCalls);
            $methodIndex = 0;
            $result = [];
            foreach ($calls as $call) {
                $declaration = str_starts_with($call['to'], 'function:') ? null : ($metadata[$methodIndex++] ?? null);
                $declaringClass = $declaration?->identifier->class;
                if ($declaringClass !== null) {
                    [$calledClass, $calledMethod] = explode('::', $call['to'], 2);
                    if (strcasecmp($declaringClass, $calledClass) !== 0) {
                        // Inherited method: the body executed is the ancestor's (or trait's) declaration.
                        $declaringClass = $context->codebase->getClassLike($declaringClass)?->originalName ?? $declaringClass;
                        if (!$graph->withinRoot($declaringClass)) continue; // declared outside the root, like any call there
                        $call['to'] = $declaringClass . '::' . $calledMethod;
                        $call['evidence'] .= " (inherited from {$declaringClass})";
                        $call['service_id'] = null;
                    }
                }
                $target = $targetKey($call);
                $location = str_starts_with($call['to'], 'function:')
                    ? $context->codebase->getFunction(substr($call['to'], strlen('function:')))?->location->file
                    : ($declaration?->location->file ?? null);
                $path = is_string($location) ? $this->policy->relativePath($location) : null;
                if ($path === null || !isset($files[$path])) {
                    $unresolved[] = [$call['file'], $call['position'], 'Call target absent from the complete Mago source set: ' . $call['to']];
                    continue;
                }
                $indexFile($path);
                [$calledClass, $calledMethod] = explode('::', $call['to'], 2) + [1 => ''];
                if (!isset($nodes[$target]) && in_array(strtolower($calledMethod), ['cases', 'from', 'tryfrom'], true) && $context->codebase->enumExists($calledClass)) {
                    continue; // engine-provided enum method without a source body
                }
                if (!isset($nodes[$target])) {
                    $unresolved[] = [$call['file'], $call['position'], 'Call target declaration was not uniquely indexed: ' . $call['to']];
                    continue;
                }
                if ($call['evidence'] === 'literal static callback' && !$nodes[$target]['static']) {
                    $unresolved[] = [$call['file'], $call['position'], 'Class callback target is not a static method: ' . $call['to']];
                    continue;
                }
                $call['target_key'] = $target;
                $result[] = $call;
            }
            usort($result, static fn ($a, $b) => [$a['to'], $a['path'], $a['line'], $a['column']] <=> [$b['to'], $b['path'], $b['line'], $b['column']]);
            return $edges[$key] = $result;
        };
        // A consumer must receive the actual complete source graph, including
        // callers without policy permissions. Policy evidence is not a graph.
        if ($this->graphObserver !== null) {
            if (!$this->serviceConfigurationComplete && $starts === [] && $files !== []) {
                $first = reset($files);
                $unresolved[] = [$first->file, 0, 'Trusted Symfony service configuration is unavailable or incomplete'];
            }
            $snapshotNodes = [];
            $snapshotEdges = [];
            if (count($nodes) <= 50000) $prefetchDeclaring(array_keys($nodes));
            foreach (array_keys($nodes) as $key) {
                $context->cancellation->throwIfCancelled();
                if (count($nodes) > 50000) throw new \RuntimeException('Graph export exceeds 50000 nodes.');
                $node = $nodes[$key];
                $snapshotNodes[] = [
                    'id' => $key, 'symbol' => $node['symbol'], 'path' => $node['path'],
                    'line' => $node['line'], 'column' => $node['column'],
                    'service_id' => $node['service_id'] ?? null,
                    'entry_scope' => $starts[$key] ?? null,
                ];
                foreach ($outgoing($key) as $edge) {
                    if (count($snapshotEdges) >= 250000) throw new \RuntimeException('Graph export exceeds 250000 edges.');
                    $snapshotEdges[] = [
                        'from' => $key, 'to' => $edge['target_key'], 'path' => $edge['path'],
                        'line' => $edge['line'], 'column' => $edge['column'] + 1,
                        'evidence' => $edge['evidence'],
                    ];
                }
            }
            ($this->graphObserver)([
                'schema_version' => '1', 'capability' => 'full_source_call_graph',
                'extension_version' => ArchitectureGraphExtension::VERSION,
                'complete' => $unresolved === [] && $this->serviceConfigurationComplete,
                'source_files' => count($files), 'max_depth' => $graph->maxDepth,
                'nodes' => $snapshotNodes, 'edges' => $snapshotEdges,
                ...$comments->export($snapshotNodes, $snapshotEdges),
                'unknown' => array_values(array_unique(array_map(static fn (array $issue): string => $issue[2], $unresolved))),
            ]);
        }
        if ($this->policy->inspectionOnly) return;
        $proofs = [];
        $depthWarnings = [];
        $cycleIncomplete = false;
        $reportedCycles = [];
        foreach ($starts as $startKey => $scopeId) {
            $start = $nodes[$startKey];
            $queue = [[$startKey, []]];
            $seen = [$startKey => true];
            $native = \ByteKitsune\MagoNative\Engine::enabled();
            if ($native) {
                $edgeCache = [];
                $callback = function (array $request) use (&$edgeCache, &$nodes, $outgoing, $prefetchDeclaring, $targetKey, $graph, $context): array {
                    $expand = $depth = [];
                    $prefetchDeclaring($request['graph_batch']['expand']);
                    foreach ($request['graph_batch']['expand'] as $key) {
                        $context->cancellation->throwIfCancelled();
                        $edgeCache[$key] = $outgoing($key);
                        $expand[$key] = array_column($edgeCache[$key], 'target_key');
                    }
                    foreach ($request['graph_batch']['depth'] as $key) {
                        $depth[$key] = [];
                        foreach ($nodes[$key]['calls'] as $call) if ($graph->withinRoot(self::targetType($call['to']))) $depth[$key][] = $targetKey($call);
                    }
                    return ['expand' => (object) $expand, 'depth' => (object) $depth];
                };
                $limit = $graph->mode === 'direct' ? 1 : $graph->maxDepth;
                $traversal = \ByteKitsune\MagoNative\Engine::walk($startKey, $limit, $graph->mode === 'transitive', $callback);
                $visits = $traversal['visits'];
                foreach ($visits as $index => $visit) {
                    $seen[$visit['node']] = true;
                    if ($visit['depth'] === 0) continue;
                    $permission = $graph->permission($scopeId, $nodes[$visit['node']]['symbol'], $startCaptures[$startKey]);
                    if ($permission === null) continue;
                    $proof = [];
                    for ($cursor = $index; $visits[$cursor]['parent'] !== null; $cursor = $visits[$cursor]['parent']) {
                        $parent = $visits[$cursor]['parent'];
                        $proof[] = $edgeCache[$visits[$parent]['node']][$visits[$cursor]['edge']];
                    }
                    $proofs[] = [$scopeId, $permission, array_reverse($proof), $nodes[$visit['node']]];
                }
                if ($traversal['depth_warning']) $depthWarnings[$scopeId . ':' . $startKey] = [$start['file'], $start['position'], 'Configured graph depth was reached before traversal completed'];
            }
            for ($index = 0; !$native && $index < count($queue); $index++) {
                $context->cancellation->throwIfCancelled();
                [$current, $proof] = $queue[$index];
                if ($proof !== []) {
                    $permission = $graph->permission($scopeId, $nodes[$current]['symbol'], $startCaptures[$startKey]);
                    if ($permission !== null) {
                        $proofs[] = [$scopeId, $permission, $proof, $nodes[$current]];
                    }
                }
                $limit = $graph->mode === 'direct' ? 1 : $graph->maxDepth;
                if (count($proof) >= $limit) {
                    if ($graph->mode === 'transitive') foreach ($nodes[$current]['calls'] as $call) {
                        if ($graph->withinRoot(self::targetType($call['to'])) && !isset($seen[$targetKey($call)])) {
                            $depthWarnings[$scopeId . ':' . $startKey] = [$start['file'], $start['position'], 'Configured graph depth was reached before traversal completed'];
                            break;
                        }
                    }
                    continue;
                }
                foreach ($outgoing($current) as $edge) {
                    $target = $edge['target_key'];
                    if (isset($seen[$target])) continue;
                    $seen[$target] = true;
                    $queue[] = [$target, [...$proof, $edge]];
                }
            }
            $adjacency = [];
            foreach (array_keys($seen) as $key) {
                $adjacency[$key] = [];
                foreach ($nodes[$key]['calls'] as $call) {
                    $target = $targetKey($call);
                    if (isset($seen[$target], $nodes[$target])) $adjacency[$key][] = $target;
                }
            }
            foreach (GraphCycles::find($adjacency) as $component) {
                $cycleKey = $scopeId . ':' . implode(',', $component);
                if (isset($reportedCycles[$cycleKey])) continue;
                $reportedCycles[$cycleKey] = true;
                $first = $nodes[$component[0]];
                if (count($component) === 1 && $first['bounded_recursion']) {
                    $this->report($context, Level::Note, 'bounded-recursion', "Scope {$scopeId} has a guarded, strictly decreasing self-call in {$first['symbol']}.", $first['file'], $first['position'], $first['position'] + 1);
                    continue;
                }
                $cycleIncomplete = true;
                $names = array_map(static fn (string $key): string => $nodes[$key]['symbol'], array_slice($component, 0, 3));
                $message = "Scope {$scopeId} reaches a recursive call cycle of " . count($component) . ' methods: ' . implode(', ', $names) . (count($component) > 3 ? ', ...' : '') . '. Termination is not proven.';
                $this->report($context, Level::Error, 'recursive-cycle', $message, $first['file'], $first['position'], $first['position'] + 1);
            }
        }
        $reportableProofs = [];
        foreach ($proofs as [$scope, $permission, $proof, $target]) {
            if (strlen(self::proofNote($scope, $permission, $proof, $target, false)) > self::MAX_GRAPH_EVIDENCE_BYTES) {
                $first = $proof[0];
                $unresolved[] = [$first['file'], $first['position'], 'Structured graph proof exceeds 4096 bytes'];
                continue;
            }
            $reportableProofs[] = [$scope, $permission, $proof, $target];
        }
        // The severity is configurable; completeness itself stays recorded in every proof and the attestation.
        $incompleteLevel = match ($graph->incompleteLevel) { 'warning' => Level::Warning, 'note' => Level::Note, default => Level::Error };
        foreach ([...$unresolved, ...array_values($depthWarnings)] as [$file, $position, $reason]) $this->report($context, $incompleteLevel, 'scope-graph-incomplete', 'Call graph coverage is incomplete: ' . $reason, $file, $position, $position + 1);
        $complete = $unresolved === [] && $depthWarnings === [] && !$cycleIncomplete;
        foreach ($reportableProofs as [$scope, $permission, $proof, $target]) $this->reportProof($context, $scope, $permission, $proof, $target, $complete);
        if ($files !== []) {
            $first = reset($files)->getSourceFile();
            $attestation = [
                'schema_version' => '1',
                'extension' => 'byte-kitsune/architecture-graph',
                'version' => ArchitectureGraphExtension::VERSION,
                'capability' => 'scope_graph',
                'complete' => $complete,
                'source_files' => count($files),
            ];
            $note = 'extension-attestation: ' . json_encode($attestation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $end = $first->contents === '' ? 0 : 1;
            $issue = Issue::at('Architecture graph analysis completed.', new SourceLocation($first->path, new Span(0, $end)))->withNote($note);
            $context->report(Level::Note, 'analysis-attestation', $issue);
        }
    }

    /** @param array<string, mixed> $permission @param list<array<string, mixed>> $proof @param array<string, mixed> $target */
    private function reportProof(AfterAnalysisContext $context, string $scope, array $permission, array $proof, array $target, bool $complete): void
    {
        $note = self::proofNote($scope, $permission, $proof, $target, $complete);
        $first = $proof[0];
        $decision = $permission['decision'];
        $message = sprintf('Scope %s reaches %s %s. Policy %s: %s.', $scope, $decision === 'deny' ? 'prohibited' : 'allowed', $target['symbol'], $permission['policy_id'], $permission['rationale']);
        if ($decision === 'deny') {
            $issue = Issue::at($message, new SourceLocation($first['file'], new Span($first['position'], $first['end'])))->withNote($note);
            $context->report(Level::Error, 'scope-forbidden-entrypoint-method', $issue);
            return;
        }
        $participants = [];
        foreach ($proof as $edge) $participants[$edge['path'] . ':' . $edge['line']] = [$edge['file'], $edge['position'], $edge['end']];
        $participants[$target['path'] . ':' . $target['line']] = [$target['file'], $target['position'], $target['position'] + 1];
        ksort($participants);
        $total = count($participants);
        $index = 0;
        foreach ($participants as [$file, $start, $end]) {
            $issue = Issue::at($message . sprintf(' Verified graph participant %d/%d.', ++$index, $total), new SourceLocation($file, new Span($start, $end)))->withNote($note);
            $context->report(Level::Note, 'scope-allowed-entrypoint-method', $issue);
        }
    }

    /** @param array<string, mixed> $permission @param list<array<string, mixed>> $proof @param array<string, mixed> $target */
    private static function proofNote(string $scope, array $permission, array $proof, array $target, bool $complete): string
    {
        $edges = array_map(static fn ($edge) => array_intersect_key($edge, array_flip(['from', 'to', 'path', 'line', 'column', 'evidence'])), $proof);
        $evidence = ['schema_version' => '1', 'scope' => $scope, 'target' => $target['symbol'], 'target_path' => $target['path'], 'target_line' => $target['line'], 'policy_id' => $permission['policy_id'], 'complete' => $complete, 'edges' => $edges];
        if (isset($permission['scope_captures'])) $evidence['scope_captures'] = $permission['scope_captures'];
        return 'graph-evidence: ' . json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function report(AfterAnalysisContext $context, Level $level, string $code, string $message, string $file, int $start, int $end): void
    {
        $context->report($level, $code, Issue::at($message, new SourceLocation($file, new Span($start, $end))));
    }

    /** @param array<string, array{string, string, string}> $properties */
    private static function isContainerGet(Node\Expr\MethodCall $call, array $properties): bool
    {
        if (!$call->name instanceof Node\Identifier || strcasecmp($call->name->toString(), 'get') !== 0) return false;
        $property = self::thisProperty($call->var);
        if ($property === null || !isset($properties[$property])) return false;
        return in_array(strtolower($properties[$property][2]), [
            'psr\\container\\containerinterface',
            'symfony\\component\\dependencyinjection\\containerinterface',
        ], true);
    }

    /** @return array{string, string}|null Concrete class and exact service ID. */
    private function containerTarget(Node\Expr\MethodCall $lookup, GraphPolicy $graph): ?array
    {
        if (!$this->serviceConfigurationComplete || count($lookup->args) !== 1 || $lookup->args[0]->name !== null || $lookup->args[0]->unpack) return null;
        $argument = $lookup->args[0]->value;
        $id = null;
        if ($argument instanceof Node\Scalar\String_) $id = $argument->value;
        elseif ($argument instanceof Node\Expr\ClassConstFetch && $argument->class instanceof Node\Name && $argument->name instanceof Node\Identifier && strcasecmp($argument->name->toString(), 'class') === 0 && !in_array(strtolower($argument->class->toString()), ['self', 'static', 'parent'], true)) {
            $id = ($argument->class->getAttribute('resolvedName') ?? $argument->class)->toString();
        }
        if ($id === null || !isset($this->serviceClassBindings[$id])) return null;
        $class = $this->serviceClassBindings[$id];
        return $graph->withinRoot($class) ? [$class, $id] : null;
    }

    /**
     * A bounded sequence of exact statements proves the local is assigned once,
     * then only used as the receiver of literal calls. Simple arguments cannot
     * mutate or expose that local. Control flow and other statements fail closed.
     *
     * @param list<Node\Stmt> $statements
     * @param array<string, array{string, string, string}> $properties
     * @return array{Node\Expr\MethodCall, list<Node\Expr\MethodCall>, string, string}|null
     */
    private function straightLineContainerCalls(array $statements, array $properties, GraphPolicy $graph): ?array
    {
        if (count($statements) < 2 || count($statements) > 32 || !$statements[0] instanceof Node\Stmt\Expression) return null;
        $assignment = $statements[0]->expr;
        if (!$assignment instanceof Node\Expr\Assign || !$assignment->var instanceof Node\Expr\Variable || !is_string($assignment->var->name) || $assignment->var->name === 'this') return null;
        if (!$assignment->expr instanceof Node\Expr\MethodCall || !self::isContainerGet($assignment->expr, $properties)) return null;
        $target = $this->containerTarget($assignment->expr, $graph);
        if ($target === null) return null;
        $calls = [];
        foreach (array_slice($statements, 1) as $statement) {
            if (!$statement instanceof Node\Stmt\Expression || !$statement->expr instanceof Node\Expr\MethodCall) return null;
            $call = $statement->expr;
            if (!$call->name instanceof Node\Identifier || $call->isPartialFunctionApplication() || !$call->var instanceof Node\Expr\Variable || $call->var->name !== $assignment->var->name) return null;
            foreach ($call->args as $argument) {
                if ($argument->unpack || $argument->byRef || !self::simpleArgument($argument->value, $assignment->var->name)) return null;
            }
            $calls[] = $call;
        }
        return [$assignment->expr, $calls, $target[0], $target[1]];
    }

    /**
     * A literal construction assigns an exact runtime class. The local cannot
     * be reassigned or escape through the supported straight-line statements.
     *
     * @param list<Node\Stmt> $statements
     * @return array{string, list<Node\Expr\MethodCall>}|null
     */
    private static function straightLineConstructedCalls(array $statements, GraphPolicy $graph): ?array
    {
        if (count($statements) < 2 || count($statements) > 32 || !$statements[0] instanceof Node\Stmt\Expression) return null;
        $assignment = $statements[0]->expr;
        if (!$assignment instanceof Node\Expr\Assign || !$assignment->var instanceof Node\Expr\Variable || !is_string($assignment->var->name) || $assignment->var->name === 'this') return null;
        $construction = $assignment->expr;
        if (!$construction instanceof Node\Expr\New_ || !$construction->class instanceof Node\Name || in_array(strtolower($construction->class->toString()), ['self', 'static', 'parent'], true)) return null;
        $targetClass = ($construction->class->getAttribute('resolvedName') ?? $construction->class)->toString();
        if (!$graph->withinRoot($targetClass)) return null;
        $calls = [];
        foreach (array_slice($statements, 1) as $statement) {
            if (!$statement instanceof Node\Stmt\Expression || !$statement->expr instanceof Node\Expr\MethodCall) return null;
            $call = $statement->expr;
            if (!$call->name instanceof Node\Identifier || $call->isPartialFunctionApplication() || !$call->var instanceof Node\Expr\Variable || $call->var->name !== $assignment->var->name) return null;
            foreach ($call->args as $argument) {
                if ($argument->unpack || $argument->byRef || !self::simpleArgument($argument->value, $assignment->var->name)) return null;
            }
            $calls[] = $call;
        }
        return [$targetClass, $calls];
    }

    private static function simpleArgument(Node\Expr $value, string $local): bool
    {
        if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\LNumber || $value instanceof Node\Scalar\DNumber || $value instanceof Node\Expr\ConstFetch) return true;
        if ($value instanceof Node\Expr\Variable) return is_string($value->name) && $value->name !== $local;
        return $value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && strcasecmp($value->name->toString(), 'class') === 0;
    }

    /** @param array<string, array{string, string, string, ?string}> $properties @return array{string, string, ?string}|null */
    private static function receiverBinding(Node\Expr $receiver, string $method, Node\Stmt\Class_ $class, string $className, array $properties): ?array
    {
        if ($receiver instanceof Node\Expr\New_ && $receiver->class instanceof Node\Name && !in_array(strtolower($receiver->class->toString()), ['self', 'static', 'parent'], true)) {
            return [($receiver->class->getAttribute('resolvedName') ?? $receiver->class)->toString(), 'literal temporary instance', null];
        }
        if ($receiver instanceof Node\Expr\Variable && $receiver->name === 'this') {
            if ($class->isFinal()) return [$className, 'final-class this call', null];
            $declared = $class->getMethod($method);
            return $declared !== null && ($declared->isPrivate() || $declared->isFinal())
                ? [$className, 'non-overridable this method', null] : null;
        }
        $property = self::thisProperty($receiver);
        return $property !== null && isset($properties[$property]) ? [$properties[$property][0], $properties[$property][1], $properties[$property][3]] : null;
    }

    /** @param array<string, array{string, string, string, ?string}> $properties @return array{string, string, ?string}|null */
    private static function callbackTarget(Node\Expr $callback, Node\Stmt\Class_ $class, string $className, array $properties): ?array
    {
        if (!$callback instanceof Node\Expr\Array_ || count($callback->items) !== 2) return null;
        [$receiver, $method] = $callback->items;
        if ($receiver === null || $method === null || $receiver->key !== null || $method->key !== null || $receiver->unpack || $method->unpack || !$method->value instanceof Node\Scalar\String_) return null;
        $methodName = $method->value->value;
        if ($methodName === '' || !preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $methodName)) return null;
        $value = $receiver->value;
        if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && strcasecmp($value->name->toString(), 'class') === 0) {
            $classRef = strtolower($value->class->toString());
            if (in_array($classRef, ['static', 'parent'], true)) return null;
            $targetClass = $classRef === 'self' ? $className : ($value->class->getAttribute('resolvedName') ?? $value->class)->toString();
            return [$targetClass . '::' . $methodName, 'literal static callback', null];
        }
        $binding = self::receiverBinding($value, $methodName, $class, $className, $properties);
        return $binding === null ? null : [$binding[0] . '::' . $methodName, 'literal instance callback via ' . $binding[1], $binding[2]];
    }

    /** @param array<string, string|false|null> $cache */
    private function functionTarget(Node\Name $name, string $namespace, GraphPolicy $graph, AfterAnalysisContext $context, array &$cache): string|false|null
    {
        $literal = $name->toString();
        $candidates = $name->isFullyQualified() || $namespace === '' ? [$literal] : [$namespace . '\\' . $literal, $literal];
        foreach ($candidates as $candidate) {
            $key = strtolower($candidate);
            if (!array_key_exists($key, $cache)) {
                $metadata = $context->codebase->getFunction($candidate);
                $path = $metadata === null ? null : $this->policy->relativePath($metadata->location->file);
                $cache[$key] = $metadata === null ? null : ($path !== null && ($graph->sourceRoot === '' || str_starts_with($path, $graph->sourceRoot . '/')) && $graph->withinRoot($metadata->originalName) ? $metadata->originalName : false);
            }
            if ($cache[$key] !== null) return $cache[$key];
        }
        return null;
    }

    private static function namespaceOf(string $name): string
    {
        $separator = strrpos($name, '\\');
        return $separator === false ? '' : substr($name, 0, $separator);
    }

    private static function targetType(string $symbol): string
    {
        return str_starts_with($symbol, 'function:') ? substr($symbol, strlen('function:')) : explode('::', $symbol, 2)[0];
    }

    /** @param array<string, string|false|null> $cache */
    private static function constructorTarget(string $class, AfterAnalysisContext $context, array &$cache): string|false|null
    {
        $key = strtolower($class);
        if (array_key_exists($key, $cache)) return $cache[$key];
        $seen = [];
        $current = $class;
        for ($depth = 0; $depth < 64; $depth++) {
            $currentKey = strtolower($current);
            if (isset($seen[$currentKey])) return $cache[$key] = null;
            $seen[$currentKey] = true;
            $type = $context->codebase->getClass($current);
            if ($type === null || $type->hasIncompleteHierarchy()) return $cache[$key] = null;
            $constructor = $context->codebase->getMethod($current, '__construct');
            if ($constructor !== null) return $cache[$key] = ($constructor->identifier->class ?? $current) . '::__construct';
            if ($type->directParentClass === null) return $cache[$key] = false;
            $current = $type->directParentClass;
        }
        return $cache[$key] = null;
    }

    /** @return array<string, array{string, string, string, ?string}> */
    /**
     * Resolves receivers through the type Mago inferred for the exact receiver expression. Only unions of named
     * class-likes (optionally nullable, `$this`/`static`, intersections or templates bounded by them) qualify; every
     * edge is later expanded over the class hierarchy. Mixed, object, array or callable shapes stay unresolved.
     *
     * @param list<Node\Expr\MethodCall> $calls
     * @param array<string, list<string>|null> $cache
     * @return list<list<string>|null>
     */
    private static function inferredReceiverClasses(\Mago\Sdk\Analyzer\FileAnalysis $file, array $calls, array &$cache): array
    {
        $keys = [];
        $missing = [];
        foreach ($calls as $index => $call) {
            $start = $call->var->getStartFilePos();
            $end = $call->var->getEndFilePos();
            if ($start < 0 || $end < $start) { $keys[$index] = null; continue; }
            $key = $start . ':' . ($end + 1);
            $keys[$index] = $key;
            if (!array_key_exists($key, $cache) && !isset($missing[$key])) $missing[$key] = new Span($start, $end + 1);
        }
        if ($missing !== []) {
            try {
                $types = $file->getMultipleExpressionTypes(array_values($missing));
            } catch (\Mago\Sdk\Exception\InvalidArgumentException) {
                $types = array_fill(0, count($missing), null);
            }
            foreach (array_keys($missing) as $position => $key) $cache[$key] = self::namedClasses($types[$position]);
        }
        return array_map(static fn (?string $key): ?array => $key === null ? null : $cache[$key], $keys);
    }

    /** Mirrors the receiver checks of the call loop for the default service variant: true when the call would need Mago's inferred type. */
    private static function typedReceiverCandidate(Node\Expr $call, Node\Stmt\Class_ $class, string $className, array $properties): bool
    {
        if (!$call->name instanceof Node\Identifier) return false;
        if ($call->var instanceof Node\Expr\Variable && $call->var->name === 'this') return false; // dispatched by hierarchy, type unused
        if ($call->var instanceof Node\Expr\MethodCall && self::isContainerGet($call->var, $properties)) return false;
        if ($call instanceof Node\Expr\MethodCall && self::isContainerGet($call, $properties)) return false;
        return self::receiverBinding($call->var, $call->name->toString(), $class, $className, $properties) === null;
    }

    /** Fills the per-file receiver type cache in one request. A rejected batch is left to the per-method lookups. @param list<Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall> $calls */
    private static function prefetchReceiverTypes(\Mago\Sdk\Analyzer\FileAnalysis $file, array $calls, array &$cache): void
    {
        $missing = [];
        foreach ($calls as $call) {
            $start = $call->var->getStartFilePos();
            $end = $call->var->getEndFilePos();
            if ($start < 0 || $end < $start) continue;
            $key = $start . ':' . ($end + 1);
            if (!array_key_exists($key, $cache)) $missing[$key] = new Span($start, $end + 1);
        }
        foreach (array_chunk($missing, 4096, true) as $chunk) {
            try {
                $types = $file->getMultipleExpressionTypes(array_values($chunk));
            } catch (\Mago\Sdk\Exception\InvalidArgumentException) {
                continue;
            }
            foreach (array_keys($chunk) as $position => $key) $cache[$key] = self::namedClasses($types[$position]);
        }
    }

    /** @return list<string>|null */
    private static function namedClasses(?\Mago\Sdk\Analyzer\Type $type, int $depth = 0): ?array
    {
        if ($type === null) return null;
        $classes = [];
        foreach ($type->atomicTypes as $atomic) {
            if ($atomic instanceof \Mago\Sdk\Analyzer\Type\SimpleAtomicType && $atomic->kind === \Mago\Sdk\Analyzer\Type\SimpleAtomicTypeKind::Null) continue;
            if ($atomic instanceof \Mago\Sdk\Analyzer\Type\GenericParameterType) {
                // A template value is a subtype of its constraint; hierarchy expansion covers every subtype.
                $constraint = $depth < 4 ? self::namedClasses($atomic->constraint, $depth + 1) : null;
                if ($constraint === null) return null;
                foreach ($constraint as $class) $classes[$class] = true;
                continue;
            }
            if ($atomic instanceof \Mago\Sdk\Analyzer\Type\EnumType) {
                $classes[ltrim($atomic->name, '\\')] = true; // an enum or one of its cases
                continue;
            }
            // $this/static and intersections are subtypes of the named class: hierarchy expansion covers them.
            if (!$atomic instanceof \Mago\Sdk\Analyzer\Type\NamedObjectType) return null;
            $classes[ltrim($atomic->name, '\\')] = true;
        }
        return $classes === [] ? null : array_keys($classes);
    }

    /** Classes, enums and function calls in source order. @param list<Node\Stmt> $statements @return array{list<Node\Stmt\Class_>, list<Node\Stmt\Enum_>, list<Node\Expr\FuncCall>} */
    private static function declarationsAndCalls(array $statements): array
    {
        $classes = $enums = $calls = [];
        $stack = array_reverse($statements);
        while (($node = array_pop($stack)) !== null) {
            if ($node instanceof Node\Expr\FuncCall) $calls[] = $node;
            elseif ($node instanceof Node\Stmt\Class_) $classes[] = $node;
            elseif ($node instanceof Node\Stmt\Enum_) $enums[] = $node;
            $children = [];
            foreach ($node->getSubNodeNames() as $field) {
                $value = $node->$field;
                if ($value instanceof Node) $children[] = $value;
                elseif (is_array($value)) foreach ($value as $child) if ($child instanceof Node) $children[] = $child;
            }
            for ($index = count($children) - 1; $index >= 0; --$index) $stack[] = $children[$index];
        }
        return [$classes, $enums, $calls];
    }

    private function injectedProperties(Node\Stmt\Class_ $class, NodeFinder $finder, ?string $serviceId = null): array
    {
        $constructor = $class->getMethod('__construct');
        if ($constructor === null) return [];
        $properties = [];
        $parameters = [];
        // Initialized readonly properties cannot be written, unset or referenced afterwards: PHP throws.
        $immutable = [];
        $readonlyClass = $class->isReadonly();
        $className = $class->namespacedName instanceof Node\Name ? $class->namespacedName->toString() : (string) $class->name;
        foreach ($constructor->params as $position => $parameter) {
            if (!is_string($parameter->var->name)) continue;
            $name = $parameter->var->name;
            $binding = $this->parameterBinding($parameter, $position, $serviceId, $className);
            if ($binding === null) continue;
            $parameters[$name] = $binding;
            $readonly = $parameter->isReadonly() || $readonlyClass;
            if (!$parameter->isPromoted() || !($parameter->isPrivate() ? $class->isFinal() || $readonly : $class->isFinal() && $readonly)) continue;
            $properties[$name] = [$binding[1], $binding[2], $binding[0], $binding[3]];
            if ($readonly) $immutable[$name] = true;
        }
        $declared = [];
        $declaredReadonly = [];
        foreach ($class->getProperties() as $property) {
            $readonly = $property->isReadonly() || $readonlyClass;
            $typeNode = $property->type instanceof Node\NullableType ? $property->type->type : $property->type;
            if ($property->isStatic() || !($property->isPrivate() ? $class->isFinal() || $readonly : $class->isFinal() && $readonly) || !$typeNode instanceof Node\Name) continue;
            $type = ($typeNode->getAttribute('resolvedName') ?? $typeNode)->toString();
            foreach ($property->props as $declaration) if ($declaration->default === null) {
                $declared[$declaration->name->toString()] = $type;
                if ($readonly) $declaredReadonly[$declaration->name->toString()] = true;
            }
        }
        $allowedAssignments = [];
        // Only a leading sequence of exact constructor assignments is attested.
        // Branches, parameter rewrites and later property writes stay unresolved.
        foreach ($constructor->stmts ?? [] as $statement) {
            if (!$statement instanceof Node\Stmt\Expression || !$statement->expr instanceof Node\Expr\Assign) break;
            $assignment = $statement->expr;
            $property = self::thisProperty($assignment->var);
            if ($property === null || !isset($declared[$property]) || !$assignment->expr instanceof Node\Expr\Variable || !is_string($assignment->expr->name)) break;
            $parameter = $assignment->expr->name;
            if (!isset($parameters[$parameter]) || strcasecmp($declared[$property], $parameters[$parameter][0]) !== 0 || isset($properties[$property])) break;
            $properties[$property] = [$parameters[$parameter][1], $parameters[$parameter][2], $parameters[$parameter][0], $parameters[$parameter][3]];
            if (isset($declaredReadonly[$property])) $immutable[$property] = true;
            $allowedAssignments[spl_object_id($assignment)] = true;
        }
        if ($properties === []) return [];
        foreach ($finder->find($class->stmts, static fn (Node $node): bool => $node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp || $node instanceof Node\Expr\AssignRef || $node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc || $node instanceof Node\Expr\PreDec || $node instanceof Node\Expr\PostDec || $node instanceof Node\Stmt\Unset_ || $node instanceof Node\Arg) as $mutation) {
            if ($mutation instanceof Node\Expr\Assign && isset($allowedAssignments[spl_object_id($mutation)])) continue;
            $targets = [];
            if ($mutation instanceof Node\Stmt\Unset_) $targets = $mutation->vars;
            elseif ($mutation instanceof Node\Arg) $targets = [$mutation->value];
            elseif ($mutation instanceof Node\Expr\AssignRef) $targets = [$mutation->var, $mutation->expr];
            else $targets = [$mutation->var];
            foreach ($targets as $target) {
                if ($target instanceof Node\Expr\PropertyFetch && $target->var instanceof Node\Expr\Variable && $target->var->name === 'this' && !$target->name instanceof Node\Identifier) {
                    $properties = array_intersect_key($properties, $immutable);
                    continue;
                }
                $name = self::thisProperty($target);
                if ($name !== null && !isset($immutable[$name])) unset($properties[$name]);
            }
        }
        return $properties;
    }

    /** @return array{string, string, string, ?string}|null Declared type, concrete type, proof and target service ID. */
    private function parameterBinding(Node\Param $parameter, int $position, ?string $serviceId, string $className): ?array
    {
        $typeNode = $parameter->type instanceof Node\NullableType ? $parameter->type->type : $parameter->type;
        if (!$typeNode instanceof Node\Name) return null;
        $type = ($typeNode->getAttribute('resolvedName') ?? $typeNode)->toString();
        if ($serviceId !== null && array_key_exists($position, $this->serviceConstructorBindings[$serviceId] ?? [])) {
            $targetId = $this->serviceConstructorBindings[$serviceId][$position];
            if ($targetId === null || !isset($this->serviceClassBindings[$targetId])) return null;
            $concrete = $this->serviceClassBindings[$targetId];
            return [$type, $concrete, "Symfony service {$serviceId} argument {$position} -> {$targetId} ({$concrete})", $targetId];
        }
        if ($serviceId === null && isset($this->serviceBoundPositions[strtolower($className)][$position])) return null;
        $target = null;
        foreach ($parameter->attrGroups as $group) foreach ($group->attrs as $attribute) {
            $attributeName = ($attribute->name->getAttribute('resolvedName') ?? $attribute->name)->toString();
            if (strcasecmp($attributeName, 'Symfony\\Component\\DependencyInjection\\Attribute\\Target') !== 0) continue;
            if ($target !== null || count($attribute->args) !== 1 || !$attribute->args[0]->value instanceof Node\Scalar\String_) return null;
            $target = $attribute->args[0]->value->value;
        }
        $key = $target === null ? $type : $type . ' $' . ltrim($target, '$');
        $bindingKey = strtolower($key);
        if ($target !== null && !isset($this->classBindings[$bindingKey])) return null;
        $concrete = $this->classBindings[$bindingKey] ?? $type;
        $proof = isset($this->classBindings[$bindingKey]) ? "Symfony service alias {$key} -> {$concrete}" : "constructor-attested property {$type}";
        return [$type, $concrete, $proof, null];
    }

    private static function thisProperty(Node $node): ?string
    {
        return $node instanceof Node\Expr\PropertyFetch && $node->var instanceof Node\Expr\Variable && $node->var->name === 'this' && $node->name instanceof Node\Identifier ? $node->name->toString() : null;
    }

    /** false means an AsAlias attribute exists but cannot be proved from one literal interface class. */
    private static function asAlias(Node\Stmt\Class_ $class): string|false|null
    {
        $found = null;
        foreach ($class->attrGroups as $group) foreach ($group->attrs as $attribute) {
            $name = ($attribute->name->getAttribute('resolvedName') ?? $attribute->name)->toString();
            if (strcasecmp($name, 'Symfony\\Component\\DependencyInjection\\Attribute\\AsAlias') !== 0) continue;
            if ($found !== null || count($attribute->args) !== 1) return false;
            $argument = $attribute->args[0];
            $value = $argument->value;
            if ($argument->name !== null || $argument->unpack || !$value instanceof Node\Expr\ClassConstFetch || !$value->class instanceof Node\Name || !$value->name instanceof Node\Identifier || strcasecmp($value->name->toString(), 'class') !== 0) return false;
            $found = ($value->class->getAttribute('resolvedName') ?? $value->class)->toString();
        }
        return $found;
    }

    private static function nodeKey(string $symbol, ?string $serviceId = null): string
    {
        return strtolower($symbol) . ($serviceId === null ? '' : "\0" . $serviceId);
    }

    /** @return array<string, mixed> */
    private static function edge(string $from, string $to, string $path, string $file, string $source, Node\Expr $call, string $evidence, ?string $serviceId = null): array
    {
        return ['from' => $from, 'to' => $to, 'service_id' => $serviceId, 'path' => $path, 'file' => $file, 'line' => $call->getStartLine(), 'column' => self::column($source, $call->getStartFilePos()), 'position' => $call->getStartFilePos(), 'end' => $call->getEndFilePos() + 1, 'evidence' => $evidence];
    }

    private static function column(string $source, int $position): int
    {
        $lineStart = strrpos(substr($source, 0, $position), "\n");
        return $position - ($lineStart === false ? 0 : $lineStart + 1);
    }

    /** Keeps the cause of a skipped file visible without leaking multi-line engine dumps into the report. */
    private static function parseFailure(\Throwable $error): string
    {
        $message = preg_replace('/\s+/', ' ', trim($error->getMessage())) ?? '';
        $message = preg_replace('/ on unknown line$/', '', $message) ?? $message;
        if ($message === '') $message = $error::class;
        return strlen($message) > 240 ? substr($message, 0, 237) . '...' : $message;
    }
}
