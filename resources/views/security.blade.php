@extends('manggdb-backup::layout')

@section('title', 'Keamanan')
@section('nav', '1')

@section('content')
<h1>Keamanan</h1>
<p class="muted">Password panel dipakai untuk masuk. PIN unduh diminta setiap kali file backup diunduh.</p>

<div class="sections">
    <form method="post" action="{{ route('manggdb-backup.security.password') }}">
        @csrf
        <fieldset>
            <legend>Ganti password panel</legend>
            @foreach ($errors->password->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
            <div class="grid-2">
                <div><label for="cp1">Password saat ini</label><input type="password" id="cp1" name="current_password" required autocomplete="current-password"></div>
                <div><label for="np1">Password baru</label><input type="password" id="np1" name="password" required minlength="10" autocomplete="new-password"><span class="hint">Minimal 10 karakter.</span></div>
                <div><label for="np2">Ulangi password baru</label><input type="password" id="np2" name="password_confirmation" required autocomplete="new-password"></div>
            </div>
            <div class="actions"><button type="submit" class="btn btn-primary">Ganti password</button></div>
        </fieldset>
    </form>

    <form method="post" action="{{ route('manggdb-backup.security.pin') }}">
        @csrf
        <fieldset>
            <legend>Ganti PIN unduh</legend>
            @foreach ($errors->pin->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
            <div class="grid-2">
                <div><label for="cp2">Password panel</label><input type="password" id="cp2" name="current_password" required autocomplete="current-password"></div>
                <div><label for="pin1">PIN baru</label><input type="password" id="pin1" name="pin" required inputmode="numeric" pattern="\d{6,8}" autocomplete="off"><span class="hint">6 sampai 8 angka.</span></div>
                <div><label for="pin2">Ulangi PIN baru</label><input type="password" id="pin2" name="pin_confirmation" required inputmode="numeric" pattern="\d{6,8}" autocomplete="off"></div>
            </div>
            <div class="actions"><button type="submit" class="btn btn-primary">Ganti PIN</button></div>
        </fieldset>
    </form>

    <section aria-labelledby="downloads-title">
        <h2 id="downloads-title">Unduhan terakhir</h2>
        @if ($downloads->isEmpty())
            <div class="table-wrap empty"><p>Belum ada backup yang diunduh dari panel.</p></div>
        @else
            <div class="table-wrap">
                <table>
                    <thead><tr><th scope="col">Waktu</th><th scope="col">File</th><th scope="col">Dari</th><th scope="col">Alamat IP</th></tr></thead>
                    <tbody>
                    @foreach ($downloads as $download)
                        <tr>
                            <td data-label="Waktu">{{ $download->created_at?->format('d-m-Y H:i') }}</td>
                            <td data-label="File" class="mono">{{ $download->file_name }}</td>
                            <td data-label="Dari">{{ $download->disk }}</td>
                            <td data-label="Alamat IP">{{ $download->ip_address }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <form method="post" action="{{ route('manggdb-backup.security.disable') }}">
        @csrf
        <fieldset>
            <legend>Matikan panel</legend>
            <p class="muted small">Alamat panel akan menampilkan halaman tidak ditemukan. Backup otomatis tetap berjalan. Menyalakan lagi hanya bisa dari server: <span class="mono">php artisan manggdb-backup:panel on</span>.</p>
            @foreach ($errors->disable->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
            <div><label for="cp3">Password panel</label><input type="password" id="cp3" name="current_password" required autocomplete="current-password"></div>
            <div class="actions"><button type="submit" class="btn btn-danger">Matikan panel</button></div>
        </fieldset>
    </form>
</div>
@endsection
