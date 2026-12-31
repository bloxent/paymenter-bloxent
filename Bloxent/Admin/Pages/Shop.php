<?php

namespace Paymenter\Extensions\Others\Bloxent\Admin\Pages;

use App\Admin\Resources\ExtensionResource;
use App\Admin\Resources\GatewayResource;
use App\Admin\Resources\ServerResource;
use App\Models\Extension;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Paymenter\Extensions\Others\Bloxent\Desk;
use Paymenter\Extensions\Others\Bloxent\Shelf;
use Throwable;

class Shop extends Page
{
    private const array KINDS = ['server' => 'Servers', 'gateway' => 'Gateways', 'other' => 'Others'];

    protected string $view = 'bloxent::page';

    protected static string|\BackedEnum|null $navigationIcon = 'ri-apps-2-line';

    protected static ?string $title = 'Bloxent';

    protected static ?string $slug = 'bloxent';

    protected static string|\UnitEnum|null $navigationGroup = 'Extensions';

    protected static ?int $navigationSort = -1;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** Whoever puts programs into the shop can do everything in it. So all rights over extensions, not one. */
    public static function canAccess(): bool
    {
        $me = auth()->user();

        return $me !== null && collect(['viewAny', 'install', 'update', 'delete'])->every(fn (string $one): bool => (bool) $me->hasPermission("admin.extensions.$one"));
    }

    /** @return array<string, array<string, mixed>> what lies in the folders and is not Paymenter's own */
    private function there(): array
    {
        $rows = Extension::query()->get(['id', 'type', 'extension', 'enabled'])->groupBy(fn ($one): string => "$one->type/$one->extension");
        $all = [];
        foreach (self::KINDS as $kind => $folder) {
            foreach (glob(base_path("extensions/$folder/*"), GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                if (! preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/D', $name) || ! is_file("$dir/$name.php")) {
                    continue;
                }
                // Read as text: what is broken cannot stop this page.
                $code = (string) file_get_contents("$dir/$name.php", false, null, 0, 65536);
                $of = fn (string $key): string => preg_match('/ExtensionMeta\(.*?\b'.$key.'\s*:\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"]*)")/s', $code, $m) ? stripslashes($m[2] ?? $m[1]) : '';
                if ($of('version') === 'builtin') {
                    continue;
                }
                $row = $rows->get("$kind/$name");
                $all["$kind/$name"] = ['key' => "$kind/$name", 'kind' => $kind, 'name' => $name, 'title' => Shelf::plain($of('name') ?: $name), 'about' => $of('description'), 'version' => $of('version'), 'author' => $of('author'), 'icon' => Shelf::icon($of('icon')), 'state' => $row === null ? 'none' : ($row->contains('enabled', true) ? 'on' : 'off'), 'row' => $row?->first()?->id];
            }
        }
        uasort($all, fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return $all;
    }

    /** The listed one belongs to the folder that has its name: "backups" is BloxentBackups. */
    private static function fit(array $entry, array $there): ?array
    {
        foreach ($there as $one) {
            if ($one['author'] === 'Bloxent by Zrzur' && in_array(strtolower($one['name']), ['bloxent'.str_replace('-', '', $entry['id']), str_replace('-', '', $entry['id'])], true)) {
                return $one;
            }
        }

        return null;
    }

    protected function getViewData(): array
    {
        $there = $this->there();
        $shelf = Shelf::read();
        $mine = $there;
        $new = [];
        $more = [];
        foreach ($shelf['extensions'] as $id => $entry) {
            $old = self::fit($entry, $there);
            if ($old === null) {
                $more[$id] = $entry;
            } elseif (version_compare($entry['version'], $old['version'], '>')) {
                $new[$id] = $entry + ['old' => $old['version'], 'key' => $old['key']];
            }
        }
        $kits = array_values(array_filter(array_map(fn (array $kit): array => ['left' => array_values(array_filter($kit['extensions'], fn (string $id): bool => isset($more[$id])))] + $kit, $shelf['kits']), fn (array $kit): bool => $kit['left'] !== []));
        if ($this->search !== '') {
            $is = fn (array $one): bool => collect(preg_split('/\s+/', mb_strtolower(trim($this->search))))->every(fn (string $word): bool => str_contains(mb_strtolower(($one['title'] ?? $one['name']).' '.($one['about'] ?? $one['description'] ?? '')), $word));
            [$mine, $more, $kits] = [array_filter($mine, $is), array_filter($more, $is), []];
        }

        return ['mine' => $mine, 'fresh' => $new, 'more' => $more, 'kits' => $kits, 'names' => $shelf['extensions'], 'wrong' => $shelf['wrong'], 'missing' => Desk::missing(), 'now' => Desk::now(), 'points' => Desk::points()];
    }

    public function settings(string $key): ?string
    {
        $one = $this->there()[$key] ?? null;

        return $one === null ? null : match (true) {
            $one['kind'] === 'server' => ServerResource::getUrl($one['row'] ? 'index' : 'create'),
            $one['kind'] === 'gateway' => GatewayResource::getUrl($one['row'] ? 'index' : 'create'),
            $one['row'] !== null => ExtensionResource::getUrl('edit', ['record' => $one['row']]),
            default => null,
        };
    }

    private function go(array $job): void
    {
        abort_unless(static::canAccess(), 403);
        try {
            Desk::start($job);
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /** @param list<string> $ids */
    private function take(array $ids, string $words): void
    {
        $shelf = Shelf::read()['extensions'];
        $wishes = [];
        foreach ($ids as $id) {
            if (isset($shelf[$id])) {
                $wishes[] = array_intersect_key($shelf[$id], ['id' => 1, 'name' => 1, 'version' => 1, 'file' => 1, 'sha256' => 1]);
            }
        }
        // The page itself comes last: its look changes with it.
        usort($wishes, fn (array $a, array $b): int => ($a['id'] === 'bloxent') <=> ($b['id'] === 'bloxent'));
        $wishes === [] || $this->go(['do' => 'put', 'words' => $words, 'wishes' => $wishes]);
    }

    public function bring(string $id): void
    {
        $data = $this->getViewData();
        if ($entry = $data['more'][$id] ?? $data['fresh'][$id] ?? null) {
            $this->take([$id], (isset($entry['old']) ? 'Update ' : 'Get ').Shelf::plain($entry['name']));
        }
    }

    public function updateAll(): void
    {
        $this->take(array_keys($this->getViewData()['fresh']), 'Update all');
    }

    public function kit(string $id): void
    {
        foreach (Shelf::read()['kits'] as $kit) {
            if ($kit['id'] === $id) {
                $there = $this->there();
                $all = Shelf::read()['extensions'];
                $this->take(array_values(array_filter($kit['extensions'], fn (string $one): bool => self::fit($all[$one], $there) === null)), "Kit {$kit['name']}");
            }
        }
    }

    public function turn(string $key, bool $on): void
    {
        $one = $this->there()[$key] ?? null;
        if ($one !== null && $one['name'] !== 'Bloxent') {
            $this->go(['do' => $on ? 'on' : 'off', 'words' => ($on ? 'Turn on ' : 'Pause ').$one['title'], 'kind' => $one['kind'], 'name' => $one['name']]);
        }
    }

    public function check(): void
    {
        $this->go(['do' => 'check', 'words' => 'Check']);
    }

    public function again(): void
    {
        Shelf::forget();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('look')->label('Check the shop')->color('gray')->icon('ri-pulse-line')->action(fn () => $this->check()),
            Action::make('file')->label('From a file')->color('gray')->icon('ri-upload-2-line')->modalHeading('An extension from a file')->modalDescription('An ordinary zip for Paymenter. Take only files from people you trust: what is in it can do everything in your shop.')->modalSubmitActionLabel('Put in')
                ->schema([FileUpload::make('zip')->label('Zip file')->storeFiles(false)->acceptedFileTypes(['application/zip', 'application/x-zip-compressed', 'application/octet-stream'])->required()])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $file = $data['zip'];
                    if ($file instanceof TemporaryUploadedFile) {
                        is_dir(Desk::folder()) || mkdir(Desk::folder(), 0700, true);
                        $path = Desk::folder().'/up-'.bin2hex(random_bytes(8)).'.zip';
                        file_put_contents($path, $file->get());
                        $name = mb_substr(basename($file->getClientOriginalName()), 0, 80);
                        $this->go(['do' => 'put', 'words' => "File $name", 'wishes' => [['name' => $name, 'path' => $path]]]);
                    }
                }),
        ];
    }

    public function removeAction(): Action
    {
        $one = fn (array $arguments): array => $this->there()[$arguments['key'] ?? ''] ?? abort(404);

        return Action::make('remove')->color('danger')->requiresConfirmation()->modalHeading(fn (array $arguments): string => "Remove {$one($arguments)['title']}?")
            ->modalDescription(fn (array $arguments): string => $one($arguments)['kind'] === 'other' ? 'Its settings and what it kept in the shop are deleted. A copy of the database is made before, so you can go back below.' : 'Products that use it stop working. A copy of the database is made before, so you can go back below.')->modalSubmitActionLabel('Remove')
            ->action(function (array $arguments) use ($one): void {
                $it = $one($arguments);
                $it['name'] === 'Bloxent' || $this->go(['do' => 'remove', 'words' => "Remove {$it['title']}", 'kind' => $it['kind'], 'name' => $it['name']]);
            });
    }

    public function undoAction(): Action
    {
        $one = fn (array $arguments): array => collect(Desk::points())->firstWhere('number', (int) ($arguments['number'] ?? 0)) ?? abort(404);
        $later = fn (array $arguments): int => count(array_filter(Desk::points(), fn (array $p): bool => $p['number'] > $one($arguments)['number'] && ! $p['undone']));

        return Action::make('undo')->modalHeading(fn (array $arguments): string => "Undo: {$one($arguments)['words']}")
            ->modalDescription(fn (array $arguments): string => match ($later($arguments)) { 0 => 'The versions from before come back.', 1 => 'The step after it is undone too.', default => "The {$later($arguments)} steps after it are undone too." })->modalSubmitActionLabel('Undo')
            ->schema([Checkbox::make('database')->label('Put the database back too')->helperText('Everything since then is lost: orders, payments, tickets, new customers. You will have to sign in again. Only needed when an extension spoiled its data, or to get back what a removed one kept.')])
            ->action(fn (array $arguments, array $data) => $this->go(['do' => 'undo', 'words' => "Undo: {$one($arguments)['words']}", 'number' => $one($arguments)['number'], 'database' => (bool) ($data['database'] ?? false)]));
    }
}
