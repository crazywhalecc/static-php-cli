<?php

declare(strict_types=1);

assert(function_exists('wikidiff2_do_diff'));
assert(function_exists('wikidiff2_inline_json_diff'));

$table = wikidiff2_do_diff("hello world\n", "hello php\n", 2);
assert(is_string($table));
assert(str_contains($table, 'world'));
assert(str_contains($table, 'php'));

$json = wikidiff2_inline_json_diff("hello world\n", "hello php\n", 2);
assert(is_string($json));
$decoded = json_decode($json, true);
assert(is_array($decoded) && isset($decoded['diff']));
