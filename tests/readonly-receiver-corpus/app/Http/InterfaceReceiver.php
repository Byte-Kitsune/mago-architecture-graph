<?php

namespace App\Http;

use Lib\Port;

final class InterfaceReceiver { public function run(Port $port): void { $port->load(); } }
