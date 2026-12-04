<?php

header('Content-Type: text/plain');

$private = '/home1/dchays/ryan-private';

echo "PHP working: YES\n";
echo "PHP version: " . PHP_VERSION . "\n";

echo "Private folder exists: ";
echo is_dir($private) ? "YES\n" : "NO\n";

echo "Private folder writable: ";
echo is_writable($private) ? "YES\n" : "NO\n";

echo "Config file exists: ";
echo is_file($private . '/config.php') ? "YES\n" : "NO\n";

echo "Config file readable: ";
echo is_readable($private . '/config.php') ? "YES\n" : "NO\n";

echo "Session support: ";
echo function_exists('session_start') ? "YES\n" : "NO\n";
