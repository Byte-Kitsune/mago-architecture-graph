<?php

namespace App\Shadow;

use Lib\Store;

/** Shadows the builtin inside this namespace: unqualified calls bind here, so the closure stays deferred. */
function array_map(callable $callback, array $items): array { return $items; }

final class Shadowed { public function run(Store $store): void { array_map(fn () => $store->save(), [1]); } }
