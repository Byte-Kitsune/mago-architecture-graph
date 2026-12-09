<?php

declare(strict_types=1);

use ByteKitsune\MagoArchitectureGraph\ArchitectureGraphExtension;
use Mago\Sdk\Worker;

require dirname(__DIR__) . '/source-autoload.php';

$output = getenv('MAGO_GRAPH_SNAPSHOT');
// Without a destination (report parity runs), the snapshot is discarded.
(new Worker(ArchitectureGraphExtension::inspect(
    __DIR__,
    ['app/Http', 'app/Shadow'],
    static function (array $snapshot) use ($output): void {
        if (is_string($output) && $output !== '') file_put_contents($output, json_encode($snapshot, JSON_THROW_ON_ERROR));
    },
)))->run();
