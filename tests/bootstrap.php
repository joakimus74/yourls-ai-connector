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
