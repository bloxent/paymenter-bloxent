<?php

namespace Paymenter\Extensions\Others\Bloxent;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use Illuminate\Support\Facades\View;

#[ExtensionMeta(
    name: 'Bloxent',
    description: 'All extensions of Bloxent on one page: put in, update and take back with one press. What does not work goes back by itself.',
    version: '1.0.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-bloxent',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cmVjdCB4PSIxMiIgeT0iMTIiIHdpZHRoPSI0OCIgaGVpZ2h0PSI0OCIgcng9IjE0IiBmaWxsPSIjRjJBQjYyIi8+PHJlY3QgeD0iMjYiIHk9IjI3IiB3aWR0aD0iMjAiIGhlaWdodD0iNyIgcng9IjMuNSIgZmlsbD0iI0ZGRDhBRSIvPjxyZWN0IHg9IjEyIiB5PSI2OCIgd2lkdGg9IjQ4IiBoZWlnaHQ9IjQ4IiByeD0iMTQiIGZpbGw9IiM4RTg3RTAiLz48cmVjdCB4PSI2OCIgeT0iNjgiIHdpZHRoPSI0OCIgaGVpZ2h0PSI0OCIgcng9IjE0IiBmaWxsPSIjNTc1MTk5Ii8+PHJlY3QgeD0iMjYiIHk9IjgzIiB3aWR0aD0iMjAiIGhlaWdodD0iNyIgcng9IjMuNSIgZmlsbD0iI0VBRTZGQyIvPjxwYXRoIGQ9Ik05MiAxNFY0Nk03NyAzNEw5MiA0OUwxMDcgMzQiIHN0cm9rZT0iI0VBRTZGQyIgc3Ryb2tlLXdpZHRoPSIxMCIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIiBmaWxsPSJub25lIi8+PC9zdmc+',
)]
class Bloxent extends Extension
{
    public function getConfig($values = []): array
    {
        return [
            ['name' => 'list', 'type' => 'text', 'label' => 'Another list of extensions', 'required' => false, 'placeholder' => Shelf::LIST, 'description' => 'Only for a list you trust: what comes from it runs in your shop. Leave empty for ours.'],
        ];
    }

    public function boot(): void
    {
        View::addNamespace('bloxent', __DIR__.'/resources/views');
        Shelf::$list = trim((string) $this->config('list')) ?: Shelf::LIST;
    }

    public function uninstalled(): void
    {
        // The copies hold data of customers. They go with the page that made them.
        is_dir(Desk::folder()) && \Illuminate\Support\Facades\File::deleteDirectory(Desk::folder());
    }
}
