<?php

namespace App\Http;

use Lib\Store;

class OverridableThis { public function run(): void { $this->hook(); } public function hook(): void {} }
