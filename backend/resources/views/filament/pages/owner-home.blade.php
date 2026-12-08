{{--
    خانهٔ مدیر (طرح ۴): سه عدد، از آرد تا نان، کارهای امروز.

    مثل صفحهٔ «امروز» با یک بلوک CSS محدود نوشته شده، نه کلاس‌های
    Tailwind: سرور برای پنل مرحلهٔ ساخت دارایی ندارد. رنگ‌ها از متغیرهای
    خود Filament می‌آیند تا در حالت تیره هم درست بمانند.
--}}
<x-filament-panels::page>
    @php($home = $this->home())

    <style>
        .oh { direction: rtl; }
        .oh-head { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; flex-wrap: wrap; }
        .oh-head h1 { margin: 0; font-size: 1.85rem; font-weight: 800; }
        .oh-head .d { color: rgb(var(--gray-500)); font-size: .95rem; }
        .oh-stats { display: grid; grid-template-columns: repeat(3, 1fr); margin-top: 1.4rem; border-radius: 1rem;
            background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.07); padding: 1.1rem .4rem; }
        .dark .oh-stats { background: rgb(var(--gray-900)); }
        .oh-stats > div { padding: .3rem 1.6rem; border-inline-start: 1px solid rgb(var(--gray-200)); }
        .oh-stats > div:first-child { border-inline-start: 0; }
        .dark .oh-stats > div { border-color: rgb(var(--gray-700)); }
        .oh-stats .l { color: rgb(var(--gray-500)); font-size: .9rem; }
        .oh-stats .v { font-size: 1.85rem; font-weight: 800; margin-top: .7rem; white-space: nowrap; }
        .oh-stats .v small { font-size: .85rem; font-weight: 500; color: rgb(var(--gray-500)); margin-inline-start: .3rem; }
        .oh-good { color: rgb(var(--success-600)); }
        .oh-warn { color: rgb(var(--warning-600)); }
        .oh-bad { color: rgb(var(--danger-600)); }
        .oh-grid { display: grid; grid-template-columns: 1.2fr 1fr; gap: 1.5rem; margin-top: 1.5rem; align-items: start; }
        @media (max-width: 1024px) { .oh-grid { grid-template-columns: 1fr; } .oh-stats { grid-template-columns: 1fr; }
            .oh-stats > div { border-inline-start: 0; border-top: 1px solid rgb(var(--gray-200)); padding: .8rem 1rem; }
            .oh-stats > div:first-child { border-top: 0; } }
        .oh-card { background: #fff; border-radius: 1rem; padding: 1.4rem 1.6rem 1.2rem; box-shadow: 0 1px 3px rgba(0,0,0,.07); }
        .dark .oh-card { background: rgb(var(--gray-900)); }
        .oh-card h2, .oh-tasks h2 { margin: 0 0 .6rem; font-size: 1.15rem; font-weight: 800; }
        .oh-sent { font-size: 1.35rem; line-height: 2.1; margin: 0; }
        .oh-sent b { font-weight: 800; }
        .oh-chain { display: flex; align-items: stretch; gap: .35rem; margin-top: 1rem; }
        .oh-node { flex: 1; text-align: center; border-radius: .8rem; padding: .7rem .3rem; background: rgb(var(--gray-50)); }
        .dark .oh-node { background: rgb(var(--gray-800)); }
        .oh-node.warn { background: rgb(var(--warning-50)); }
        .oh-node.bad { background: rgb(var(--danger-50)); }
        .dark .oh-node.warn, .dark .oh-node.bad { background: rgb(var(--gray-800)); }
        .oh-node .ic { width: 1.3rem; height: 1.3rem; margin: 0 auto .3rem; color: rgb(var(--gray-500)); }
        .oh-node.warn .ic, .oh-node.warn .v { color: rgb(var(--warning-600)); }
        .oh-node.bad .ic, .oh-node.bad .v { color: rgb(var(--danger-600)); }
        .oh-node .v { font-size: 1.3rem; font-weight: 800; }
        .oh-node .v small { font-size: .78rem; font-weight: 500; }
        .oh-node .l { font-size: .8rem; color: rgb(var(--gray-500)); margin-top: .2rem; line-height: 1.5; }
        .oh-ar { align-self: center; color: rgb(var(--warning-700)); font-weight: 800; }
        .oh-trend { text-align: center; color: rgb(var(--gray-500)); font-size: .9rem; margin-top: 1rem; }
        .oh-task { display: flex; align-items: center; gap: .8rem; background: #fff; border-radius: .9rem;
            padding: 1rem 1.1rem; box-shadow: 0 1px 3px rgba(0,0,0,.07); margin-bottom: .8rem; }
        .dark .oh-task { background: rgb(var(--gray-900)); }
        .oh-dot { width: .6rem; height: .6rem; border-radius: 99px; flex: none; background: rgb(var(--warning-500)); }
        .oh-dot.bad { background: rgb(var(--danger-600)); }
        .oh-task .tx { flex: 1; }
        .oh-task .t1 { font-weight: 800; font-size: 1.02rem; }
        .oh-task .t2 { color: rgb(var(--gray-500)); font-size: .85rem; margin-top: .3rem; }
        .oh-btn { flex: none; border-radius: 99px; padding: .4rem 1.1rem; font-weight: 700; font-size: .9rem;
            border: 1px solid rgb(var(--warning-400)); color: rgb(var(--warning-700)); background: #fff; text-decoration: none; }
        .oh-btn.solid { background: rgb(var(--warning-600)); border-color: rgb(var(--warning-600)); color: #fff; }
        .dark .oh-btn { background: transparent; }
        .oh-empty { color: rgb(var(--gray-500)); padding: 1rem .2rem; }
        .oh-settle { display: flex; align-items: center; gap: 1rem; margin-top: 1.4rem; border-radius: 1rem; padding: 1rem 1.3rem;
            background: rgb(var(--warning-50)); border: 1px solid rgb(var(--warning-300)); }
        .dark .oh-settle { background: rgb(var(--gray-900)); }
        .oh-settle .tx { flex: 1; }
        .oh-settle .k { color: rgb(var(--warning-700)); font-size: .82rem; font-weight: 700; }
        .oh-settle .n { font-weight: 800; font-size: 1.1rem; margin-top: .25rem; }
        .oh-settle .n small { color: rgb(var(--gray-500)); font-weight: 500; font-size: .82rem; margin-inline-start: .5rem; }
        .oh-settle .amt { font-size: 1.5rem; font-weight: 800; white-space: nowrap; }
        .oh-settle .amt small { font-size: .82rem; font-weight: 500; color: rgb(var(--gray-500)); margin-inline-start: .3rem; }
        .oh-settle .acts { display: flex; gap: .5rem; }
    </style>

    <div class="oh">
        <div class="oh-head">
            <h1>{{ $home['title'] }}</h1>
            <span class="d">{{ $home['today_label'] }}، {{ $home['date'] }}</span>
        </div>

        @if ($home['settlement'] ?? null)
            @php($st = $home['settlement'])
            <div class="oh-settle" data-settlement="{{ $st['id'] }}">
                <span class="oh-dot"></span>
                <div class="tx">
                    <div class="k">درخواست تسویهٔ فروشنده · {{ $st['time_label'] }}@if ($st['others'] > 0) · و {{ \App\Support\Reports\Fa::digits($st['others']) }} درخواست دیگر @endif</div>
                    <div class="n">{{ $st['seller'] }}<small>{{ $st['kind_label'] }}</small></div>
                </div>
                <div class="amt">{{ $st['value'] }}<small>{{ $st['unit'] }}</small></div>
                <div class="acts">
                    {{ ($this->confirmSettlementAction)(['id' => $st['id']]) }}
                    {{ ($this->rejectSettlementAction)(['id' => $st['id']]) }}
                </div>
            </div>
        @endif

        <div class="oh-stats">
            @foreach ($home['figures'] as $f)
                <div data-figure="{{ $f['key'] }}">
                    <div class="l">{{ $f['label'] }}</div>
                    <div class="v {{ $f['tone'] ? 'oh-'.$f['tone'] : '' }}">{{ $f['value'] }}<small>{{ $f['unit'] }}</small></div>
                </div>
            @endforeach
        </div>

        <div class="oh-grid">
            <section class="oh-card">
                <h2>از آرد تا نان</h2>
                <p class="oh-sent">{!! collect($home['path']['sentence']['parts'])->map(fn ($p) => $p['tone'] ? '<b class="oh-'.e($p['tone']).'">'.e($p['text']).'</b>' : e($p['text']))->implode('') !!}</p>
                @if ($home['path']['steps'])
                    <div class="oh-chain">
                        @foreach ($home['path']['steps'] as $i => $s)
                            @if ($i > 0)<span class="oh-ar">‹</span>@endif
                            <div class="oh-node {{ $s['tone'] }}" data-step="{{ $s['key'] }}">
                                <x-filament::icon class="ic" :icon="['flour' => 'heroicon-o-archive-box', 'chane' => 'heroicon-o-circle-stack', 'sold' => 'heroicon-o-shopping-bag', 'shortage' => 'heroicon-o-exclamation-triangle'][$s['key']]" />
                                <div class="v">{{ $s['value'] }} @if ($s['unit'])<small>{{ $s['unit'] }}</small>@endif</div>
                                <div class="l">{{ $s['label'] }}@if ($s['note'])<br>{{ $s['note'] }}@endif</div>
                            </div>
                        @endforeach
                    </div>
                @endif
                @if ($home['path']['trend'])
                    <div class="oh-trend">{{ implode(' · ', $home['path']['trend']['lines'] ?? [$home['path']['trend']['text']]) }}</div>
                @endif
            </section>

            <section class="oh-tasks">
                <h2>کارهای امروز</h2>
                @forelse ($home['tasks'] as $t)
                    <div class="oh-task" data-task="{{ $t['key'] }}">
                        <span class="oh-dot {{ $t['tone'] }}"></span>
                        <div class="tx">
                            <div class="t1">{{ $t['title'] }}</div>
                            @if ($t['detail'])<div class="t2">{{ $t['detail'] }}</div>@endif
                        </div>
                        @if ($t['panel_url'])
                            <a class="oh-btn {{ $t['key'] === 'nanino' ? 'solid' : '' }}" href="{{ $t['panel_url'] }}">{{ $t['action'] }}</a>
                        @endif
                    </div>
                @empty
                    <div class="oh-empty">{{ $home['empty_tasks'] }}</div>
                @endforelse
            </section>
        </div>
    </div>
</x-filament-panels::page>
