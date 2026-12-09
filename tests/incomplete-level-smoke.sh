#!/usr/bin/env sh
# scope_graph.incomplete_level lowers the severity of scope-graph-incomplete without hiding it.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
php_bin=${PHP_BIN:-php}
mago_bin=${MAGO_BIN:-$root/vendor/bin/mago}
export PATH="$(dirname -- "$php_bin"):$PATH"
corpus="$root/tests/incomplete-level-corpus.tmp"
output=$(mktemp -d)
trap 'rm -rf "$output" "$corpus"' EXIT
rm -rf "$corpus"
cp -R "$root/tests/dispatch-corpus" "$corpus"
"$php_bin" -r '$p = $argv[1]; $policy = json_decode(file_get_contents($p), true, 512, JSON_THROW_ON_ERROR); $policy["scope_graph"]["incomplete_level"] = "warning"; file_put_contents($p, json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));' "$corpus/policy.json"
cd "$corpus"
"$mago_bin" analyze --reporting-format json --minimum-report-level note > "$output/report.json" 2>/dev/null || true
"$php_bin" -r '
$issues = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["issues"];
$incomplete = array_values(array_filter($issues, fn ($issue) => str_ends_with($issue["code"], "/scope-graph-incomplete")));
if (count($incomplete) !== 14) throw new RuntimeException("Incomplete findings were hidden or changed: " . count($incomplete));
foreach ($incomplete as $issue) if (strtolower((string) $issue["level"]) !== "warning") throw new RuntimeException("Incomplete finding kept level " . json_encode($issue["level"]));
foreach ($issues as $issue) if (str_ends_with($issue["code"], "/scope-forbidden-entrypoint-method")) {
    $proof = json_decode(substr($issue["notes"][0], strlen("graph-evidence: ")), true, 512, JSON_THROW_ON_ERROR);
    if (($proof["complete"] ?? null) !== false) throw new RuntimeException("A lowered severity certified an incomplete proof as complete.");
}
echo "Configurable incomplete level passed\n";
' "$output/report.json"
