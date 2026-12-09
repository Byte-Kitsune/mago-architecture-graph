<?php

namespace App\Http;

use Lib\Store;

final class EnumReceiver { public function run(string $raw): void { TaskType::tryFrom($raw)?->getValue(); TaskType::Contract->getValue(); TaskType::cases(); } }
