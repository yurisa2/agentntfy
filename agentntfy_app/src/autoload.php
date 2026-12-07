<?php
declare(strict_types=1);

// PSR-4 autoloader for the AgentNtfy\ namespace (shared by index.php and tests).
spl_autoload_register(static function (string $class): void {
    $prefix = 'AgentNtfy\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
