<!DOCTYPE html>
<html lang="bn" style="--brand: {{ $brand['colours']['main'] }}; --brand-deep: {{ $brand['colours']['deep'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="{{ $brand['colours']['main'] }}">
    <title>{{ $brand['name'] }}</title>
    <link rel="icon" href="{{ $brand['pictures']['favicon'] ?? $brand['pictures']['icon'] ?? url('icon.svg') }}">
    <link rel="apple-touch-icon" href="{{ $brand['pictures']['icon'] ?? url('icon-512.png') }}">
    <link rel="manifest" href="{{ url('manifest.webmanifest') }}">
    @foreach($files['css'] ?? [] as $css)
        <link rel="stylesheet" href="{{ url("build/$css") }}">
    @endforeach
    <script>window.__SALON__ = @json(['base' => rtrim(url('/'), '/'), 'brand' => $brand]);</script>
    <script type="module" src="{{ url('build/'.$files['file']) }}"></script>
</head>
<body><div id="root"></div></body>
</html>
