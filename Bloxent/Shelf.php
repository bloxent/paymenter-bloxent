<?php

namespace Paymenter\Extensions\Others\Bloxent;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** What there is to have: the list of extensions, checked line by line. */
final class Shelf
{
    public const string LIST = 'https://raw.githubusercontent.com/bloxent/list/main/paymenter.json';

    public static string $list = self::LIST;

    /** Over the open net only with a lock. A list on this very machine is for trying things out. */
    public static function safe(string $url): bool
    {
        $at = parse_url($url);
        $host = strtolower($at['host'] ?? '');

        return $host !== '' && ! isset($at['user']) && (($at['scheme'] ?? '') === 'https' || (($at['scheme'] ?? '') === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true)));
    }

    private static function key(): string
    {
        return 'bloxent.list.'.md5(self::$list);
    }

    public static function forget(): void
    {
        Cache::forget(self::key());
    }

    /** @return array{extensions: array<string, array<string, string>>, kits: list<array<string, mixed>>, wrong: ?string} */
    public static function read(): array
    {
        if (is_array($kept = Cache::get(self::key()))) {
            return $kept;
        }
        $none = ['extensions' => [], 'kits' => [], 'wrong' => null];
        if (! self::safe(self::$list)) {
            return ['wrong' => 'The address of the list has to begin with https.'] + $none;
        }
        try {
            $answer = Http::connectTimeout(5)->timeout(15)->withUserAgent('Bloxent')->get(self::$list);
            $data = $answer->successful() ? $answer->json() : null;
        } catch (Throwable) {
            return ['wrong' => 'The list cannot be reached. Can this server open addresses on the internet?'] + $none;
        }
        if (! is_array($data) || ($data['format'] ?? null) !== 1) {
            return ['wrong' => $answer->successful() ? 'The list cannot be read. Is there a new version of this page?' : "The list answered {$answer->status()}."] + $none;
        }
        $found = ['extensions' => self::rows((array) ($data['extensions'] ?? [])), 'kits' => []] + $none;
        foreach ((array) ($data['kits'] ?? []) as $kit) {
            $in = array_values(array_filter((array) ($kit['extensions'] ?? []), fn ($id): bool => is_string($id) && isset($found['extensions'][$id])));
            if (is_string($kit['name'] ?? null) && $in !== []) {
                $found['kits'][] = ['id' => (string) ($kit['id'] ?? $kit['name']), 'name' => mb_substr($kit['name'], 0, 60), 'description' => mb_substr((string) ($kit['description'] ?? ''), 0, 200), 'extensions' => $in];
            }
        }
        Cache::put(self::key(), $found, 600);

        return $found;
    }

    /** @return array<string, array<string, string>> the newest version of each that fits this Paymenter */
    private static function rows(array $all): array
    {
        $rows = [];
        foreach ($all as $one) {
            $of = fn (string $key): string => is_string($one[$key] ?? null) ? $one[$key] : '';
            $file = $of('file');
            $file = $file !== '' && ! str_contains($file, '://') ? substr(self::$list, 0, (int) strrpos(self::$list, '/') + 1).ltrim($file, '/') : $file;
            if (! is_array($one) || ! preg_match('/^[a-z][a-z0-9-]{0,40}$/D', $of('id')) || ! preg_match('/^\d+(\.\d+){1,3}$/D', $of('version')) || ! preg_match('/^[0-9a-f]{64}$/D', $of('sha256')) || ! self::safe($file) || ($one['withdrawn'] ?? false)) {
                continue;
            }
            $fits = $of('panel') === '' || version_compare((string) config('app.version'), $of('panel'), '>=') || ! preg_match('/^\d/', (string) config('app.version'));
            if ($fits && (! isset($rows[$of('id')]) || version_compare($of('version'), $rows[$of('id')]['version'], '>'))) {
                $source = $of('source');
                $rows[$of('id')] = ['id' => $of('id'), 'name' => mb_substr($of('name') ?: $of('id'), 0, 60), 'description' => mb_substr($of('description'), 0, 300), 'version' => $of('version'), 'file' => $file, 'sha256' => $of('sha256'), 'source' => preg_match('~^https://~', $source) ? $source : '', 'icon' => self::icon($of('icon'))];
            }
        }
        uasort($rows, fn (array $a, array $b): int => strcasecmp(self::plain($a['name']), self::plain($b['name'])));

        return $rows;
    }

    /** A drawing inside the text itself, for an <img>, where it can run nothing and call nobody. Anything else is left out. */
    public static function icon(string $given): string
    {
        return preg_match('~^data:image/svg\+xml;base64,[A-Za-z0-9+/]{16,8000}={0,2}$~D', $given) ? $given : '';
    }

    /** "BloxentBackups" is Backups to a reader. */
    public static function plain(string $name): string
    {
        return strlen($name) > 7 && str_starts_with($name, 'Bloxent') ? substr($name, 7) : $name;
    }
}
