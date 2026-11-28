<?php
spl_autoload_register(function ($class) {
    $coreFile = __DIR__ . '/' . $class . '.php';
    if (file_exists($coreFile)) {
        require_once $coreFile;
        return;
    }

    $moduleDirs = glob(__DIR__ . '/../modules/*', GLOB_ONLYDIR);
    foreach ($moduleDirs as $dir) {
        $file = $dir . '/' . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once __DIR__ . '/../includes/helpers.php';
