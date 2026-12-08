<?php

namespace App\Http;

use Lib\Store;

final class ChainedReceiver { public function __construct(private readonly Store $store) {} public function run(): void { $this->store->load()->save(); } }
