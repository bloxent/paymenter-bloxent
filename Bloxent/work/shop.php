<?php
// Runs inside a Paymenter, as the owner of its files. The first word says what to do, the last line of the answer is JSON.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', 'stderr');
$say = function (array $what): never { fwrite(STDOUT, "\n".json_encode($what, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n"); exit(0); };
// Some mistakes end PHP before anybody can catch them. Then this is the last word.
register_shutdown_function(function (): void {
    $last = error_get_last();
    if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        fwrite(STDOUT, "\n".json_encode(['wrong' => mb_substr(strtok($last['message'], "\n"), 0, 600), 'at' => str_replace('/app/', '', $last['file']).':'.$last['line']], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
    }
});
$do = $argv[1] ?? '';
$kinds = ['server' => 'Servers', 'gateway' => 'Gateways', 'other' => 'Others'];
$valid = fn (string $kind, string $name = '', string $rest = ''): string => isset($kinds[$kind]) && preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/D', $name) ? "extensions/$kinds[$kind]/$name" : $say(['wrong' => 'That is not the name of an extension.']);

// What lies on the disk, read as text: code that is broken cannot stop this.
$lying = function () use ($kinds): array {
    $all = [];
    foreach ($kinds as $kind => $folder) {
        foreach (glob("extensions/$folder/*/") ?: [] as $dir) {
            $name = basename($dir);
            $text = is_file("$dir$name.php") ? (string) file_get_contents("$dir$name.php", false, null, 0, 262144) : '';
            if ($text === '' || ! preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/D', $name)) { continue; }
            $meta = preg_match('/#\[\\\\?(?:[\w\\\\]+\\\\)?ExtensionMeta\((.*?)\)\]/s', $text, $m) ? $m[1] : '';
            $of = fn (string $key): string => preg_match('/\b'.$key.'\s*:\s*([\'"])(.*?)(?<!\\\\)\1/s', $meta, $v) ? stripslashes($v[2]) : '';
            $all["$kind/$name"] = ['kind' => $kind, 'name' => $name, 'title' => $of('name') ?: $name, 'version' => $of('version'), 'author' => $of('author'), 'url' => $of('url'), 'state' => 'none', 'uses' => 0];
        }
    }
    ksort($all);

    return $all;
};

/** Without the shop itself: folders change places. $1 kind, $2 name; the new folder comes as a tar on stdin, the old one goes to a place beside. */
$beside = 'extensions/.blx';
$gone = function (string $dir) use (&$gone): void {
    if (is_link($dir) || is_file($dir)) { @unlink($dir); return; }
    if (! is_dir($dir)) { return; }
    foreach (scandir($dir) as $one) { if ($one !== '.' && $one !== '..') { $gone("$dir/$one"); } }
    @rmdir($dir);
};
if ($do === 'swap' || $do === 'take') {
    $at = $valid($argv[2] ?? '', $argv[3] ?? '');
    is_dir(dirname($at)) || @mkdir(dirname($at), 0755, true);
    is_link($at) && $say(['wrong' => "$at is a link to somewhere else. Take it away yourself first."]);
    is_dir($beside) || @mkdir($beside, 0700) || $say(['wrong' => 'The folder extensions cannot be written to.']);
    $new = $beside.'/new-'.bin2hex(random_bytes(6));
    if ($do === 'swap') {
        mkdir($new, 0700);
        $tar = proc_open(['tar', '-xf', '-', '-C', $new, '--no-same-owner'], [0 => STDIN, 1 => STDERR, 2 => STDERR], $pipes);
        if (! is_resource($tar) || proc_close($tar) !== 0 || ! is_dir("$new/".basename($at))) { $gone($new); $say(['wrong' => 'The files could not be written. Is there room on the disk?']); }
    }
    $old = $beside.'/old-'.bin2hex(random_bytes(6));
    $had = is_dir($at);
    if ($had && ! @rename($at, $old)) { $gone($new); $say(['wrong' => "$at cannot be moved. It belongs to another user."]); }
    if ($do === 'swap' && ! @rename("$new/".basename($at), $at)) { $had && rename($old, $at); $gone($new); $say(['wrong' => "$at cannot be written."]); }
    $gone($new); $gone($old);
    @rmdir($beside);
    foreach (glob('storage/framework/views/*.php') ?: [] as $view) { @unlink($view); }
    $say(['had' => $had]);
}
// Asked before anything else happens: an extension that was told to go has thrown its data away, so its folder must be able to go too.
if ($do === 'may') {
    foreach (array_slice($argv, 2) as $one) {
        $at = $valid(...explode('/', "$one/", 3));
        is_link($at) && $say(['wrong' => "$at is a link to somewhere else. Take it away yourself first."]);
        $up = is_dir(dirname($at)) ? dirname($at) : 'extensions';
        foreach (array_filter([$up, 'extensions', is_dir($at) ? $at : null]) as $dir) {
            is_writable($dir) || $say(['wrong' => "$dir belongs to another user, so it cannot be changed. Give it to the user of the shop: chown -R ".(function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] ?? 'www-data' : 'www-data').' '.getcwd()."/$dir"]);
        }
    }
    $say(['ok' => true]);
}
if ($do === 'lying') { $say(['all' => array_values($lying())]); }

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$errors = [];
// Paymenter keeps quiet about an extension that cannot start and only writes it into its log.
$app['events']->listen(Illuminate\Log\Events\MessageLogged::class, function ($one) use (&$errors): void {
    if (in_array($one->level, ['error', 'critical', 'alert', 'emergency'], true)) {
        $why = $one->context['exception'] ?? null;
        $errors[] = mb_substr($one->message, 0, 400).($why instanceof Throwable ? ' ('.str_replace(getcwd().'/', '', $why->getFile()).':'.$why->getLine().')' : '');
    }
});
try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $row = fn (string $kind, string $name) => App\Models\Extension::where('type', $kind)->where('extension', $name);
    $tables = fn (): array => array_map(fn ($one): string => $one->n, Illuminate\Support\Facades\DB::select("select table_name n from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'"));
    $drop = fn (array $some) => $some === [] || Illuminate\Support\Facades\Schema::withoutForeignKeyConstraints(fn () => array_map(fn (string $one) => Illuminate\Support\Facades\DB::statement('DROP TABLE IF EXISTS `'.str_replace('`', '``', $one).'`'), $some));
    // Before something new comes in, and after it failed: the tables it made in between go again, and the notes about them.
    if ($do === 'marks') { $say(['tables' => $tables(), 'last' => (int) Illuminate\Support\Facades\DB::table('migrations')->max('id')]); }
    if ($do === 'unmark') {
        $was = json_decode((string) stream_get_contents(STDIN), true);
        is_array($was['tables'] ?? null) && $was['tables'] !== [] && is_int($was['last'] ?? null) || $say(['wrong' => 'That is no list of tables.']);
        $new = array_values(array_diff($tables(), $was['tables']));
        $drop($new);
        Illuminate\Support\Facades\DB::table('migrations')->where('id', '>', $was['last'])->delete();
        $say(['gone' => $new]);
    }
    if ($do === 'look') {
        $all = $lying();
        foreach (App\Models\Extension::all() as $one) {
            $key = "$one->type/$one->extension";
            // The core of Paymenter also lives outside of the folder; what has no files here is not ours to speak of.
            if (isset($all[$key])) { $all[$key]['uses']++; $all[$key]['state'] = $one->enabled || $all[$key]['state'] === 'on' ? 'on' : 'off'; }
        }
        $say(['version' => (string) config('app.version'), 'name' => (string) config('app.name'), 'url' => (string) config('app.url'), 'php' => PHP_VERSION, 'all' => array_values($all), 'errors' => $errors]);
    }
    if ($do === 'alive') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $codes = [];
        foreach (['/', '/login', '/admin'] as $path) {
            $codes[$path] = $kernel->handle(Illuminate\Http\Request::create(rtrim((string) config('app.url'), '/').$path))->getStatusCode();
        }
        $say(['codes' => $codes, 'errors' => array_values(array_unique($errors))]);
    }
    if ($do === 'tell') {
        [$kind, $name, $what, $from] = [$argv[2], $argv[3], $argv[4], $argv[5] ?? ''];
        $valid($kind, $name);
        $class = "Paymenter\\Extensions\\$kinds[$kind]\\$name\\$name";
        class_exists($class) || $say(['wrong' => "$class is not there."]);
        $one = $row($kind, $name)->first();
        $settings = $one?->settings()->get()->mapWithKeys(fn ($s) => [$s->key => $s->value])->all() ?? [];
        $it = new $class($settings);
        if ($what === 'installed' || $what === 'upgraded') { method_exists($it, $what) && ($what === 'installed' ? $it->installed() : $it->upgraded($from ?: null)); }
        if ($kind === 'other' && $what === 'on') {
            $one ??= new App\Models\Extension;
            if (! $one->enabled) {
                $one->forceFill(['name' => $one->name ?: $name, 'extension' => $name, 'type' => $kind, 'enabled' => true])->save();
                method_exists($it, 'enabled') && $it->enabled($one);
            }
        }
        if ($what === 'off' && $one) { $row($kind, $name)->get()->each(function ($r) use ($it): void { method_exists($it, 'disabled') && rescue(fn () => $it->disabled($r)); $r->update(['enabled' => false]); }); }
        if ($what === 'on' && $kind !== 'other' && $one) { $row($kind, $name)->get()->each->update(['enabled' => true]); }
        if ($what === 'away') { method_exists($it, 'uninstalled') && $it->uninstalled(); $row($kind, $name)->get()->each->delete(); }
        $say(['ok' => true, 'errors' => $errors]);
    }
    // Only the switch, without a word to the extension: it may be the one that is broken.
    if ($do === 'switch') {
        $valid($argv[2], $argv[3]);
        // Taken out, it is only marked as deleted, and its settings are still there.
        $argv[2] === 'other' && ! $row('other', $argv[3])->exists() && $row('other', $argv[3])->onlyTrashed()->latest('id')->first()?->restore();
        $say(['ok' => $row($argv[2], $argv[3])->update(['enabled' => $argv[4] === 'on'])]);
    }
    if ($do === 'forget') { $valid($argv[2], $argv[3]); $row($argv[2], $argv[3])->get()->each->delete(); $say(['ok' => true]); }
    if ($do === 'fresh') { Illuminate\Support\Facades\Artisan::call('view:clear'); Illuminate\Support\Facades\Artisan::call('queue:restart'); $say(['ok' => true]); }
    if ($do === 'save') {
        require $argv[2];
        $out = fopen('php://stdout', 'wb');
        stream_filter_append($out, 'zlib.deflate', STREAM_FILTER_WRITE, ['window' => 31, 'level' => 5]);
        $counts = Bloxent\Shop\Dump::write(Bloxent\Shop\Dump::connection(), function (string $name, string $sql) use ($out): void { $sql !== '' && fwrite($out, $sql) === false && throw new RuntimeException('The copy could not be written.'); });
        fwrite($out, '-- whole '.array_sum($counts)."\n");
        fclose($out);
        exit(0);
    }
    if ($do === 'load') {
        require $argv[2];
        $in = fopen('php://stdin', 'rb');
        stream_filter_append($in, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]);
        $done = (new Bloxent\Shop\Load($in))->database();
        // What came later has no place in the older database: its migration would run again and find its table there.
        $drop($done['left']);
        $say($done);
    }
    if ($do === 'state') {
        $set = fn (string $key) => App\Models\Setting::where('key', $key)->first()?->value;
        $state = [];
        $last = $set('last_scheduler_run');
        $ago = $last ? (int) abs(now()->diffInMinutes(Illuminate\Support\Carbon::parse($last))) : null;
        $state[] = ['what' => 'Scheduler', 'good' => $ago !== null && $ago < 10, 'text' => $ago === null ? 'never ran. Bills and letters need the cron job of Paymenter' : ($ago < 10 ? 'runs' : "ran last $ago minutes ago. Bills and letters wait for the cron job of Paymenter")];
        if (config('queue.default') === 'database') {
            $waits = Illuminate\Support\Facades\DB::table('jobs')->where('available_at', '<', time() - 600)->count();
            $state[] = ['what' => 'Queue', 'good' => $waits === 0, 'text' => $waits === 0 ? 'works' : "$waits jobs wait for more than ten minutes. Is the queue worker running?"];
        }
        config('app.debug') && $state[] = ['what' => 'Debug', 'good' => false, 'text' => 'APP_DEBUG is on: errors show visitors what is inside. Set it to false in .env'];
        $say(['state' => $state]);
    }
    if ($do === 'pair') {
        $code = trim((string) stream_get_contents(STDIN));
        $all = App\Models\Server::where('extension', 'BloxentBridge')->get();
        $to = fn (?string $code): ?string => json_decode((string) base64_decode(strtr(substr((string) $code, 8), '-_', '+/')), true)['u'] ?? null;
        $has = fn ($s): ?string => $s->settings()->where('key', 'code')->first()?->value;
        // The one for this panel gets the new code; one without any may be used; another panel keeps its own.
        $one = $all->first(fn ($s) => $has($s) && $to($has($s)) === $to($code)) ?? $all->first(fn ($s) => ! $has($s)) ?? new App\Models\Server;
        $one->exists || $one->forceFill(['name' => 'Panel', 'extension' => 'BloxentBridge', 'type' => 'server', 'enabled' => true])->save();
        $was = $has($one);
        foreach (['code' => $code] + ($one->wasRecentlyCreated ? ['days' => '7', 'signin' => '1', 'console' => '1', 'design' => '1'] : []) as $key => $value) { $one->settings()->updateOrCreate(['key' => $key], ['value' => $value, 'encrypted' => $key === 'code']); }
        $good = App\Helpers\ExtensionHelper::getExtension('server', 'BloxentBridge', App\Models\Server::find($one->id)->settings)->testConfig();
        // A code that does not work is not kept. What was there before is there again.
        if ($good !== true) {
            if ($one->wasRecentlyCreated) {
                $one->settings()->delete();
                $one->forceDelete();
            } elseif ($was !== null) {
                $one->settings()->updateOrCreate(['key' => 'code'], ['value' => $was, 'encrypted' => true]);
            } else {
                $one->settings()->where('key', 'code')->delete();
            }
        }
        $say(['name' => $one->name, 'good' => $good === true, 'why' => $good === true ? null : (string) $good]);
    }
    $say(['wrong' => 'Unknown word.']);
} catch (Throwable $e) {
    $say(['wrong' => mb_substr($e->getMessage(), 0, 600), 'at' => str_replace(getcwd().'/', '', $e->getFile()).':'.$e->getLine(), 'errors' => $errors]);
}
