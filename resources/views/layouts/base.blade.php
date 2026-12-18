<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · {{ config('app.name') }}</title>
    <meta name="description" content="@yield('meta_description', config('app.name').' — self-hosted UPI payment infrastructure for Indian merchants: dynamic UPI QR checkout, payment verification, signed webhooks and a developer API.')">
    <meta name="application-name" content="{{ config('app.name') }}">
    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="@yield('title', 'Dashboard') · {{ config('app.name') }}">
    <meta property="og:description" content="@yield('meta_description', 'UPI QR checkout, payment verification, signed webhooks and a developer API for Indian merchants.')">
    <meta property="og:image" content="{{ asset('brand/icon-512.png') }}">
    <meta name="twitter:card" content="summary">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">
    <meta name="theme-color" content="#4338ca">
    {{-- Google Fonts: Inter (sans) + JetBrains Mono (code) --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body class="h-full bg-slate-50 text-slate-800 antialiased">
    @yield('body')
    @stack('scripts')
</body>
</html>
