<?php

namespace App\Http;

use Lib\Store;

abstract class Loggable { public static function create(): static { return new static(); } public function with(): static { return $this; } }
final class LoggerData extends Loggable {}
final class StaticFactory { public function run(): void { LoggerData::create()->with()->with(); } }
