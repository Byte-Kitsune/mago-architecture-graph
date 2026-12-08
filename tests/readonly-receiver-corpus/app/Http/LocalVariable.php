<?php

namespace App\Http;

use Lib\Store;

final class LocalVariable { public function __construct(private readonly Repository $repository) {} public function run(): void { $store = $this->repository->find(); if ($store !== null) { $store->save(); } } }
