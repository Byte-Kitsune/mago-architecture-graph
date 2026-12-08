<?php

namespace App\Http;

use Lib\Store;

final class MixedReceiver { public function run(mixed $value): void { $value->save(); } }
