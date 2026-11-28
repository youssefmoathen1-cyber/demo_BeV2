<?php
/** Remove UTF-8 BOM and any leading whitespace before <?php in PHP files. */
$root = dirname(__DIR__);
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') continue;
    $path = $file->getPathname();
    $data = file_get_contents($path);
    $clean = preg_replace('/^\xEF\xBB\xBF\s*(?=<\?php)/', '', $data, 1, $n1);
    $clean = preg_replace('/^\s+(?=<\?php)/', '', $clean, 1, $n2);
    if ($clean !== $data) {
        file_put_contents($path, $clean);
        $count++;
    }
}
echo "Fixed leading output in {$count} PHP files\n";
