<?php

namespace App\Http;

use Lib\Store;

final class NullableDependency { public function __construct(private readonly ?Store $store) {} public function run(): void { $this->store->save(); } }
