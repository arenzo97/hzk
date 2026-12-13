<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $rota->name }}</title>
    <link rel="stylesheet" href="{{ \App\Portal\PortalAssets::css() }}">
</head>
<body class="portal-share">
    <main class="portal-share__main">
        <h1>{{ $rota->name }}</h1>
        @if ($rota->description)<p>{{ $rota->description }}</p>@endif
        @include('filament.portal.partials.rota-table', ['table' => $table, 'me' => null, 'announcement' => $rota->published_announcement])
    </main>
</body>
</html>
