<?php
namespace Lib;
final class Store { public function load(): Store { return $this; } public function save(): void {} }
interface Port { public function load(): void; }
