<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta property="og:site_name" content="SOLO">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta name="twitter:card" content="{{ $previewImage && !$isProfile ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    @if ($previewImage)
        <meta property="og:image" content="{{ $previewImage }}">
        <meta name="twitter:image" content="{{ $previewImage }}">
    @endif
    <title>{{ $title }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
            background: #151311; color: #fbf5ef; font: 16px system-ui, sans-serif; }
        main { width: min(100%, 440px); padding: 32px; background: #211d19; border-radius: 24px; }
        .brand { font-weight: 800; letter-spacing: .18em; color: #ffad87; }
        h1 { font-size: 30px; margin: 20px 0 10px; overflow-wrap: anywhere; }
        p { line-height: 1.55; color: #d5c7bd; overflow-wrap: anywhere; }
        a { color: inherit; }
        .preview { display: block; width: 100%; max-height: 280px; object-fit: cover;
            background: #302820; border-radius: 14px; margin-top: 20px; }
        .avatar { width: 104px; height: 104px; border-radius: 50%; }
        .open { display: block; text-align: center; margin: 26px 0 18px; border-radius: 12px;
            background: #ffad87; color: #231507; padding: 14px; font-weight: 700; text-decoration: none; }
        nav { display: flex; gap: 16px; justify-content: center; flex-wrap: wrap; }
    </style>
</head>
<body>
    <main>
        <div class="brand">SOLO</div>
        @if ($previewImage)
            <img class="preview{{ $isProfile ? ' avatar' : '' }}" src="{{ $previewImage }}" alt="">
        @endif
        <h1>{{ $title }}</h1>
        <p>{{ $description }}</p>
        @if ($openUrl)
            <a class="open" href="{{ $openUrl }}">Open in SOLO</a>
            <nav aria-label="Install SOLO">
                @if ($appStoreUrl)
                    <a href="{{ $appStoreUrl }}">App Store</a>
                @endif
                <a href="https://play.google.com/store/apps/details?id=com.services.solo">Google Play</a>
            </nav>
        @endif
    </main>
</body>
</html>
