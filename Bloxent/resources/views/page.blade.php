@php
    $state = $now['state'] ?? null; $works = $state === 'working'; $still = $works || $missing !== null;
    $says = ['on' => ['is-good', 'On'], 'off' => ['', 'Paused'], 'none' => ['is-wait', 'Not set up']];
    $when = fn (int $time): string => \Illuminate\Support\Carbon::createFromTimestamp($time)->diffForHumans();
    // One without a drawing of its own: a plain block, so that all names begin at the same place.
    $none = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128"><rect x="16" y="16" width="96" height="96" rx="24" fill="#8b8ba0" opacity=".45"/></svg>');
@endphp
<x-filament-panels::page>
<style>
.bxa { --ink: var(--gray-950); --soft: var(--gray-600); --box: #fff; --line: var(--gray-200); --go: var(--primary-600); --good: #157347; --bad: #b02a37; --wait: #8a5a00; display: grid; gap: 1rem; color: var(--ink); }
.dark .bxa { --ink: #fff; --soft: var(--gray-400); --box: var(--gray-900); --line: var(--gray-800); --go: var(--primary-400); --good: #6cd49a; --bad: #ff9aa2; --wait: #f0c060; }
.bxa-box { background: var(--box); border: 1px solid var(--line); border-radius: .75rem; padding: 1.25rem; min-width: 0; } .bxa-box h2 { font-weight: 600; font-size: 1.0625rem; } .bxa-soft { color: var(--soft); font-size: .875rem; line-height: 1.5; }
.bxa-top { display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; justify-content: space-between; }
.bxa-list { margin-top: .75rem; } .bxa-list > li { display: flex; flex-wrap: wrap; gap: .75rem 1rem; align-items: center; justify-content: space-between; padding: .875rem 0; border-top: 1px solid var(--line); } .bxa-list > li:last-child { padding-bottom: 0; }
.bxa-what { flex: 1 1 18rem; min-width: 0; } .bxa-name { display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; font-weight: 600; overflow-wrap: anywhere; } .bxa-name small { font-weight: 400; font-size: .8125rem; color: var(--soft); }
.bxa-icon { flex: none; width: 2.5rem; height: 2.5rem; } .bxa-card .bxa-icon { width: 2.75rem; height: 2.75rem; }
.bxa-keys { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.bxa-dot { display: inline-flex; gap: .4rem; align-items: center; font-size: .8125rem; font-weight: 500; color: var(--soft); } .bxa-dot::before { content: ''; width: .5rem; height: .5rem; border-radius: 50%; background: currentColor; flex: none; } .bxa .is-good { color: var(--good); } .bxa .is-bad { color: var(--bad); } .bxa .is-wait { color: var(--wait); }
.bxa-cards { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr)); margin-top: 1rem; } .bxa-card { display: flex; flex-direction: column; gap: .5rem; border: 1px solid var(--line); border-radius: .75rem; padding: 1rem; } .bxa-card p { flex: 1; } .bxa-card .bxa-keys { justify-content: space-between; margin-top: .25rem; }
.bxa-find { width: min(100%, 18rem); border: 1px solid var(--line); border-radius: .5rem; background: transparent; padding: .5rem .75rem; font-size: .875rem; color: inherit; } .bxa-find:focus { outline: 2px solid var(--go); outline-offset: 1px; }
.bxa-steps { margin-top: .75rem; display: grid; gap: .5rem; font-size: .875rem; line-height: 1.5; } .bxa-steps li { display: flex; gap: .6rem; align-items: baseline; overflow-wrap: anywhere; min-width: 0; } .bxa-steps li > span:last-child { min-width: 0; } .bxa-steps b { color: var(--ink); font-weight: 600; } .bxa-steps .bxa-dot::before { translate: 0 -.05rem; }
.bxa-run { height: 3px; margin-top: 1rem; border-radius: 3px; background: var(--line); overflow: hidden; } .bxa-run i { display: block; height: 100%; width: 30%; border-radius: 3px; background: var(--go); animation: bxa-run 1.4s ease-in-out infinite; } @keyframes bxa-run { from { transform: translateX(-100%); } to { transform: translateX(334%); } } @media (prefers-reduced-motion: reduce) { .bxa-run i { animation: none; width: 100%; } }
.bxa code { font-size: .8125rem; overflow-wrap: anywhere; } .bxa-list a:hover { text-decoration: underline; }
</style>
<div class="bxa" @if ($works) wire:poll.1500ms @endif>
    @if ($missing)
    <section class="bxa-box" role="alert"><h2>This page cannot work here</h2><p class="bxa-soft">{{ $missing }} Our program for the terminal does the same: <code>blx shop</code></p></section>
    @endif

    @if ($state)
    <section class="bxa-box" aria-live="polite">
        <div class="bxa-top"><h2>{{ $now['words'] }}</h2>
            <span class="bxa-dot {{ ['working' => 'is-wait', 'done' => 'is-good', 'failed' => 'is-bad', 'cut' => 'is-bad'][$state] ?? '' }}">{{ ['working' => 'At work', 'done' => 'Done', 'failed' => 'Not all of it worked', 'cut' => 'Cut off'][$state] ?? '' }}</span></div>
        @if ($works) <p class="bxa-soft">{{ $now['busy'] ?? '' }}. You can leave this page, it goes on.</p><div class="bxa-run"><i></i></div> @endif
        @if ($state === 'cut') <p class="bxa-soft">It did not come to its end, perhaps because the server was restarted. Undo the newest step below, then try again.</p> @endif
        @if ($now['wrong'] ?? null) <p class="bxa-soft">{{ $now['wrong'] }}</p> @endif
        @if ($now['steps'] ?? []) <ul class="bxa-steps">@foreach ($now['steps'] as $step)<li><span class="bxa-dot {{ $step['good'] ? 'is-good' : 'is-bad' }}"></span><span><b>{{ \Paymenter\Extensions\Others\Bloxent\Shelf::plain($step['name']) }}</b> {{ $step['text'] }}</span></li>@endforeach</ul> @endif
    </section>
    @endif

    @if ($fresh)
    <section class="bxa-box">
        <div class="bxa-top"><h2>{{ count($fresh) === 1 ? 'One new version' : count($fresh).' new versions' }}</h2>@if (count($fresh) > 1)<x-filament::button size="sm" wire:click="updateAll" :disabled="$still">Update all</x-filament::button>@endif</div>
        <ul class="bxa-list">@foreach ($fresh as $one)<li wire:key="new-{{ $one['id'] }}"><div class="bxa-what"><p class="bxa-name">{{ \Paymenter\Extensions\Others\Bloxent\Shelf::plain($one['name']) }} <small>{{ $one['old'] }} to {{ $one['version'] }}</small></p></div>
            <div class="bxa-keys">@if ($one['source'])<x-filament::link size="sm" color="gray" :href="$one['source'].'/releases'" target="_blank" rel="noopener">What is new</x-filament::link>@endif<x-filament::button size="sm" :color="count($fresh) > 1 ? 'gray' : 'primary'" wire:click="bring('{{ $one['id'] }}')" :disabled="$still">Update</x-filament::button></div></li>@endforeach</ul>
    </section>
    @endif

    <section class="bxa-box">
        <div class="bxa-top"><h2>In your shop</h2><input class="bxa-find" type="search" wire:model.live.debounce.300ms="search" placeholder="Search" aria-label="Search extensions"></div>
        @if ($mine)
        <ul class="bxa-list">@foreach ($mine as $key => $one)<li wire:key="{{ $key }}">
            <img src="{{ $one['icon'] ?: $none }}" alt="" width="40" height="40" class="bxa-icon">
            <div class="bxa-what"><p class="bxa-name">{{ $one['title'] }} <small>{{ $one['version'] }}@if ($one['author'] !== 'Bloxent by Zrzur' && $one['author'] !== ''), by {{ $one['author'] }}@endif</small> <span class="bxa-dot {{ $says[$one['state']][0] }}">{{ $says[$one['state']][1] }}</span></p>@if ($one['about'])<p class="bxa-soft">{{ $one['about'] }}</p>@endif</div>
            <div class="bxa-keys">
                @if ($to = $this->settings($key))<x-filament::button tag="a" :href="$to" size="sm" color="gray">{{ $one['state'] === 'none' ? 'Set up' : 'Settings' }}</x-filament::button>@endif
                @if ($one['name'] !== 'Bloxent')
                    @if ($one['state'] === 'on')<x-filament::button size="sm" color="gray" wire:click="turn('{{ $key }}', false)" :disabled="$still">Pause</x-filament::button>@elseif ($one['state'] === 'off' || $one['kind'] === 'other')<x-filament::button size="sm" wire:click="turn('{{ $key }}', true)" :disabled="$still">Turn on</x-filament::button>@endif
                    <x-filament::button size="sm" color="gray" wire:click="mountAction('remove', { key: '{{ $key }}' })" :disabled="$still">Remove</x-filament::button>
                @endif
            </div></li>@endforeach</ul>
        @else <p class="bxa-soft" style="margin-top: .75rem">Nothing found.</p> @endif
    </section>

    @if ($kits)
    <section class="bxa-box"><h2>Kits</h2><p class="bxa-soft">Several at once, for one purpose. What you have already stays as it is.</p>
        <ul class="bxa-list">@foreach ($kits as $kit)<li wire:key="kit-{{ $kit['id'] }}"><div class="bxa-what"><p class="bxa-name">{{ $kit['name'] }}</p><p class="bxa-soft">{{ $kit['description'] }}: {{ implode(', ', array_map(fn ($id) => \Paymenter\Extensions\Others\Bloxent\Shelf::plain($names[$id]['name']), $kit['left'])) }}</p></div>
            <div class="bxa-keys"><x-filament::button size="sm" wire:click="kit('{{ $kit['id'] }}')" :disabled="$still">{{ count($kit['left']) === 1 ? 'Get it' : 'Get all '.count($kit['left']) }}</x-filament::button></div></li>@endforeach</ul>
    </section>
    @endif

    @if ($more || $wrong)
    <section class="bxa-box"><div class="bxa-top"><h2>More for your shop</h2><x-filament::button size="sm" color="gray" wire:click="again">Load the list again</x-filament::button></div>
        @if ($wrong) <p class="bxa-soft">{{ $wrong }}</p> @endif
        <div class="bxa-cards">@foreach ($more as $one)<article class="bxa-card" wire:key="more-{{ $one['id'] }}">@if ($one['icon'])<img src="{{ $one['icon'] }}" alt="" width="44" height="44" class="bxa-icon">@endif<h3 class="bxa-name">{{ \Paymenter\Extensions\Others\Bloxent\Shelf::plain($one['name']) }} <small>{{ $one['version'] }}</small></h3><p class="bxa-soft">{{ $one['description'] }}</p>
            <div class="bxa-keys">@if ($one['source'])<x-filament::link size="sm" color="gray" :href="$one['source']" target="_blank" rel="noopener">Read more</x-filament::link>@else<span></span>@endif<x-filament::button size="sm" wire:click="bring('{{ $one['id'] }}')" :disabled="$still">Get</x-filament::button></div></article>@endforeach</div>
    </section>
    @endif

    @if ($points)
    <section class="bxa-box"><h2>What was changed</h2><p class="bxa-soft">Before every step the database and the old files were copied. The last ten are kept.</p>
        <ul class="bxa-list">@foreach ($points as $one)<li wire:key="point-{{ $one['number'] }}"><div class="bxa-what"><p class="bxa-name">{{ $one['words'] }} <small>{{ $when($one['time']) }}</small>@if (! $one['whole'] && ! $one['undone'] && ! $works)<span class="bxa-dot is-bad">Cut off</span>@endif</p>
            <p class="bxa-soft">{{ implode(', ', array_map(fn ($i) => \Paymenter\Extensions\Others\Bloxent\Shelf::plain($i['name']).' '.($i['now'] === null ? 'out' : ($i['was'] === null ? $i['now'] : $i['was'].' to '.$i['now'])), $one['items'])) }}</p></div>
            <div class="bxa-keys">@if ($one['undone'])<span class="bxa-dot">Undone</span>@else<x-filament::button size="sm" color="gray" wire:click="mountAction('undo', { number: {{ (int) $one['number'] }} })" :disabled="$still">Undo</x-filament::button>@endif</div></li>@endforeach</ul>
    </section>
    @endif
</div>
</x-filament-panels::page>
