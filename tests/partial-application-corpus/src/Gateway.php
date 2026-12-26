<?php
namespace App;
final class Gateway {
    public static function staticExpensive(int $id = 0, int $limit = 0): void {}
    public function expensive(int $id, int $limit): void {}
}
