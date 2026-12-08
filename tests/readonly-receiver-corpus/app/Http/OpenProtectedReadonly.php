<?php

namespace App\Http;

use Lib\Store;

class OpenProtectedReadonly { public function __construct(protected readonly Store $store) {} public function run(): void { $this->store->save(); } }
