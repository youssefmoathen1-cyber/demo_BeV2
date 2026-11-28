<?php
/** Remove UTF-8 BOM from PHP files (BOM before <?php sends output and breaks sessions). */
$root = dirname(__DIR__);
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') continue;
    $path = $file->getPathname();
    $data = file_get_contents($path);
    if (substr($data, 0, 3) === "\xEF\xBB\xBF") {
        file_put_contents($path, substr($data, 3));
        $count++;
    }
}
echo "BOM removed from {$count} PHP files\n";
