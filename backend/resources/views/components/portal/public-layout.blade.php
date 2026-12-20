@props(['title' => null])
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <link rel="stylesheet" href="{{ \App\Portal\PortalAssets::css() }}">
    @if ($favicon = \App\Portal\PortalBranding::faviconUrl())
        <link rel="icon" href="{{ $favicon }}">
    @endif
</head>
<body class="portal-share">
    <main class="portal-share__main">
        {{ $slot }}
    </main>
    {{ $scripts ?? "" }}
</body>
</html>
