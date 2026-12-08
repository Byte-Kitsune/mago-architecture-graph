<?php

namespace App\Http;

use Lib\Store;

final class PassedAsArgument { public function __construct(private readonly Store $store) {} public function run(): void { new Consumer($this->store); \array_key_exists(0, [$this->store]); $this->store->save(); } }
