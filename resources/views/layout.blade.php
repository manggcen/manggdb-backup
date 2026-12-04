<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    @if (!empty($autoRefresh))
        <meta http-equiv="refresh" content="10">
    @endif
    <title>@yield('title') · Backup {{ config('manggdb-backup.name') }}</title>
    <style>{!! \Manggcen\ManggdbBackup\Support\Panel::css() !!}</style>
</head>
<body>
@hasSection('nav')
    <header class="top">
        <div class="app"><span class="brand">manggdb-backup</span> <span class="app-name">{{ config('manggdb-backup.name') }}</span></div>
        <nav aria-label="Menu panel">
            <a href="{{ route('manggdb-backup.dashboard') }}" @if (request()->routeIs('manggdb-backup.dashboard')) aria-current="page" @endif>Ringkasan</a>
            <a href="{{ route('manggdb-backup.settings') }}" @if (request()->routeIs('manggdb-backup.settings')) aria-current="page" @endif>Pengaturan</a>
            <a href="{{ route('manggdb-backup.security') }}" @if (request()->routeIs('manggdb-backup.security')) aria-current="page" @endif>Keamanan</a>
        </nav>
        <form method="post" action="{{ route('manggdb-backup.logout') }}">
            @csrf
            <button type="submit" class="btn btn-link">Keluar</button>
        </form>
    </header>
@endif
<main>
    @include('manggdb-backup::partials.flash')
    @yield('content')
</main>
@stack('scripts')
</body>
</html>
