<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/suite.php';
echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
