<!doctype html>
<html @if(in_array(request('theme'), ['light', 'dark'], true))data-theme="{{ request('theme') }}" @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        :root {
            color-scheme: light;
            --paper: #fff;
            --ink: #202124;
            --link: #0645ad;
        }
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme]) { color-scheme: dark; --paper: #151619; --ink: #f2f3f5; --link: #96caff; }
        }
        :root[data-theme="dark"] { color-scheme: dark; --paper: #151619; --ink: #f2f3f5; --link: #96caff; }
        html, body { background: var(--paper); color: var(--ink); }
        body { margin: auto; padding: 1rem; max-width: 70ch; font: 1rem/1.6 system-ui, sans-serif; overflow-wrap: anywhere; }
        /* Override pasted editor colors while keeping emphasis and layout. */
        body * { color: inherit !important; background: transparent !important; -webkit-text-fill-color: currentColor !important; }
        body a { color: var(--link) !important; text-decoration: underline; }
        img { max-width: 100%; height: auto; }
    </style>
</head>
<body>
    @if ($showHeading)
        <h1>{{ $title }}</h1>
    @endif
    {!! $content !!}
</body>
</html>
