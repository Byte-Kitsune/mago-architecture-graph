<?php

namespace App\Http;

use Lib\Store;

final class DeferredClosure { public function run(Store $store): \Closure { return fn () => $store->save(); } }
