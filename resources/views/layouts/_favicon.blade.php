{{--
    The site's icons, from public/favicon (made with RealFaviconGenerator):
    the browser tab's (SVG, with PNG and ICO for browsers without SVG
    icons), the iPhone home screen's, and the web app manifest's. Each URL
    changes when its file does, so a new icon isn't hidden by the browser's
    cache. In every page's <head>: layouts/app and the two sign-in pages.
--}}
@php
    $faviconUrl = fn (string $file) => asset("favicon/{$file}").'?v='.@filemtime(public_path("favicon/{$file}"));
@endphp
<link rel="icon" type="image/svg+xml" href="{{ $faviconUrl('favicon.svg') }}">
<link rel="icon" type="image/png" sizes="96x96" href="{{ $faviconUrl('favicon-96x96.png') }}">
<link rel="shortcut icon" href="{{ $faviconUrl('favicon.ico') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ $faviconUrl('apple-touch-icon.png') }}">
<link rel="manifest" href="{{ $faviconUrl('site.webmanifest') }}">
