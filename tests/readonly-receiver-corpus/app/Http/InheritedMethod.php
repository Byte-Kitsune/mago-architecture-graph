<?php

namespace App\Http;

use Lib\Store;

final class InheritedMethod { public function run(Store $store): void { $store->archive(); } }
