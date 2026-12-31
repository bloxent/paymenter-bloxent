<?php
// tests/run.php: works on the shop for real, with extensions made here and a list served here. Only for a Paymenter that is there to be broken.
chdir('/app');
require '/app/vendor/autoload.php';
require '/tmp/bx-assert.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{Extension, Role, Session, User};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Auth, Cache, DB, Schema};
use Illuminate\Support\Str;
use Livewire\Livewire;
use Paymenter\Extensions\Others\Bloxent\{Desk, Shelf};
use Paymenter\Extensions\Others\Bloxent\Admin\Pages\Shop;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want, 256).', got '.Str::limit(json_encode($got, 256), 500)."\n";
}
function has(string $what, string $needle, string $in, bool $yes = true): void { $yes === str_contains($in, $needle) ? is($what, 1, 1) : is("$what [$needle]", $yes, $in); }

$web = '/tmp/bloxent-list'; is_dir($web) || mkdir($web); array_map('unlink', glob("$web/*"));
function zip(string $name, string $version, array $more = [], string $author = 'Bloxent by Zrzur', array $files = [], string $kind = 'Others', string $base = 'Extension'): string
{
    $of = fn (string $key): string => $more[$key] ?? '';
    $code = "<?php\nnamespace Paymenter\\Extensions\\$kind\\$name;\n{$of('head')}\nuse App\\Attributes\\ExtensionMeta;\nuse App\\Classes\\Extension\\$base;\nuse Illuminate\\Support\\Facades\\{DB, Schema};\n#[ExtensionMeta(name: '$name', description: 'About $name', version: '$version', author: '$author')]\nclass $name extends $base\n{\n    public function getConfig(\$values = []) { return []; }\n    public function boot() { {$of('boot')} }\n    public function installed() { {$of('installed')} }\n    public function upgraded(\$old = null) { {$of('upgraded')} }\n    public function uninstalled() { {$of('uninstalled')} }\n}\n";
    $zip = new ZipArchive; $zip->open($at = tempnam('/tmp', 'z'), ZipArchive::OVERWRITE); $zip->addFromString("$name/$name.php", $code);
    foreach ($files as $path => $text) { $zip->addFromString($path, $text); }
    $zip->close(); $bytes = file_get_contents($at); unlink($at);

    return $bytes;
}
$rows = [];
function offer(string $id, string $version, string $bytes, array $more = []): void
{
    global $rows, $web;
    file_put_contents("$web/$id-$version.zip", $bytes);
    $rows["$id-$version"] = $more + ['id' => $id, 'name' => 'Bloxent'.ucfirst($id), 'description' => "All about $id", 'version' => $version, 'file' => "$id-$version.zip", 'sha256' => hash('sha256', $bytes), 'panel' => '1.6', 'source' => "https://github.com/bloxent/paymenter-$id"];
    listed();
}
function listed(?string $text = null): void
{
    global $rows, $web;
    file_put_contents("$web/paymenter.json", $text ?? json_encode(['format' => 1, 'extensions' => array_values($rows), 'kits' => [['id' => 'both', 'name' => 'Both', 'description' => 'Two', 'extensions' => ['egg', 'milk', 'nowhere']]]])); Shelf::forget();
}
function done(): array { for ($n = 0; $n < 300 && (Desk::now()['state'] ?? '') === 'working'; $n++) { usleep(300000); } clearstatcache(); DB::purge(); return Desk::now(); }
function text(array $now): string { return ($now['wrong'] ?? '').' | '.implode(' | ', array_map(fn ($s) => "{$s['name']} {$s['text']}", $now['steps'] ?? [])); }
function version(string $name, string $kind = 'Others'): ?string { return preg_match("/version: '([^']*)'/", (string) @file_get_contents("/app/extensions/$kind/$name/$name.php"), $m) ? $m[1] : null; }
function on(string $name): ?bool { $r = Extension::where('extension', $name)->first(); return $r ? (bool) $r->enabled : null; }
function eggs(): ?array { return Schema::hasTable('t_eggs') ? DB::table('t_eggs')->pluck('v')->all() : null; }
function clean(): void { foreach (['BloxentEgg', 'BloxentMilk', 'BloxentRack', 'Foreign'] as $n) { foreach (['Others', 'Servers'] as $k) { Illuminate\Support\Facades\File::deleteDirectory("/app/extensions/$k/$n"); } Extension::withTrashed()->where('extension', $n)->forceDelete(); } Schema::dropIfExists('t_eggs'); }

$net = proc_open(['php', '-S', '127.0.0.1:9123', '-t', $web], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $p); usleep(500000);
$mine = file_get_contents('/app/extensions/Others/Bloxent/Bloxent.php');
$row = Extension::firstOrCreate(['extension' => 'Bloxent', 'type' => 'other'], ['name' => 'Bloxent', 'enabled' => true]);
Shelf::$list = 'http://127.0.0.1:9123/paymenter.json';
$row->settings()->updateOrCreate(['key' => 'list'], ['value' => Shelf::$list]);
$made = [];
try {
    clean(); Illuminate\Support\Facades\File::deleteDirectory(Desk::folder());
    $table = "Schema::hasTable('t_eggs') || Schema::create('t_eggs', function (\$t) { \$t->id(); \$t->string('v'); }); DB::table('t_eggs')->insert(['v' => 'in']);";
    $egg = ['installed' => $table, 'upgraded' => "DB::table('t_eggs')->insert(['v' => 'from '.\$old]);", 'uninstalled' => "Schema::dropIfExists('t_eggs');"];
    offer('egg', '1.0.0', zip('BloxentEgg', '1.0.0', $egg)); offer('milk', '1.0.0', zip('BloxentMilk', '1.0.0')); offer('rack', '1.0.0', zip('BloxentRack', '1.0.0', kind: 'Servers', base: 'Server'));

    // Who may
    $person = function (array $may) use (&$made): User { $r = Role::create(['name' => 't'.Str::random(6), 'permissions' => $may]); $u = User::create(['first_name' => 'T', 'last_name' => 'T', 'email' => Str::random(8).'@example.test', 'password' => Str::random(20)]); $u->forceFill(['role_id' => $r->id])->save(); $made[] = $u; $made[] = $r; return $u; };
    $all = ['admin.extensions.viewAny', 'admin.extensions.install', 'admin.extensions.update', 'admin.extensions.delete'];
    foreach ([[], array_slice($all, 0, 3), array_slice($all, 1)] as $some) { Auth::login($person($some)); is('some rights are not enough', false, Shop::canAccess()); }
    Livewire::test(Shop::class)->assertForbidden();
    Auth::logout(); is('nobody', false, Shop::canAccess()); Auth::login($person($all)); is('all four', true, Shop::canAccess());
    is('it can work here', null, Desk::missing());

    // Look, get, update
    $page = fn () => Livewire::test(Shop::class); $html = $page()->html();
    has('offers', 'All about egg', $html); has('its plain name', 'BloxentEgg', $html, false); has('kit', 'Get all 2', $html); has('no empty kit part', 'nowhere', $html, false);
    is('search', [true, false], [str_contains($h = $page()->set('search', 'milk')->html(), 'All about milk'), str_contains($h, 'All about egg')]);
    has('script in search', '<script>1', $page()->set('search', '"><script>1')->html(), false);
    $page()->call('bring', 'egg'); $now = done(); is('got', ['done', '1.0.0', true, ['in']], [$now['state'], version('BloxentEgg'), on('BloxentEgg'), eggs()]); has('says so', '1.0.0 is in and on', text($now));
    is('closed to others', ['0700', false], [substr(sprintf('%o', fileperms(Desk::folder())), -4), is_file(Desk::folder().'/job.json')]);
    is('files to read', ['0755', '0644'], [substr(sprintf('%o', fileperms('/app/extensions/Others/BloxentEgg')), -4), substr(sprintf('%o', fileperms('/app/extensions/Others/BloxentEgg/BloxentEgg.php')), -4)]);
    $page()->call('bring', 'egg'); is('not twice', 1, count(Desk::points())); $page()->call('bring', 'bread'); is('nothing unknown', 1, count(Desk::points()));
    $page()->call('bring', 'rack'); has('server', 'Set it up under Servers', text(done())); is('no row made up', null, on('BloxentRack')); has('set up', 'Not set up', $page()->html());
    offer('egg', '1.1.0', zip('BloxentEgg', '1.1.0', $egg)); has('new', '1.0.0 to 1.1.0', $page()->html());
    $page()->call('updateAll'); $now = done(); is('updated', ['done', '1.1.0', ['in', 'from 1.0.0']], [$now['state'], version('BloxentEgg'), eggs()]); has('nothing new', 'new version', $page()->html(), false);

    // Broken ones go back by themselves
    foreach ([
        'no php' => ['head' => 'this is no php'], 'throws when told' => ['upgraded' => "throw new \\Exception('no luck');"], 'cannot start' => ['boot' => "throw new \\Exception('cannot start');"], 'ends php' => ['boot' => 'exit(1);'],
        'breaks pages' => ['boot' => "\\Illuminate\\Support\\Facades\\Route::matched(function () { throw new \\Exception('no page'); });"],
    ] as $what => $is) {
        unset($rows['egg-1.2.0']); offer('egg', '1.2.0', zip('BloxentEgg', '1.2.0', $is + $egg)); $many = count(Desk::points());
        $page()->call('bring', 'egg'); $now = done(); is("$what: back", ['failed', '1.1.0', true, $many], [$now['state'], version('BloxentEgg'), on('BloxentEgg'), count(Desk::points())]); has("$what: says so", 'It is as it was before', text($now)); has("$what: on the page", 'Not all of it worked', $page()->html());
    }
    offer('milk', '1.0.1', zip('BloxentMilk', '1.0.1')); $page()->call('kit', 'both'); $now = done(); is('kit brings what is missing', ['done', '1.0.1'], [$now['state'], version('BloxentMilk')]);
    offer('milk', '1.0.2', zip('BloxentMilk', '1.0.2')); $page()->call('updateAll'); $now = done(); is('one bad, one good', ['failed', '1.1.0', '1.0.2'], [$now['state'], version('BloxentEgg'), version('BloxentMilk')]); has('and says so', 'The rest is done', text($now));
    unset($rows['egg-1.2.0']); listed();

    // Pause, on, remove, undo
    $undo = fn (int $n, bool $base) => $page()->mountAction('undo', ['number' => $n])->set('mountedActions.0.data.database', $base)->callMountedAction();
    $page()->call('turn', 'other/BloxentEgg', false); done(); is('paused', false, on('BloxentEgg')); $page()->call('turn', 'other/BloxentEgg', true); done(); is('on', true, on('BloxentEgg'));
    foreach (['other/Bloxent', 'other/../../etc', 'other/Nothing', 'server/BloxentEgg'] as $key) { $was = Desk::now(); $page()->call('turn', $key, false); is("no such $key", $was['words'], Desk::now()['words']); }
    $was = eggs(); $page()->callAction('remove', arguments: ['key' => 'other/BloxentEgg']); $now = done(); is('out', ['done', null, null, null], [$now['state'], version('BloxentEgg'), on('BloxentEgg'), eggs()]);
    $n = Desk::points()[0]['number']; $undo($n, true); $now = done(); is('all back', ['done', '1.1.0', true, $was], [$now['state'], version('BloxentEgg'), on('BloxentEgg'), eggs()]); is('noted', true, Desk::points()[0]['undone']);
    is('the page came back too', true, on('Bloxent')); is('kept as it was', true, is_file(Desk::folder().'/before-undo.sql.gz'));
    $first = collect(Desk::points())->firstWhere('words', 'Get Egg')['number']; $page()->callAction('undo', ['database' => false], ['number' => $first]); done(); is('everything after it too', [null, null, null, 0], [version('BloxentEgg'), version('BloxentMilk'), version('BloxentRack', 'Servers'), count(array_filter(Desk::points(), fn ($p) => ! $p['undone']))]);

    // What must not get in
    Schema::dropIfExists('t_eggs'); $rows = []; offer('egg', '1.0.0', zip('BloxentEgg', '1.0.0', $egg)); file_put_contents("$web/egg-1.0.0.zip", zip('BloxentEgg', '1.0.0', ['boot' => '$x = 1;'])); $page()->call('bring', 'egg'); has('another file', 'not the listed one', text(done())); is('not in', null, version('BloxentEgg'));
    offer('egg', '1.0.0', zip('BloxentEgg', '0.9.0')); $page()->call('bring', 'egg'); has('another version', 'the list says 1.0.0', text(done()));
    unlink("$web/egg-1.0.0.zip"); $page()->call('bring', 'egg'); has('nothing there', 'could not be downloaded', text(done()));
    $up = function (string $bytes, string $name = 'it.zip') use ($page): string { $page()->callAction('file', ['zip' => UploadedFile::fake()->createWithContent($name, $bytes)]); return text(done()); };
    has('a file', '1.0.0 is in and on', $up(zip('Foreign', '1.0.0', author: 'Somebody'))); is('in', '1.0.0', version('Foreign')); is('no upload left', [], glob(Desk::folder().'/up-*'));
    has('older', 'this is the older', $up(zip('Foreign', '0.9.0', author: 'Somebody'))); has('another author', 'made by Somebody', $up(zip('Foreign', '2.0.0', author: 'Other'))); has('his own', 'belongs to Paymenter', $up(zip('Stripe', '9.0.0', kind: 'Gateways', base: 'Gateway')));
    foreach (['../../evil.php', '/etc/evil', 'BloxentEgg/../../x.php', "a\\..\\b"] as $path) { has("way out $path", 'no business', $up(zip('BloxentEgg', '1.0.0', files: [$path => 'x']))); }
    $link = new ZipArchive; file_put_contents('/tmp/l.zip', zip('BloxentEgg', '1.0.0', files: ['BloxentEgg/link' => '/etc/passwd'])); $link->open('/tmp/l.zip'); $link->setExternalAttributesName('BloxentEgg/link', ZipArchive::OPSYS_UNIX, 0120777 << 16); $link->close(); has('a link', 'no business', $up(file_get_contents('/tmp/l.zip'))); unlink('/tmp/l.zip');
    has('two at once', 'several extensions', $up(zip('BloxentEgg', '1.0.0', files: ['BloxentMilk/BloxentMilk.php' => "<?php\nnamespace Paymenter\\Extensions\\Others\\BloxentMilk;\n"]))); has('none', 'no extension', $up((function () { $z = new ZipArchive; $z->open($f = tempnam('/tmp', 'z'), ZipArchive::OVERWRITE); $z->addFromString('a.txt', 'a'); $z->close(); return tap(file_get_contents($f), fn () => unlink($f)); })()));
    is('still nothing', null, version('BloxentEgg')); has('script in a name', '<script>', (function () use ($up, $page) { $up('nothing', '<script>x.zip'); return $page()->html(); })(), false);

    // The list itself
    listed('{'); has('no list', 'cannot be read', $page()->html()); listed('{"format":2}'); has('a later one', 'cannot be read', $page()->html()); unlink("$web/paymenter.json"); Shelf::forget(); has('gone', 'answered 404', $page()->html());
    $ok = ['id' => 'egg', 'version' => '1.0.0', 'file' => 'https://example.com/a.zip', 'sha256' => str_repeat('a', 64)];
    foreach ([['id' => '../x'], ['version' => '1'], ['sha256' => 'A'], ['file' => 'http://example.com/a.zip'], ['file' => 'file:///etc/passwd'], ['file' => 'https://a:b@example.com/a'], ['panel' => '99.0'], ['withdrawn' => true], ['name' => ['x'], 'id' => []]] as $wrong) { listed(json_encode(['format' => 1, 'extensions' => [$wrong + $ok, 'text', null]])); is('left out '.json_encode($wrong), [], Shelf::read()['extensions']); }
    listed(json_encode(['format' => 1, 'extensions' => [['source' => 'javascript:alert(1)', 'name' => '<b>x'] + $ok]])); is('no bad link', '', Shelf::read()['extensions']['egg']['source']); has('no tags', '<b>x', $page()->html(), false);
    foreach (['data:image/svg+xml;base64,PHN2Zy8+PHN2Zy8+PHN2Zy8+' => true, 'https://evil.example/i.svg' => false, 'data:text/html;base64,PHN2Zy8+PHN2Zy8+PHN2Zy8+' => false, 'data:image/svg+xml;base64,PHN2Zy8+PHN2Zy8+" onerror="x' => false] as $icon => $fine) is("icon $icon", $fine ? $icon : '', Shelf::icon($icon));
    foreach (['http://example.com/l.json', 'ftp://x/y', '/etc/passwd', 'http://127.0.0.1.example.com/x'] as $url) { is("not $url", false, Shelf::safe($url)); }

    // One that fails in the middle of its tables leaves none behind
    $rows = []; offer('egg', '1.0.0', zip('BloxentEgg', '1.0.0', ['installed' => "$table DB::table('migrations')->insert(['migration' => 't_half', 'batch' => 99]); throw new \\Exception('half way');"])); $page()->call('bring', 'egg'); has('half way', 'half way', text(done())); is('no table, no note', [null, 0], [eggs(), DB::table('migrations')->where('migration', 't_half')->count()]);

    // Two at once, and cut off
    $rows = []; offer('egg', '1.0.0', zip('BloxentEgg', '1.0.0', ['installed' => "$table sleep(6);", 'uninstalled' => $egg['uninstalled']])); $page()->call('bring', 'egg'); usleep(800000); is('at work', ['working', true], [Desk::now()['state'], Desk::busy()]); has('page waits', 'wire:poll', $page()->html());
    $page()->call('check'); is('one at a time', 'Get Egg', Desk::now()['words']);
    for ($n = 0; $n < 60 && ! str_contains(Desk::now()['busy'] ?? '', 'Putting in'); $n++) { usleep(200000); } usleep(1500000);
    exec("ps -o pid,args | grep '[w]ork.php /app' | awk '{print \$1}'", $pids); foreach ($pids as $pid) { posix_kill((int) $pid, 9); } usleep(300000); is('its last question to the shop still runs', true, Desk::busy());
    sleep(10); is('nobody holds it', false, Desk::busy()); is('cut off', 'cut', Desk::now()['state']); has('says so', 'did not come to its end', $page()->html()); is('not whole', false, Desk::points()[0]['whole']);
    $undo(Desk::points()[0]['number'], true); $now = done(); is('and back', ['done', null, null, null], [$now['state'], version('BloxentEgg'), on('BloxentEgg'), eggs()]);
    $held = fopen('/app/artisan', 'r'); flock($held, LOCK_EX); $page()->call('check'); $t = done(); has('blx is at work', 'blx is at work', text($t)); fclose($held);
    $page()->call('check'); $now = done(); has('check', 'Shop opens', text($now)); has('scheduler', 'Scheduler', text($now));

    // The page gets a new version of itself, by itself
    $own = version('Bloxent'); $self = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/app/extensions/Others/Bloxent', FilesystemIterator::SKIP_DOTS)) as $f) { $self['Bloxent/'.substr($f->getPathname(), strlen('/app/extensions/Others/Bloxent/'))] = str_replace("version: '$own'", "version: '9.9.9'", file_get_contents($f->getPathname())); }
    $z = new ZipArchive; $z->open($f = tempnam('/tmp', 'z'), ZipArchive::OVERWRITE); foreach ($self as $path => $content) { $z->addFromString($path, $content); } $z->close(); offer('bloxent', '9.9.9', file_get_contents($f), ['name' => 'Bloxent']); unlink($f);
    $page()->call('updateAll'); $now = done(); is('itself', ['done', '9.9.9', true], [$now['state'], version('Bloxent'), on('Bloxent')]); $page()->callAction('undo', ['database' => false], ['number' => Desk::points()[0]['number']]); done(); is('and back', $own, version('Bloxent'));
    is('ten are kept', true, count(Desk::points()) <= 10); is('nothing left lying', [], array_merge(glob('/app/extensions/.blx') ?: [], glob(Desk::folder().'/run/*.tar') ?: [], glob(Desk::folder().'/run/err*') ?: [], glob(Desk::folder().'/run/out*') ?: []));
    // Names Livewire keeps for itself: a button with such a name never sends anything, and only a browser notices
    foreach (glob('/app/extensions/Others/Bloxent/resources/views/*.blade.php') as $f) is('no kept name in '.basename($f), 0, preg_match('/wire:(click|submit|change)[a-z0-9.]*="(on|el|id|js|get|set|refs|call|hook|watch|dirty|effect|commit|errors|island|upload|entangle|dispatch|intercept)["(]/', file_get_contents($f)));
} catch (Throwable $e) { $bad++; echo 'STOPPED  ', get_class($e), ' ', Str::limit($e->getMessage(), 600), ' ', basename($e->getFile()), ':', $e->getLine(), "\n", collect(explode("\n", $e->getTraceAsString()))->filter(fn ($l) => str_contains($l, 'bloxent'))->take(3)->implode("\n"), "\n"; } finally {
    done(); clean(); file_put_contents('/app/extensions/Others/Bloxent/Bloxent.php', $mine); $row->settings()->where('key', 'list')->delete();
    foreach (array_reverse($made) as $one) { try { $one instanceof User ? $one->forceDelete() : null; } catch (Throwable) {} } foreach ($made as $one) { try { $one instanceof Role && $one->delete(); } catch (Throwable) {} }
    proc_terminate($net); Cache::forget('bloxent.list.'.md5(Shelf::$list));
}
echo "$good right, $bad wrong\n";
