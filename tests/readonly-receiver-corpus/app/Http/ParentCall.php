<?php

namespace App\Http;

use Lib\Store;

final class ParentCall extends \Lib\BaseStore { public function run(): void { parent::archive(); } }
