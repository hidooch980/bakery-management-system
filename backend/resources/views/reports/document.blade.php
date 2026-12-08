{{-- سند کامل برای PDF و چاپِ اپ: سربرگ + بدنهٔ مشترک. --}}
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>{{ $doc['title'] }} — {{ $doc['period']['label'] }}</title>
    @include('reports.styles')
    <style>
        body { font-family: vazirmatn, Vazirmatn, sans-serif; direction: rtl; font-size: 12px; }
        .rpt-head { border-bottom: 2px solid #d97706; padding-bottom: 6px; margin-bottom: 10px; }
        .rpt-head h1 { font-size: 18px; margin: 0; }
        .rpt-head div { color: #4b5563; font-size: 12px; }
    </style>
</head>
<body>
    <div class="rpt-head">
        <h1>{{ \App\Support\CurrentBakery::get()?->name }} — {{ $doc['title'] }}</h1>
        <div>{{ $doc['period']['label'] }}@if ($doc['previous']) • مقایسه با {{ $doc['previous']['label'] }}@endif</div>
    </div>
    @include('reports.body', ['doc' => $doc, 'forPdf' => $forPdf ?? false])
</body>
</html>
