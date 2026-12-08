<?php

namespace App\Http;

use Lib\Store;

readonly class ReadonlyClass { public function __construct(private Store $store) {} public function run(): void { $this->store->save(); } }
