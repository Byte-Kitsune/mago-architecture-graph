<?php

namespace App\Http;

use Lib\Store;

final class NullsafeReceiver { public function __construct(private readonly Repository $repository) {} public function run(): void { $this->repository->find()?->save(); } }
