<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>خروج دستگاه — خبازی ملازهی</title>
    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #111214;
            color: #F4F4F2;
            font-family: Vazirmatn, Tahoma, sans-serif;
            padding: 20px;
        }
        .card {
            max-width: 420px;
            width: 100%;
            background: #1D1F23;
            border: 1px solid #2A2C30;
            border-radius: 18px;
            padding: 28px 24px;
            text-align: center;
        }
        .badge {
            display: inline-flex;
            width: 56px;
            height: 56px;
            border-radius: 16px;
            align-items: center;
            justify-content: center;
            font-size: 28px;
            margin-bottom: 14px;
            background: rgba(76, 191, 135, 0.16);
            color: #4CBF87;
        }
        h1 {
            margin: 0 0 10px;
            font-size: 20px;
            font-weight: 800;
        }
        p {
            margin: 0 0 12px;
            color: #B4B6BC;
            font-size: 14px;
            line-height: 1.8;
        }
        .device {
            display: inline-block;
            margin: 6px 0 14px;
            padding: 6px 12px;
            border-radius: 10px;
            background: #17191D;
            border: 1px solid #2A2C30;
            color: #F5C518;
            font-size: 13px;
            direction: ltr;
        }
        .hint {
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px solid #2A2C30;
            font-size: 12px;
            color: #8E929B;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="badge">✓</div>
        @if ($revoked)
            <h1>دستگاه با موفقیت خارج شد</h1>
            @if ($deviceName)
                <div class="device">{{ $deviceName }}</div>
            @endif
            <p>نشست این دستگاه همین الان باطل شد و دیگر دسترسی به حساب شما ندارد.</p>
            <p class="hint">اگر فکر می‌کنید کسی رمز عبورتان را می‌داند، از داخل اپ رمز خود را تغییر دهید.</p>
        @else
            <h1>این دستگاه قبلاً خارج شده است</h1>
            <p>نشست این دستگاه دیگر فعال نیست و نیازی به اقدام دیگری نیست.</p>
        @endif
    </div>
</body>
</html>
