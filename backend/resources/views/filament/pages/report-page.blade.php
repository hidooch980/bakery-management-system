{{--
    صفحهٔ گزارش در پنل: نوار انتخاب دوره و خروجی، و بدنهٔ مشترک گزارش.
--}}
<x-filament-panels::page>
    @include('reports.styles')
    <style>
        .rpt-controls { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 10px 12px; margin-bottom: 14px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .dark .rpt-controls { background: #111827; border-color: #374151; }
        .rpt-seg { display: inline-flex; background: #f3f4f6; border-radius: 10px; padding: 3px; }
        .dark .rpt-seg { background: #1f2937; }
        .rpt-seg button { padding: 6px 12px; border-radius: 8px; font-size: 13px; color: #4b5563; }
        .rpt-seg button.on { background: #d97706; color: #fff; font-weight: 700; }
        .rpt-nav { display: inline-flex; align-items: center; gap: 6px; }
        .rpt-btn { border: 1px solid #d1d5db; border-radius: 8px; padding: 5px 10px; font-size: 13px; background: #fff; color: #374151; }
        .dark .rpt-btn { background: #1f2937; color: #e5e7eb; border-color: #374151; }
        .rpt-btn-xlsx { background: #15803d; color: #fff; border-color: #15803d; }
        .rpt-btn-pdf { background: #b91c1c; color: #fff; border-color: #b91c1c; }
        .rpt-label { font-weight: 700; font-size: 14px; }
        .rpt-input { border: 1px solid #d1d5db; border-radius: 8px; padding: 4px 8px; width: 120px; font-size: 13px; background: transparent; }
        .rpt-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
    </style>

    <div class="rpt-controls">
        <div class="rpt-row">
            @unless ($ignoresPeriod)
                <div class="rpt-seg">
                    @foreach ($kinds as $k => $label)
                        <button type="button" wire:click="setKind('{{ $k }}')" @class(['on' => $kind === $k])>{{ $label }}</button>
                    @endforeach
                </div>
                <div class="rpt-nav">
                    <button type="button" class="rpt-btn" wire:click="shift(-1)" title="دورهٔ قبل">‹ قبلی</button>
                    <span class="rpt-label">{{ $doc['period']['label'] }}</span>
                    <button type="button" class="rpt-btn" wire:click="shift(1)" title="دورهٔ بعد">بعدی ›</button>
                    <button type="button" class="rpt-btn" wire:click="thisPeriod">امروز</button>
                </div>
                @if ($kind === 'custom')
                    <div class="rpt-nav">
                        <span>از</span><input class="rpt-input" wire:model.blur="from" placeholder="۱۴۰۵/۰۸/۰۱">
                        <span>تا</span><input class="rpt-input" wire:model.blur="to" placeholder="۱۴۰۵/۰۸/۳۰">
                    </div>
                @endif
                <label class="rpt-nav"><input type="checkbox" wire:model.live="compare" @checked($compare)> مقایسه با دورهٔ قبل</label>
            @else
                <span class="rpt-label">{{ $doc['period']['label'] }}</span>
                <label class="rpt-nav">افق:
                    <select class="rpt-input" wire:model.live="weeks">
                        @foreach ([4, 8, 12] as $w)<option value="{{ $w }}">{{ \App\Support\Reports\Fa::number($w) }} هفته</option>@endforeach
                    </select>
                </label>
            @endunless
            @if ($people)
                <label class="rpt-nav">کارنامهٔ:
                    <select class="rpt-input" style="width: 180px" wire:model.live="person">
                        <option value="">— انتخاب نفر —</option>
                        @foreach ($people as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
            @endif
            @if ($partners)
                <label class="rpt-nav">همکار:
                    <select class="rpt-input" style="width: 200px" wire:model.live="partner">
                        <option value="">— اولین همکارِ دارای ردیف —</option>
                        @foreach ($partners as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
            @endif
        </div>
        <div class="rpt-nav">
            <a class="rpt-btn rpt-btn-xlsx" href="{{ $this->exportUrl('xlsx') }}">⬇ اکسل</a>
            <a class="rpt-btn rpt-btn-pdf" href="{{ $this->exportUrl('pdf') }}">⬇ PDF</a>
            <button type="button" class="rpt-btn" onclick="window.print()">🖨 چاپ</button>
        </div>
    </div>

    @if ($doc['previous'])
        <div class="rpt-muted" style="font-size: 12px; margin: -6px 0 10px;">مقایسه با {{ $doc['previous']['label'] }}</div>
    @endif

    @include('reports.body', ['doc' => $doc, 'forPdf' => false])
</x-filament-panels::page>
