<?php

declare(strict_types=1);

$failures = 0;
$checks = 0;

function check(bool $condition, string $message): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "ok   {$message}\n";
        return;
    }
    $failures++;
    echo "FAIL {$message}\n";
}

if (!function_exists('yourls_get_option')) {
    function yourls_get_option(string $name): mixed
    {
        return $GLOBALS['test_options'][$name] ?? false;
    }
    function yourls_add_option(string $name, mixed $value): bool
    {
        $GLOBALS['test_options'][$name] = $value;
        return true;
    }
    function yourls_update_option(string $name, mixed $value): bool
    {
        $GLOBALS['test_options'][$name] = $value;
        return true;
    }
}
