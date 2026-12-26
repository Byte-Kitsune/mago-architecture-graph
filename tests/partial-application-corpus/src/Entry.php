<?php
namespace App;
function expensiveFunction(int $id, int $limit): void { Gateway::staticExpensive(); }
final class Entry {
    public function __construct(private Gateway $gateway) {}
    public function pipeStatic(): void { 1 |> Gateway::staticExpensive(?, 2); }
    public function pipeMethod(): void { 1 |> $this->gateway->expensive(?, 2); }
    public function pipeFunction(): void { 1 |> expensiveFunction(?, 2); }
    public function pipeFirstClass(): void { 1 |> Gateway::staticExpensive(...); }
    public function pipeArrow(): void { 1 |> (fn(int $id) => Gateway::staticExpensive($id)); }
    public function pipeMap(): void { [1] |> \array_map(fn(int $id) => Gateway::staticExpensive($id), ?); }
    public function pipeVariadic(): void { 1 |> Gateway::staticExpensive(2, ...); }
    public function callback(): void { \array_map(Gateway::staticExpensive(?, 2), [1]); }
    public function argument(): void { $later = \max(Gateway::staticExpensive(), ?); }
    public function deferredStatic(): void { $later = Gateway::staticExpensive(?, 2); }
    public function deferredMethod(): void { $later = $this->gateway->expensive(?, 2); }
    public function deferredVariadic(): void { $later = Gateway::staticExpensive(2, ...); }
}
