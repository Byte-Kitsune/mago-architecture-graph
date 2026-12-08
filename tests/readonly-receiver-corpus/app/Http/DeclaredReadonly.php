<?php

namespace App\Http;

use Lib\Store;

final class DeclaredReadonly { private readonly Store $store; public function __construct(Store $store) { $this->store = $store; } public function run(): void { $this->notify($this->store); $this->store->save(); } private function notify(Store $store): void {} }
