{{--
    بدنهٔ مشترک هر گزارش: کارت‌های عدد، یادداشت‌ها، نمودارها و جدول‌ها.
    همین یک فایل در پنل، چاپ و PDF استفاده می‌شود تا هر سه یک چیز بگویند.
    PDF (mPDF) گرید و فلکس نمی‌فهمد، پس کارت‌ها آنجا جدول‌اند.
--}}
@php($forPdf = $forPdf ?? false)
<div class="rpt">
    @if ($forPdf)
        <table class="rpt-kpis-table"><tr>
        @foreach ($doc['kpis'] as $i => $k)
            @if ($i > 0 && $i % 4 === 0)</tr><tr>@endif
            <td class="rpt-kpi">
                <div class="rpt-kpi-label">{{ $k['label'] }}</div>
                <div class="rpt-kpi-value tone-{{ $k['tone'] ?? 'none' }}">{{ $k['value'] }}</div>
                @if ($k['change'])<div class="rpt-chg tone-{{ $k['change']['tone'] ?? 'none' }}">{{ $k['change']['text'] }} نسبت به قبل</div>@endif
                @if ($k['note'])<div class="rpt-kpi-note">{{ $k['note'] }}</div>@endif
            </td>
        @endforeach
        </tr></table>
    @else
        <div class="rpt-kpis">
            @foreach ($doc['kpis'] as $k)
                <div class="rpt-kpi">
                    <div class="rpt-kpi-label">{{ $k['label'] }}</div>
                    <div class="rpt-kpi-value tone-{{ $k['tone'] ?? 'none' }}">{{ $k['value'] }}</div>
                    @if ($k['change'])<div class="rpt-chg tone-{{ $k['change']['tone'] ?? 'none' }}">{{ $k['change']['text'] }} <span class="rpt-muted">نسبت به قبل</span></div>@endif
                    @if ($k['note'])<div class="rpt-kpi-note">{{ $k['note'] }}</div>@endif
                </div>
            @endforeach
        </div>
    @endif

    @foreach ($doc['notes'] as $n)
        <div class="rpt-note rpt-note-{{ $n['kind'] }}">{{ $n['text'] }}</div>
    @endforeach

    @foreach ($doc['sections'] as $s)
        <div class="rpt-card">
            <div class="rpt-card-title">{{ $s['title'] }}</div>
            @if ($s['note'])<div class="rpt-card-note">{{ $s['note'] }}</div>@endif
            @if ($s['chart'])
                <div class="rpt-chart">{!! \App\Support\Reports\ChartSvg::render($s['chart'], $forPdf ? 960 : 1000, 220) !!}</div>
                <div class="rpt-legend">
                    @foreach (\App\Support\Reports\ChartSvg::legend($s['chart']) as $l)
                        <span><i style="background: {{ $l['color'] }}"></i>{{ $l['name'] }}</span>
                    @endforeach
                </div>
            @endif
            @if ($s['columns'])
                <div class="rpt-table-wrap">
                <table class="rpt-table">
                    <thead><tr>@foreach ($s['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
                    <tbody>
                        @forelse ($s['rows'] as $row)
                            <tr>@foreach ($row as $cell)<td class="tone-{{ $cell['tone'] ?? 'none' }}">{{ $cell['text'] }}</td>@endforeach</tr>
                        @empty
                            <tr><td colspan="{{ count($s['columns']) }}" class="tone-muted">در این بازه چیزی ثبت نشده است.</td></tr>
                        @endforelse
                    </tbody>
                    @if ($s['foot'])
                        <tfoot><tr>@foreach ($s['foot'] as $cell)<td class="tone-{{ $cell['tone'] ?? 'none' }}">{{ $cell['text'] }}</td>@endforeach</tr></tfoot>
                    @endif
                </table>
                </div>
            @endif
        </div>
    @endforeach
    <div class="rpt-muted rpt-foot">مبالغ به {{ $doc['currency'] }} • ساخته‌شده {{ $doc['generated_at'] }}</div>
</div>
