<?php

namespace Leaflow\Cloud;

use Flarum\Foundation\Paths;
use RuntimeException;

final class Credentials
{
    private string $file;

    public function __construct(private Paths $paths, private ?string $demoFile = null)
    {
        $this->file = $paths->storage.'/leaflow-cloud/account.json';
    }

    public function source(): string
    {
        if (is_file($this->file)) {
            return 'saved';
        }
        if ($this->demoFile !== null) {
            return 'demo';
        }

        return getenv('LEAFLOW_CREDENTIALS') ? 'server' : 'missing';
    }

    public function projectKey(): ?string
    {
        try {
            $account = $this->load();
            return $account->project ?? $account->id;
        } catch (\Throwable) {
            return null;
        }
    }

    public function load(): ServiceAccount
    {
        $path = match ($this->source()) {
            'saved' => $this->file,
            'demo' => $this->demoFile,
            default => (string) getenv('LEAFLOW_CREDENTIALS'),
        };
        if ((!str_starts_with($path, '/') && !preg_match('~^[a-zA-Z]:[\\\\/]~', $path))
            || !is_file($path) || !is_readable($path) || !$this->isPrivate($path)) {
            throw new RuntimeException('Missing Leaflow credentials.');
        }

        return ServiceAccount::parse(file_get_contents($path));
    }

    // Non-standard Flarum installations may serve the entire project directory.
    private function isPrivate(string $path): bool
    {
        $public = realpath($this->paths->public);
        $actual = realpath($path);
        return $public !== false && $actual !== false
            && !str_starts_with(strtolower($actual.DIRECTORY_SEPARATOR), strtolower($public.DIRECTORY_SEPARATOR));
    }

    public function save(#[\SensitiveParameter] string $json): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create credentials directory.');
        }
        if (!$this->isPrivate($dir)) {
            throw new RuntimeException('Credential storage must be outside the web root.');
        }
        $tmp = tempnam($dir, 'sa-');
        if (!$tmp) {
            throw new RuntimeException('Cannot create temporary file.');
        }
        try {
            if (dirname($tmp) !== realpath($dir) || !chmod($tmp, 0600)
                || file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $this->file)) {
                throw new RuntimeException('Cannot save credentials.');
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public function remove(): void
    {
        if (is_file($this->file) && !unlink($this->file)) {
            throw new RuntimeException('Cannot remove credentials.');
        }
    }
}
