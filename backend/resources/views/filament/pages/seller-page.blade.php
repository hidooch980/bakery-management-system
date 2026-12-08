{{--
    «فروشنده» (طرح ۲): یک صفحه برای یک فروشنده. مثل خانهٔ مدیر با یک بلوک
    CSS محدود نوشته شده، چون پنل مرحلهٔ ساخت دارایی ندارد.
--}}
<x-filament-panels::page>
    @php($sellers = $this->sellers())
    @php($p = $this->page())

    <style>
        .sp { direction: rtl; }
        .sp-top { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
        .sp-top .who { color: rgb(var(--gray-500)); font-size: .9rem; }
        .sp h1 { margin: .4rem 0 0; font-size: 1.85rem; font-weight: 800; }
        .sp-pick select { border-radius: .6rem; border: 1px solid rgb(var(--gray-300)); padding: .35rem .7rem; background: transparent; }
        .sp-card { background: #fff; border-radius: 1rem; padding: 1.3rem 1.5rem; box-shadow: 0 1px 3px rgba(0,0,0,.07); margin-top: 1.3rem; }
        .dark .sp-card { background: rgb(var(--gray-900)); }
        .sp-card.soft { background: rgb(var(--gray-50)); }
        .dark .sp-card.soft { background: rgb(var(--gray-900)); }
        .sp-l { color: rgb(var(--gray-500)); font-size: .85rem; }
        .sp-big { font-size: 2.2rem; font-weight: 800; margin-top: .5rem; }
        .sp-big small, .sp-tile .v small { font-size: .85rem; font-weight: 500; color: rgb(var(--gray-500)); margin-inline-start: .35rem; }
        .sp-bad { color: rgb(var(--danger-600)); }
        .sp-warn { color: rgb(var(--warning-600)); }
        .sp-tiles { display: grid; grid-template-columns: 1fr 1fr; gap: .8rem; margin-top: 1rem; }
        .sp-tile { border-radius: .8rem; padding: .9rem 1rem; background: rgb(var(--gray-100)); }
        .dark .sp-tile { background: rgb(var(--gray-800)); }
        .sp-tile.bad { background: rgb(var(--danger-50)); }
        .dark .sp-tile.bad { background: rgb(var(--gray-800)); }
        .sp-tile .v { font-size: 1.4rem; font-weight: 800; margin-top: .4rem; }
        .sp-tile.bad .v { color: rgb(var(--danger-600)); }
        .sp-card h2 { margin: 0 0 .6rem; font-size: 1.1rem; font-weight: 800; }
        .sp-sent { font-size: 1.25rem; line-height: 2.1; margin: 0; }
        .sp-sent b { font-weight: 800; }
        .sp-trend { text-align: center; color: rgb(var(--gray-500)); font-size: .88rem; margin-top: .9rem; }
        .sp-grid { display: grid; grid-template-columns: 1.4fr 1fr; gap: 1.4rem; align-items: start; }
        @media (max-width: 1024px) { .sp-grid { grid-template-columns: 1fr; } }
        .sp table { width: 100%; border-collapse: collapse; }
        .sp th { color: rgb(var(--gray-500)); font-weight: 500; font-size: .82rem; text-align: start; padding: .6rem .5rem; }
        .sp td { padding: .75rem .5rem; border-top: 1px solid rgb(var(--gray-200)); }
        .dark .sp td { border-color: rgb(var(--gray-700)); }
        .sp-task { display: flex; align-items: center; gap: .8rem; background: #fff; border-radius: .9rem; padding: 1rem 1.1rem;
            box-shadow: 0 1px 3px rgba(0,0,0,.07); }
        .dark .sp-task { background: rgb(var(--gray-900)); }
        .sp-dot { width: .6rem; height: .6rem; border-radius: 99px; flex: none; background: rgb(var(--danger-600)); }
        .sp-task .tx { flex: 1; }
        .sp-task .t1 { font-weight: 800; }
        .sp-task .t2 { color: rgb(var(--gray-500)); font-size: .85rem; margin-top: .3rem; }
        .sp-btn { flex: none; border-radius: 99px; padding: .4rem 1.1rem; font-weight: 700; font-size: .9rem; background: rgb(var(--warning-600));
            color: #fff; text-decoration: none; }
        .sp-links { display: flex; gap: 1.4rem; justify-content: center; margin-top: 1rem; }
        .sp-links a { color: rgb(var(--warning-700)); font-weight: 700; font-size: .9rem; text-decoration: none; }
        .sp-foot { color: rgb(var(--gray-500)); font-size: .82rem; margin-top: .8rem; }
        .sp h3 { margin: 1.5rem 0 .7rem; font-size: 1.1rem; font-weight: 800; }
    </style>

    <div class="sp">
        @if (! $p)
            <div class="sp-card">فروشنده‌ای در این نانوایی ثبت نشده است.</div>
        @else
            <div class="sp-top">
                <div>
                    <div class="who">{{ $p['seller']['name'] }} · {{ $p['date'] }}</div>
                    <h1>فروشنده</h1>
                </div>
                @if ($sellers->count() > 1)
                    <label class="sp-pick">
                        <select wire:model.live="sellerId">
                            @foreach ($sellers as $s)
                                <option value="{{ $s->id }}" @selected($s->id === $p['seller']['id'])>{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </div>

            <section class="sp-card soft" data-section="balance">
                <div class="sp-l">ماندهٔ حساب</div>
                <div class="sp-big {{ $p['balance']['tone'] ? 'sp-'.$p['balance']['tone'] : '' }}">{{ $p['balance']['value'] }}<small>{{ $p['currency_label'] }}</small></div>
                <div class="sp-tiles">
                    <div class="sp-tile"><div class="sp-l">کسری باز</div><div class="v">{{ $p['open_shortage_loaves'] }}<small>نان</small></div></div>
                    <div class="sp-tile"><div class="sp-l">پول نقد نزد فروشنده</div><div class="v">{{ $p['cash_held'] }}<small>{{ $p['currency_label'] }}</small></div></div>
                </div>
            </section>

            <section class="sp-card" data-section="summary">
                <h2>جمع‌بندی</h2>
                @if ($p['summary'])
                    <p class="sp-sent">{!! collect($p['summary']['parts'])->map(fn ($x) => $x['tone'] ? '<b class="sp-'.e($x['tone']).'">'.e($x['text']).'</b>' : e($x['text']))->implode('') !!}</p>
                @endif
                <div class="sp-tiles">
                    @foreach ($p['tiles'] as $t)
                        <div class="sp-tile {{ $t['tone'] }}"><div class="v">{{ $t['value'] }}</div><div class="sp-l">{{ $t['label'] }}، {{ $p['currency_label'] }}</div></div>
                    @endforeach
                </div>
                @if ($p['trend'])
                    <div class="sp-trend">{{ $p['trend'] }}</div>
                @endif
            </section>

            <div class="sp-grid">
                <section data-section="recent">
                    <h3>روزهای اخیر</h3>
                    <div class="sp-card" style="margin-top:0;padding:.4rem .9rem">
                        <table>
                            <thead><tr><th>روز</th><th>کارتخوان</th><th>کسری</th><th>تسویه</th></tr></thead>
                            <tbody>
                                @forelse ($p['recent'] as $r)
                                    <tr>
                                        <td>{{ $r['day'] }}</td>
                                        <td>{{ $r['card'] }}</td>
                                        <td class="{{ $r['short_tone'] ? 'sp-bad' : '' }}" style="font-weight:800">{{ $r['short'] }}</td>
                                        <td>{{ $r['settled'] }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="sp-l">در روزهای اخیر فروشی ثبت نشده است.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($p['school_credit'])
                        <div class="sp-foot">{{ $p['school_credit'] }}</div>
                    @endif
                </section>

                <section data-section="task">
                    <h3>کار امروز</h3>
                    @if ($p['task'])
                        <div class="sp-task">
                            <span class="sp-dot"></span>
                            <div class="tx"><div class="t1">{{ $p['task']['title'] }}</div><div class="t2">{{ $p['task']['detail'] }}</div></div>
                            <a class="sp-btn" href="{{ $this->settlementsUrl() }}">{{ $p['task']['action'] }}</a>
                        </div>
                    @else
                        <div class="sp-l">امروز کاری لازم نیست.</div>
                    @endif
                    <div class="sp-links">
                        <a href="{{ $this->ledgerUrl($p['seller']['id']) }}">دفتر حساب</a>
                        @if ($daily = $this->dailyUrl($p['seller']['id']))
                            <a href="{{ $daily }}">ریز روزانه</a>
                        @endif
                    </div>
                </section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
