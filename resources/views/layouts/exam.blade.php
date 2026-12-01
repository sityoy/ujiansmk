<!doctype html>
<html lang="id" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="author" content="PT SITYOY IT SOLUTIONS">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Ujian') — {{ $schoolProfile?->name ?? 'Sistem Ujian Sekolah' }}</title>
    <script src="{{ asset('js/theme.js') }}?v=2"></script>
    @vite(['resources/css/app.css'])
    <link rel="stylesheet" href="{{ asset('css/exam-live.css') }}?v=1">
</head>
<body class="exam-live tryout-page min-h-screen bg-slate-950 text-slate-100 antialiased">
    <main class="exam-live-main">@yield('content')</main>
</body>
</html>
