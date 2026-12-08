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
foreach (["MixedReceiver", "OverridableThis"] as $class) {
    if (!str_contains($unknown, "Unresolved instance receiver in App\\Http\\{$class}::run")) throw new RuntimeException("Unproven receiver was accepted for {$class}.");
}
foreach (array_keys($edges) as $edge) if (str_starts_with($edge, "app\\http\\mixedreceiver::") || str_starts_with($edge, "app\\http\\overridablethis::")) throw new RuntimeException("Unproven receiver produced an edge: {$edge}.");
if (!str_contains($unknown, "Inferred receiver type is an interface; implementation dispatch is not modeled: Lib\\Port")) throw new RuntimeException("Interface receiver was not reported.");
foreach (array_keys($edges) as $edge) if (str_starts_with($edge, "app\\http\\interfacereceiver::")) throw new RuntimeException("Interface receiver produced an edge: {$edge}.");
echo "Readonly and inferred receiver resolution passed\n";
' "$output/snapshot.json"
