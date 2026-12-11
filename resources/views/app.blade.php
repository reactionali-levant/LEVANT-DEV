<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- Sanctum's stateful pipeline (StartSession + Cookies + CSRF) is
         dispatched only when the request's Referer (or, as fallback,
         Origin) matches SANCTUM_STATEFUL_DOMAINS. Browsers always send
         Origin for POST but NOT for same-origin XHR GET, so polling
         GETs would land without either header — Sanctum bails, no
         session loads, the auth middleware sees a guest, and the SPA
         starts hammering 401. Forcing a Referer-friendly policy here
         overrides any restrictive Referrer-Policy header coming from
         the web server (e.g. nginx add_header Referrer-Policy
         "no-referrer") for requests originating from the SPA. --}}
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>{{ config('app.name', 'ليفانت لينك') }}</title>
    <link rel="icon" type="image/svg+xml" href="/brand/icon.svg">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&family=Cairo:wght@400;600;800&display=swap" rel="stylesheet">

    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
