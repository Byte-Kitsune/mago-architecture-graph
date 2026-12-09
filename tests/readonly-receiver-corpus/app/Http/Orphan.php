<?php

namespace App\Http;

use Lib\Store;

class Orphan extends \Missing\Base { public function run(): void { $this->hook(); } public function hook(): void {} }
