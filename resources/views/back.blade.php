<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $brand['title'] }}</title>
    <style>
        body { margin: 0; background: {{ $brand['colours']['ground'] }}; color: {{ $brand['colours']['ink'] }}; font: 18px/1.5 "Anek Bangla", "Noto Sans Bengali", sans-serif }
        header { background: {{ $brand['colours']['main'] }}; color: #fff; padding: 20px 24px; font-size: 20px; font-weight: 700 }
        main { padding: 40px 24px; max-width: 420px; margin: 0 auto }
        a { display: block; background: {{ $brand['colours']['main'] }}; color: #fff; text-align: center; padding: 14px; border-radius: 4px; font-weight: 600; text-decoration: none; margin-top: 24px }
    </style>
</head>
<body>
    <header>{{ $brand['name'] }}</header>
    <main>
        <p>অ্যাপে ফিরে যাচ্ছি। নিজে থেকে না খুললে নিচের বোতাম চাপুন।</p>
        <a href="{{ $to }}">অ্যাপে ফিরে যান</a>
    </main>
    <script>location.href = document.querySelector('a').href</script>
</body>
</html>
