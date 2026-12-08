<?php

namespace App\Http;

use Lib\Store;

final class ParameterReceiver { public function run(Store $store): void { $store->save(); } }
