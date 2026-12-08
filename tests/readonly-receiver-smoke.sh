#!/usr/bin/env sh
# Readonly receivers: initialized readonly properties cannot be replaced, so calls through them are proven.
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
foreach ($snapshot["edges"] as $edge) $edges[$edge["from"] . " -> " . $edge["to"]] = true;
$unknown = implode("\n", $snapshot["unknown"]);
foreach (["readonlyclass", "passedasargument", "nullabledependency", "declaredreadonly", "finalpublicreadonly"] as $class) {
    if (!isset($edges["app\\http\\{$class}::run -> lib\\store::save"])) throw new RuntimeException("Missing readonly receiver edge for {$class}.");
    if (str_contains(strtolower($unknown), "unresolved instance receiver in app\\http\\{$class}::run")) throw new RuntimeException("Readonly receiver stayed unresolved for {$class}.");
}
foreach (["MutablePassedByArgument", "OpenProtectedReadonly", "ChainedReceiver"] as $class) {
    if (!str_contains($unknown, "Unresolved instance receiver in App\\Http\\{$class}::run")) throw new RuntimeException("Unproven receiver was accepted for {$class}.");
}
if (isset($edges["app\\http\\mutablepassedbyargument::run -> lib\\store::save"]) || isset($edges["app\\http\\openprotectedreadonly::run -> lib\\store::save"])) throw new RuntimeException("Unproven receiver produced an edge.");
echo "Readonly receiver resolution passed\n";
' "$output/snapshot.json"
