<?php
// Does one piece of work on the shop from outside: work.php <folder of Paymenter>. What to do lies in job.json beside, what happens is written to now.json.
// The shop itself is asked in programs of their own, so that an extension that breaks everything cannot break this one.
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED);
umask(0022); // what is put in must be readable for the web server; the folder of this program is closed to others
set_time_limit(0);
$base = rtrim((string) ($argv[1] ?? ''), '/');
$home = dirname(__DIR__);
if ($base === '' || ! is_file("$base/artisan") || ! chdir($base)) { fwrite(STDERR, "no Paymenter there\n"); exit(2); }

final class No extends RuntimeException {}

final class Work
{
    private const array KINDS = ['server' => 'Servers', 'gateway' => 'Gateways', 'other' => 'Others'];
    private const int KEEP = 10;
    private array $memory;
    private array $now;

    public function __construct(private readonly string $home, private readonly array $job)
    {
        $this->memory = (array) json_decode((string) @file_get_contents("$home/memory.json"), true) + ['points' => [], 'came' => []];
        $this->now = ['state' => 'working', 'time' => time(), 'words' => (string) ($job['words'] ?? ''), 'busy' => 'Beginning', 'steps' => []];
        $this->write();
        foreach (scandir("$home/run") ?: [] as $one) { in_array($one, ['.', '..', 'work.php', 'shop.php', 'database.php'], true) || $this->clear("$home/run/$one"); }
    }

    private function save(string $name, string $bytes): void
    {
        $new = "$this->home/$name.new";
        if (@file_put_contents($new, $bytes) !== strlen($bytes) || ! rename($new, "$this->home/$name")) { throw new No('The folder storage cannot be written to. Is the disk full?'); }
    }

    private function write(): void { $this->save('now.json', (string) json_encode(['time' => time()] + $this->now, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)); }
    private function remember(): void { $this->save('memory.json', (string) json_encode($this->memory, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)); }
    private function busy(string $text): void { $this->now['busy'] = $text; $this->write(); }
    private function step(bool $good, string $name, string $text): void { $this->now['steps'][] = ['good' => $good, 'name' => $name, 'text' => $text]; $this->write(); }
    private static function ended(string $text): string { $text = rtrim($text); return $text === '' || preg_match('/[.!?]$/D', $text) ? $text : "$text."; }

    public function end(?string $wrong): void
    {
        unset($this->now['busy']);
        $this->now = ['state' => $wrong === null ? 'done' : 'failed', 'wrong' => $wrong] + $this->now;
        $this->write();
    }

    /** One question to the shop. $in is a file for its input, $out one for what it writes. */
    private function ask(array $words, ?string $in = null, ?string $out = null): array
    {
        $errors = tempnam("$this->home/run", 'err');
        $said = $out ?? tempnam("$this->home/run", 'out');
        try {
            $it = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "$this->home/run/shop.php", ...$words], [['file', $in ?? '/dev/null', 'r'], ['file', $said, 'w'], ['file', $errors, 'w']], $pipes, getcwd());
            $code = is_resource($it) ? proc_close($it) : 1;
            if ($out !== null) { return ['code' => $code]; }
            $lines = explode("\n", trim((string) file_get_contents($said)));
            $answer = json_decode((string) end($lines), true);
            if (! is_array($answer)) { throw new No('The shop gave no answer. '.self::ended(mb_substr(trim(strtok((string) file_get_contents($errors), "\n") ?: 'It ended without a word'), 0, 400))); }
            if (isset($answer['wrong'])) { throw new No(self::ended($answer['wrong'].(isset($answer['at']) ? " ({$answer['at']})" : ''))); }

            return $answer;
        } finally {
            @unlink($errors);
            $out === null && @unlink($said);
        }
    }

    private function alive(): array
    {
        try { return $this->ask(['alive']); } catch (No $e) { return ['codes' => [], 'errors' => [$e->getMessage()]]; }
    }

    private static function worse(array $before, array $after): ?string
    {
        if ($after['codes'] === [] && $before['codes'] !== []) { return self::ended($after['errors'][0] ?? 'The shop no longer starts'); }
        $new = array_values(array_diff($after['errors'], $before['errors']))[0] ?? null;
        foreach ($after['codes'] as $path => $code) {
            if ($code >= 500 && ($before['codes'][$path] ?? 200) < 500) { return "The page $path answers $code.".($new ? ' '.self::ended($new) : ''); }
        }

        return $new === null ? null : self::ended($new);
    }

    private function clear(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) { @unlink($dir); return; }
        foreach (is_dir($dir) ? array_diff(scandir($dir) ?: [], ['.', '..']) : [] as $one) { $this->clear("$dir/$one"); }
        @rmdir($dir);
    }

    private function tar(string $from, string $name, string $to): void
    {
        $it = proc_open(['tar', '-cf', $to, '-C', $from, $name], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($it) || proc_close($it) !== 0) { @unlink($to); throw new No("$name could not be packed. Is the disk full?"); }
    }

    private function fetch(string $url): string
    {
        $most = 60 * 1048576;
        $web = stream_context_create(['http' => ['timeout' => 30, 'follow_location' => 1, 'max_redirects' => 5, 'user_agent' => 'Bloxent', 'ignore_errors' => false], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        for ($try = 1; $try <= 3; $try++) {
            $bytes = @file_get_contents($url, false, $web, 0, $most + 1);
            if (is_string($bytes) && $bytes !== '') { return strlen($bytes) > $most ? throw new No('The file is larger than 60 MB.') : $bytes; }
            $try < 3 && sleep(2);
        }
        throw new No('The file could not be downloaded.');
    }

    /** Reads the zip, refuses what does not belong, and packs what is left the way the shop takes it. */
    private function pack(array $wish): array
    {
        $file = $wish['path'] ?? null;
        $mine = "$this->home/run/".bin2hex(random_bytes(6));
        mkdir($mine);
        try {
            if ($file === null) {
                $bytes = $this->fetch($wish['file']);
                if (! hash_equals($wish['sha256'], hash('sha256', $bytes))) { throw new No('The file is not the listed one. Nothing was changed.'); }
                file_put_contents($file = "$mine/it.zip", $bytes) === strlen($bytes) || throw new No('The disk is full.');
            }
            $zip = new ZipArchive;
            if ($zip->open($file, ZipArchive::RDONLY) !== true) { throw new No('This is not a zip file.'); }
            if ($zip->numFiles > 5000) { throw new No('There are too many files in it.'); }
            $room = 200 * 1048576; $files = []; $found = [];
            for ($at = 0; $at < $zip->numFiles; $at++) {
                $path = str_replace('\\', '/', (string) $zip->getNameIndex($at));
                if (str_ends_with($path, '/') || str_starts_with($path, '__MACOSX/')) { continue; }
                $link = $zip->getExternalAttributesIndex($at, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000;
                if ($link || preg_match('/[\x00-\x1f:]/', $path) || array_intersect(explode('/', $path), ['', '.', '..'])) { throw new No('It holds a file that has no business in an extension: '.preg_replace('/[^\x20-\x7e]/', '?', $path).'. Nothing was installed.'); }
                // Counted while it is unpacked: what the zip says about itself may be wrong.
                $in = $zip->getStreamIndex($at); $content = $in ? stream_get_contents($in, $room + 1) : false;
                if (! is_string($content)) { throw new No('The zip file is damaged.'); }
                if (($room -= strlen($content)) < 0) { throw new No('Unpacked it is larger than 200 MB. Nothing was installed.'); }
                $files[$path] = $content;
                if (str_ends_with($path, '.php') && substr_count($path, '/') <= 2 && preg_match('/^\s*namespace\s+Paymenter\\\\Extensions\\\\(Servers|Gateways|Others)\\\\([A-Z][A-Za-z0-9]{0,63})\s*;/m', $content, $m) && basename($path) === "$m[2].php") {
                    $found[] = [substr($path, 0, -strlen("$m[2].php")), array_search($m[1], self::KINDS, true), $m[2], $content];
                }
            }
            if (count($found) !== 1) { throw new No($found === [] ? 'There is no extension for Paymenter in it.' : 'There are several extensions in it. Unpack it and take them one by one.'); }
            [$from, $kind, $name, $code] = $found[0];
            $of = fn (string $key): string => preg_match('/ExtensionMeta\(.*?\b'.$key.'\s*:\s*(?:\'([^\']*)\'|"([^"]*)")/s', $code, $m) ? ($m[2] ?? $m[1]) : '';
            if (isset($wish['version']) && $of('version') !== $wish['version']) { throw new No("This is version {$of('version')}, and the list says {$wish['version']}. Nothing was changed."); }
            foreach ($files as $path => $content) {
                if ($from !== '' && ! str_starts_with($path, $from)) { continue; }
                $to = "$mine/$name/".substr($path, strlen($from));
                is_dir(dirname($to)) || mkdir(dirname($to), 0755, true);
                file_put_contents($to, $content) === strlen($content) || throw new No('The disk is full.');
                chmod($to, 0644);
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$mine/$name", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $one) { $one->isDir() && chmod($one->getPathname(), 0755); }
            chmod("$mine/$name", 0755);
            $this->tar($mine, $name, $tar = "$mine.tar");

            return ['key' => "$kind/$name", 'kind' => $kind, 'name' => $name, 'version' => $of('version'), 'author' => $of('author'), 'tar' => $tar, 'id' => $wish['id'] ?? null];
        } finally {
            $this->clear($mine);
        }
    }

    private function begin(string $words, array $items): int
    {
        $this->ask(['may', ...array_map(fn (array $i): string => "{$i['kind']}/{$i['name']}", $items)]);
        $number = max([0, ...array_column($this->memory['points'], 'number')]) + 1;
        $this->busy('Copying the database and what will change');
        $sql = "$this->home/$number.sql.gz";
        $code = $this->ask(['save', "$this->home/run/database.php"], null, $sql)['code'];
        $last = '';
        if ($code === 0 && $in = @gzopen($sql, 'rb')) { while (($line = gzgets($in, 1 << 20)) !== false) { $last = $line; } gzclose($in); }
        if (! str_starts_with($last, '-- whole ')) { @unlink($sql); throw new No('The database could not be copied, so nothing was changed. Is the disk full?'); }
        foreach ($items as $item) {
            $item['was'] === null || $this->tar('extensions/'.self::KINDS[$item['kind']], $item['name'], "$this->home/$number-{$item['kind']}-{$item['name']}.tar");
        }
        $this->memory['points'][] = ['number' => $number, 'time' => time(), 'words' => $words, 'items' => $items, 'undone' => false, 'whole' => false];
        while (count($this->memory['points']) > self::KEEP) { $this->drop(array_shift($this->memory['points'])['number']); }
        $this->remember();

        return $number;
    }

    private function drop(int $number): void
    {
        foreach ([...(glob("$this->home/$number.*") ?: []), ...(glob("$this->home/$number-*") ?: [])] as $file) { @unlink($file); }
    }

    private function &point(int $number): array
    {
        foreach ($this->memory['points'] as $at => $one) { if ($one['number'] === $number) { return $this->memory['points'][$at]; } }
        throw new No('That step is not kept any more.');
    }

    /** The tables that something new made before it failed. */
    private function tidy(array $marks): void
    {
        file_put_contents($in = "$this->home/run/marks", (string) json_encode($marks));
        try { $this->ask(['unmark'], $in); } finally { @unlink($in); }
    }

    private function back(int $number, array $item): void
    {
        [$kind, $name] = [$item['kind'], $item['name']];
        if ($item['was'] === null) {
            $this->ask(['take', $kind, $name]);
            $this->ask(['forget', $kind, $name]);
        } else {
            $this->ask(['swap', $kind, $name], "$this->home/$number-$kind-$name.tar");
            $item['state'] === 'none' || $this->ask(['switch', $kind, $name, $item['state']]);
        }
    }

    /** @return array<string, array> */
    private function there(): array
    {
        return array_column(array_map(fn (array $one): array => $one + ['key' => "{$one['kind']}/{$one['name']}"], $this->ask(['look'])['all']), null, 'key');
    }

    public function put(array $wishes): void
    {
        $this->busy('Looking at your shop');
        $there = $this->there(); $before = $this->alive(); $packs = []; $failed = [];
        foreach ($wishes as $wish) {
            $this->busy('Fetching '.$wish['name']);
            try {
                $pack = $this->pack($wish); $old = $there[$pack['key']] ?? null;
                if ($old) {
                    if ($old['version'] === 'builtin') { throw new No("{$pack['name']} belongs to Paymenter itself."); }
                    if (version_compare($old['version'], $pack['version'], '>')) { throw new No("{$old['version']} is installed, and this is the older {$pack['version']}."); }
                    if ($old['author'] !== $pack['author']) { throw new No("The one you have is made by {$old['author']}. Remove it first if you want this one."); }
                }
                $packs[$pack['key']] = $pack;
            } catch (No $e) { $failed[] = $wish['name']; $this->step(false, $wish['name'], $e->getMessage()); }
        }
        if ($packs === []) { throw new No('Nothing was changed.'); }
        $items = array_values(array_map(fn (array $p): array => ['kind' => $p['kind'], 'name' => $p['name'], 'was' => $there[$p['key']]['version'] ?? null, 'now' => $p['version'], 'state' => $there[$p['key']]['state'] ?? 'none'], $packs));
        $number = $this->begin($this->now['words'], $items); $done = [];
        foreach (array_values($packs) as $at => $pack) {
            $item = $items[$at]; [$kind, $name] = [$pack['kind'], $pack['name']];
            $this->busy(($item['was'] === null ? 'Putting in ' : 'Updating ').$name);
            $marks = null;
            try {
                $item['was'] === null && $marks = $this->ask(['marks']);
                $this->ask(['swap', $kind, $name], $pack['tar']);
                $this->ask(['tell', $kind, $name, $item['was'] === null ? 'installed' : 'upgraded', (string) $item['was']]);
                $item['was'] === null && $kind === 'other' && $this->ask(['tell', $kind, $name, 'on']);
                $this->ask(['fresh']);
                if ($why = self::worse($before, $this->alive())) { throw new No($why); }
                $done[] = $item;
                $pack['id'] && $this->memory['came'][$pack['key']] = $pack['id'];
                $this->step(true, $name, $item['was'] === null ? ($kind === 'other' ? "{$pack['version']} is in and on" : "{$pack['version']} is in. Set it up under ".self::KINDS[$kind].', new') : ($item['was'] === $pack['version'] ? "{$pack['version']} was put in anew" : "{$item['was']} is {$pack['version']} now"));
            } catch (No $e) {
                $failed[] = $name;
                try { $this->back($number, $item); $marks && $this->tidy($marks); $this->step(false, $name, self::ended($e->getMessage()).' It is as it was before.'); }
                catch (No $also) { $done[] = $item; $this->step(false, $name, self::ended($e->getMessage()).' It could not be put back either: '.$also->getMessage()); }
            }
            @unlink($pack['tar']);
        }
        try { $this->ask(['fresh']); } catch (No) {}
        if ($done === []) {
            array_pop($this->memory['points']); $this->drop($number); $this->remember();
            throw new No('Nothing was changed.');
        }
        $point = &$this->point($number); $point['items'] = $done; $point['whole'] = true; $this->remember();
        if ($failed !== []) { throw new No(implode(', ', $failed).' did not work here. The rest is done.'); }
    }

    public function turn(string $what, string $kind, string $name): void
    {
        $this->busy('Looking at your shop');
        try { $there = $this->there(); } catch (No $e) {
            if ($what === 'on') { throw $e; }
            // A shop that does not start cannot say what is on. What lies there is enough for the rest.
            $there = array_column(array_map(fn (array $one): array => $one + ['key' => "{$one['kind']}/{$one['name']}"], $this->ask(['lying'])['all']), null, 'key');
        }
        $old = $there["$kind/$name"] ?? throw new No("$name is not there any more.");
        if ($what === 'remove' && $old['version'] === 'builtin') { throw new No("$name belongs to Paymenter itself."); }
        if ($what === 'on') {
            $before = $this->alive(); $this->busy("Turning on $name");
            try { $this->ask(['tell', $kind, $name, 'on']); $this->ask(['fresh']); $why = self::worse($before, $this->alive()); } catch (No $e) { $why = $e->getMessage(); }
            if ($why) { $this->ask(['switch', $kind, $name, 'off']); throw new No(self::ended($why)." So $name is off again."); }
            $this->step(true, $name, 'is on');
        } elseif ($what === 'off') {
            $this->busy("Pausing $name");
            try { $this->ask(['tell', $kind, $name, 'off']); } catch (No) {
                try { $this->ask(['switch', $kind, $name, 'off']); } catch (No) {
                    // It ends PHP before the shop can be asked: out of the way for a moment, switched off, and back.
                    $this->tar('extensions/'.self::KINDS[$kind], $name, $tar = "$this->home/run/aside.tar");
                    $this->ask(['take', $kind, $name]);
                    try { $this->ask(['switch', $kind, $name, 'off']); } finally { $this->ask(['swap', $kind, $name], $tar); @unlink($tar); }
                }
            }
            try { $this->ask(['fresh']); } catch (No) {}
            $this->step(true, $name, 'is paused. Settings and data stay');
        } else {
            $number = $this->begin($this->now['words'], [['kind' => $kind, 'name' => $name, 'was' => $old['version'], 'now' => null, 'state' => $old['state']]]);
            $this->busy("Taking out $name");
            try { $this->ask(['tell', $kind, $name, 'away']); } catch (No $e) { $this->step(false, $name, 'could not clean up after itself: '.$e->getMessage()); }
            $this->ask(['take', $kind, $name]); $this->ask(['forget', $kind, $name]); $this->ask(['fresh']);
            unset($this->memory['came']["$kind/$name"]);
            $point = &$this->point($number); $point['whole'] = true; $this->remember();
            $this->step(true, $name, 'is taken out');
        }
    }

    public function undo(int $number, bool $database): void
    {
        $first = $this->point($number);
        if ($first['undone']) { throw new No('That was undone already.'); }
        // Going back over a step goes back over everything after it too, the newest first.
        $over = array_reverse(array_filter($this->memory['points'], fn (array $p): bool => $p['number'] >= $number && ! $p['undone']));
        $this->ask(['may', ...array_unique(array_merge(...array_map(fn (array $p): array => array_map(fn (array $i): string => "{$i['kind']}/{$i['name']}", $p['items']), $over)))]);
        if ($database) {
            $this->busy('Copying the database as it is now');
            $code = $this->ask(['save', "$this->home/run/database.php"], null, "$this->home/before-undo.sql.gz")['code'];
            if ($code !== 0) { throw new No('The database as it is now could not be copied. Nothing was changed.'); }
        }
        foreach ($over as $one) {
            foreach ($one['items'] as $item) {
                $this->busy("Putting back {$item['name']}");
                $this->back($one['number'], $item);
                $this->step(true, $item['name'], $item['was'] === null ? 'is gone again' : "is {$item['was']} again");
            }
            $point = &$this->point($one['number']); $point['undone'] = true; unset($point); $this->remember();
        }
        if ($database) {
            $this->busy('Putting back the database');
            $this->ask(['load', "$this->home/run/database.php"], "$this->home/$number.sql.gz");
            $this->step(true, 'Database', 'is back at '.gmdate('Y-m-d H:i', $first['time']).' UTC');
        }
        $this->ask(['fresh']);
        $alive = $this->alive();
        if ($alive['codes'] === [] || max($alive['codes']) >= 500) { throw new No('It was undone, but the shop does not open. '.self::ended($alive['errors'][0] ?? '')); }
    }

    public function check(): void
    {
        $this->busy('Opening the pages of your shop');
        $alive = $this->alive();
        foreach ($alive['codes'] as $path => $code) { $code >= 500 && $this->step(false, 'Shop', "The page $path answers $code"); }
        foreach (array_slice($alive['errors'], 0, 8) as $error) { $this->step(false, 'Error', $error); }
        $alive['codes'] !== [] && $alive['errors'] === [] && max($alive['codes']) < 500 && $this->step(true, 'Shop', 'opens');
        if ($alive['codes'] !== []) { foreach ($this->ask(['state'])['state'] as $one) { $this->step($one['good'], $one['what'], $one['text']); } }
        $room = @disk_free_space('.');
        is_float($room) && $room < 1073741824 && $this->step(false, 'Disk', 'only '.round($room / 1048576).' MB are left');
        if (array_filter($this->now['steps'], fn (array $s): bool => ! $s['good'])) { throw new No('Not everything is right.'); }
    }
}

$lock = fopen("$home/lock", 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) { exit(3); }
$job = (array) json_decode((string) @file_get_contents("$home/job.json"), true);
@unlink("$home/job.json");
$work = new Work($home, $job);
try {
    // blx in a terminal holds the same one. Never both at once.
    $other = fopen('artisan', 'r');
    for ($n = 0; ! flock($other, LOCK_EX | LOCK_NB); $n++) { $n < 20 ? sleep(1) : throw new No('blx is at work in this shop. Try again when it is finished.'); }
    match ($job['do'] ?? '') {
        'put' => $work->put($job['wishes']),
        'on', 'off', 'remove' => $work->turn($job['do'], $job['kind'], $job['name']),
        'undo' => $work->undo((int) $job['number'], (bool) $job['database']),
        'check' => $work->check(),
        default => throw new No('That is no work I know.'),
    };
    $work->end(null);
} catch (Throwable $e) {
    $work->end($e instanceof No ? $e->getMessage() : 'It stopped: '.mb_substr($e->getMessage(), 0, 400).' ('.basename($e->getFile()).':'.$e->getLine().')');
} finally {
    foreach ($job['wishes'] ?? [] as $wish) { isset($wish['path']) && @unlink($wish['path']); }
}
