<?php

namespace App\Http;

use Lib\Store;

final class MutablePassedByArgument { public function __construct(private Store $store) {} public function run(): void { \sort($this->store); $this->store->save(); } }
