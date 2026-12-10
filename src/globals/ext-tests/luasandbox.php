<?php

declare(strict_types=1);

assert(class_exists('LuaSandbox'));

$sandbox = new LuaSandbox();
$sandbox->setMemoryLimit(10 * 1024 * 1024);
$fn = $sandbox->loadString('return 1 + 2, "ok"');
assert($fn->call() === [3, 'ok']);
