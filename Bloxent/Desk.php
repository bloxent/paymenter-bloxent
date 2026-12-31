<?php

namespace Paymenter\Extensions\Others\Bloxent;

use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;

/** Hands a piece of work to a program beside the shop, and reads what it says about it. The work goes on when the page is closed. */
final class Desk
{
    public static function folder(): string
    {
        return storage_path('bloxent');
    }

    private static function php(): ?string
    {
        foreach ([PHP_SAPI === 'cli' ? PHP_BINARY : null, PHP_BINDIR.'/php', (new PhpExecutableFinder)->find(false) ?: null] as $one) {
            if ($one && ! str_contains(basename($one), 'fpm') && @is_executable($one)) {
                return $one;
            }
        }

        return null;
    }

    /** Null when it can work here, else what is missing. */
    public static function missing(): ?string
    {
        return match (true) {
            PHP_OS_FAMILY === 'Windows' => 'This page needs Linux.',
            ! function_exists('proc_open') => 'PHP may not start other programs here (proc_open is switched off).',
            ! class_exists(\ZipArchive::class) => 'PHP has no zip here (php-zip is missing).',
            self::php() === null => 'There is no PHP for the command line here.',
            ! is_writable(base_path('extensions')) || ! is_writable(storage_path()) => 'The folders extensions and storage cannot be written to by the web server.',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private static function json(string $name): array
    {
        $text = @file_get_contents(self::folder()."/$name");

        return is_string($text) ? (array) json_decode($text, true) : [];
    }

    /** Somebody works as long as the lock is held. It falls by itself when the program ends, however it ends. */
    public static function busy(): bool
    {
        $lock = @fopen(self::folder().'/lock', 'r');
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_EX | LOCK_NB);
        fclose($lock);

        return ! $free;
    }

    /** @return array<string, mixed> what is going on, or how the last work ended */
    public static function now(): array
    {
        $now = self::json('now.json');
        if (($now['state'] ?? null) === 'working' && ! self::busy() && time() - (int) ($now['time'] ?? 0) > 8) {
            $now = ['state' => 'cut'] + $now;
        }

        return $now;
    }

    /** @return list<array<string, mixed>> newest first */
    public static function points(): array
    {
        return array_reverse(array_values((array) (self::json('memory.json')['points'] ?? [])));
    }

    /** @param array<string, mixed> $job */
    public static function start(array $job): void
    {
        if ($why = self::missing()) {
            throw new RuntimeException($why);
        }
        $home = self::folder();
        is_dir($home) || mkdir($home, 0700, true);
        if (self::busy() || (self::now()['state'] ?? null) === 'working') {
            throw new RuntimeException('Something is being done already. Wait until it is finished.');
        }
        // It works from a copy of itself: this very page may be what gets a new version.
        $own = "$home/run";
        is_dir($own) || mkdir($own, 0700);
        foreach (['work.php', 'shop.php', 'database.php'] as $file) {
            copy(__DIR__."/work/$file", "$own/$file") || throw new RuntimeException('The folder storage cannot be written to.');
        }
        $put = function (string $name, array $what) use ($home): void {
            file_put_contents("$home/$name.new", json_encode($what, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) !== false && chmod("$home/$name.new", 0600) && rename("$home/$name.new", "$home/$name") || throw new RuntimeException('The folder storage cannot be written to.');
        };
        $put('job.json', $job);
        $put('now.json', ['state' => 'working', 'time' => time(), 'words' => $job['words'] ?? '', 'busy' => 'Beginning', 'steps' => []]);
        $away = proc_open(['sh', '-c', 'if command -v setsid >/dev/null 2>&1; then setsid "$@" & else nohup "$@" & fi', 'sh', self::php(), '-d', 'memory_limit=512M', "$own/work.php", base_path()],
            [['file', '/dev/null', 'r'], ['file', "$home/log", 'w'], ['file', "$home/log", 'a']], $pipes, base_path());
        if (! is_resource($away) || proc_close($away) !== 0) {
            $put('now.json', ['state' => 'failed', 'time' => time(), 'words' => $job['words'] ?? '', 'steps' => [], 'wrong' => 'The program for the work could not be started.']);
            throw new RuntimeException('The program for the work could not be started.');
        }
    }
}
