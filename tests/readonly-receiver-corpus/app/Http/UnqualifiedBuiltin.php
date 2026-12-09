<?php

namespace App\Http;

use Lib\Store;

final class UnqualifiedBuiltin { public function run(Store $store): void { array_map(fn () => $store->save(), [1]); usort($items, function ($a, $b) use ($store) { $store->archive(); return 0; }); } }
