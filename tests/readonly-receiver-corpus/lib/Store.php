<?php
namespace Lib;
abstract class BaseStore { public function archive(): void {} }
final class Store extends BaseStore { public function load(): Store { return $this; } public function save(): void {} }
interface Port { public function load(): void; }
final class PortImplementation implements Port { public function load(): void {} }
