<?php

declare(strict_types=1);

/** 判断源码打包时需要跳过的依赖、构建产物及本地敏感文件。 */
function shouldExclude(string $relativePath): bool
{
    $parts = explode('/', $relativePath);
    foreach ($parts as $part) {
        if (in_array($part, ['node_modules', 'dist', '.git', '.turbo', '.vite'], true)) {
            return true;
        }
    }
    $name = end($parts);
    return $name === 'dist.zip' || (str_starts_with($name, '.env') && str_ends_with($name, '.local'));
}

/** 将工作区文件加入压缩包；不跟随符号链接，避免将外部文件或依赖打入包内。 */
function addSourceFiles(ZipArchive $zip, string $root, string $directory): int
{
    $count = 0;
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isDot() || $entry->isLink()) {
            continue;
        }
        $path = $entry->getPathname();
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
        if (shouldExclude($relative)) {
            continue;
        }
        if ($entry->isDir()) {
            $count += addSourceFiles($zip, $root, $path);
        } elseif ($entry->isFile()) {
            if (!$zip->addFile($path, 'admin/' . $relative)) {
                throw new RuntimeException('无法加入文件：' . $relative);
            }
            $count++;
        }
    }
    return $count;
}

$root = realpath(dirname(__DIR__));
$outputDir = realpath(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'update_data');
if ($root === false || $outputDir === false || !class_exists(ZipArchive::class)) {
    fwrite(STDERR, "无法找到源码目录、update_data 目录或 PHP zip 扩展。\n");
    exit(1);
}
$output = $outputDir . DIRECTORY_SEPARATOR . 'admin-source-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
$zip = new ZipArchive();
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "无法创建压缩包。\n");
    exit(1);
}
try {
    $count = addSourceFiles($zip, $root, $root);
    if (!$zip->close()) {
        throw new RuntimeException('压缩包写入失败');
    }
    printf("打包完成：%s（%d 个文件）\n", $output, $count);
} catch (Throwable $error) {
    $zip->close();
    if (is_file($output)) {
        unlink($output);
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
