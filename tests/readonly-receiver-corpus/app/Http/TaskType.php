<?php

namespace App\Http;

use Lib\Store;

enum TaskType: string { case Contract = 'contract'; public function getValue(): string { return $this->label(); } private function label(): string { return $this->value; } }
