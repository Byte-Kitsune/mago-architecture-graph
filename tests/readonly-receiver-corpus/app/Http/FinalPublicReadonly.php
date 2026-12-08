<?php

namespace App\Http;

use Lib\Store;

final class FinalPublicReadonly { public function __construct(public readonly Store $store) {} public function run(): void { $this->store->save(); } }
