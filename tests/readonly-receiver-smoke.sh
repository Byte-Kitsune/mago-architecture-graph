#!/usr/bin/env sh
# Readonly receivers are proven by the constructor; other receivers fall back to the type Mago inferred for the receiver expression.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
php_bin=${PHP_BIN:-php}
mago_bin=${MAGO_BIN:-$root/vendor/bin/mago}
export PATH="$(dirname -- "$php_bin"):$PATH"
output=$(mktemp -d)
trap 'rm -rf "$output"' EXIT
export MAGO_GRAPH_SNAPSHOT="$output/snapshot.json"
"$mago_bin" --workspace "$root/tests/readonly-receiver-corpus" analyze --reporting-format json > "$output/report.json" 2>/dev/null || true
"$php_bin" -r '
$snapshot = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$edges = [];
$evidence = [];
foreach ($snapshot["edges"] as $edge) { $edges[$edge["from"] . " -> " . $edge["to"]] = true; $evidence[$edge["from"] . " -> " . $edge["to"]] = $edge["evidence"] ?? null; }
$unknown = implode("\n", $snapshot["unknown"]);
foreach (["readonlyclass", "passedasargument", "nullabledependency", "declaredreadonly", "finalpublicreadonly"] as $class) {
    if (!isset($edges["app\\http\\{$class}::run -> lib\\store::save"])) throw new RuntimeException("Missing readonly receiver edge for {$class}.");
    if (str_contains(strtolower($unknown), "unresolved instance receiver in app\\http\\{$class}::run")) throw new RuntimeException("Readonly receiver stayed unresolved for {$class}.");
}
// Without a constructor proof, the receiver falls back to the type Mago inferred for the exact expression.
foreach (["mutablepassedbyargument", "openprotectedreadonly", "chainedreceiver", "localvariable", "parameterreceiver"] as $class) {
    if (($evidence["app\\http\\{$class}::run -> lib\\store::save"] ?? null) !== "Mago inferred receiver type Lib\\Store") throw new RuntimeException("Missing inferred receiver edge for {$class}.");
}
if (!isset($edges["app\\http\\overridablethis::run -> app\\http\\overridablethis::hook"], $edges["app\\http\\overridablethis::run -> app\\http\\overridingchild::hook"])) throw new RuntimeException("Overridable this dispatch was not expanded over the class hierarchy.");
if (!str_contains($unknown, "Class hierarchy is incomplete or too large for dispatch of App\\Http\\Orphan::hook")) throw new RuntimeException("Incomplete class hierarchy was accepted.");
foreach (["MixedReceiver"] as $class) {
    if (!str_contains($unknown, "Unresolved instance receiver in App\\Http\\{$class}::run")) throw new RuntimeException("Unproven receiver was accepted for {$class}.");
}
foreach (array_keys($edges) as $edge) if (str_starts_with($edge, "app\\http\\mixedreceiver::") || str_starts_with($edge, "app\\http\\orphan::")) throw new RuntimeException("Unproven receiver produced an edge: {$edge}.");
if (!isset($edges["app\\http\\interfacereceiver::run -> lib\\portimplementation::load"])) throw new RuntimeException("Interface receiver was not dispatched to its implementation.");
if (!isset($edges["app\\http\\inheritedmethod::run -> lib\\basestore::archive"])) throw new RuntimeException("Inherited method was not resolved to its declaration.");
if (!isset($edges["app\\http\\parentcall::run -> lib\\basestore::archive"])) throw new RuntimeException("parent:: call was not resolved.");
foreach (["app\\http\\unqualifiedbuiltin::run -> lib\\store::save", "app\\http\\unqualifiedbuiltin::run -> lib\\basestore::archive", "app\\http\\nullsafereceiver::run -> lib\\store::save"] as $edge) if (!isset($edges[$edge])) throw new RuntimeException("Missing eager builtin or nullsafe edge: {$edge}.");
if (!str_contains($unknown, "Nested or indirect dispatch in App\\Http\\DeferredClosure::run") || isset($edges["app\\http\\deferredclosure::run -> lib\\store::save"])) throw new RuntimeException("Deferred closure was treated as invoked.");
if (!str_contains($unknown, "Nested or indirect dispatch in App\\Shadow\\Shadowed::run") || isset($edges["app\\shadow\\shadowed::run -> lib\\store::save"])) throw new RuntimeException("Shadowed builtin was treated as the global function.");
foreach (["app\\http\\enumreceiver::run -> app\\http\\tasktype::getvalue", "app\\http\\tasktype::getvalue -> app\\http\\tasktype::label", "app\\http\\staticfactory::run -> app\\http\\loggable::with"] as $edge) if (!isset($edges[$edge])) throw new RuntimeException("Missing enum or static-return edge: {$edge}.");
if (str_contains($unknown, "EnumReceiver::run") || str_contains($unknown, "TaskType::") || str_contains($unknown, "StaticFactory::run")) throw new RuntimeException("Enum or static-return dispatch stayed incomplete.");
echo "Readonly and inferred receiver resolution passed\n";
' "$output/snapshot.json"
