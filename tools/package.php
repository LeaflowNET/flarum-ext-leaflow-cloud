<?php

if (PHP_SAPI !== 'cli') exit(1);
chdir(dirname(__DIR__));
$version = $argv[1] ?? '';
if (!preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|RC)\d+)?$/D', $version)) {
    throw new InvalidArgumentException('Usage: php tools/package.php 1.0.0-RC1 [output-directory]');
}
date_default_timezone_set('UTC');
$dir = $argv[2] ?? 'releases';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Cannot create release directory');
$dir = realpath($dir);
$manifest = json_decode(file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['version'] = $version;
$paths = [
    'composer.json', 'extend.php', 'admin.less', 'forum.less', 'README.md', 'CHANGELOG.md',
    'locale/en.yml', 'locale/zh-Hans.yml', 'js/dist/admin.js', 'js/dist/forum.js',
    ...glob('src/*.php'), ...glob('migrations/*.php'),
];
sort($paths);
$name = "leaflow-flarum-cloud-$version.zip";
$archive = new ZipArchive();
$tmp = tempnam($dir, '.build-');
try {
    if ($archive->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot open ZIP');
    foreach ($paths as $file) {
        if (!is_file($file) || is_link($file) || realpath($file) !== getcwd().'/'.$file) {
            throw new RuntimeException("Expected a regular file: $file");
        }
        $data = $file === 'composer.json'
            ? json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
            : file_get_contents($file);
        if (!$data || preg_match('~(?:/Users/|/Volumes/|localhost:|127\.0\.0\.1:|sourceMappingURL=|BEGIN [A-Z ]*PRIVATE KEY-----\s+[A-Za-z0-9+/]{20}|Bearer [a-zA-Z0-9_.-]{20})~', $data)) {
            throw new RuntimeException("Empty file, development reference or sensitive data: $file");
        }
        if (!$archive->addFromString($file, $data) || !$archive->setMtimeName($file, gmmktime(0, 0, 0, 1, 1, 2000))) {
            throw new RuntimeException("Cannot package $file");
        }
        $archive->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, 0100644 << 16);
    }
    if (!$archive->close() || !chmod($tmp, 0644) || !rename($tmp, "$dir/$name")) throw new RuntimeException('Cannot finish release');
} finally {
    if (is_file($tmp)) unlink($tmp);
}
$checksum = hash_file('sha256', "$dir/$name")."  $name\n";
if (!file_put_contents("$dir/$name.sha256", $checksum)) throw new RuntimeException('Cannot write checksum');
echo $checksum;
