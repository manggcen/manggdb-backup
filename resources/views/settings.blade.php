@extends('manggdb-backup::layout')

@section('title', 'Pengaturan')
@section('nav', '1')

@php
    $v = $values;
    $old = fn ($key, $default = null) => old($key, $default);
    $checkedDisks = (array) old('disks', $v['disks']);
    $checkedConnections = (array) old('connections', $v['connections']);
@endphp

@section('content')
<h1>Pengaturan</h1>
<p class="muted">Nilai di sini menggantikan nilai dari file .env. Kolom rahasia yang dikosongkan tetap memakai nilai lama.</p>

@if ($errors->any())
    <div class="notice notice-bad" role="alert">
        Pengaturan belum disimpan:
        <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

@if (session('diskResults'))
    <div class="notice notice-info" role="status">
        Hasil uji tujuan simpan:
        <ul>
            @foreach (session('diskResults') as $result)
                <li><strong>{{ $result['disk'] }}</strong>: {{ $result['ok'] ? 'berhasil' : 'gagal' }}, {{ $result['message'] }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="settings-layout">
    <nav class="toc" aria-label="Bagian pengaturan">
        <ol>
            <li><a href="#database">Database dan jadwal</a></li>
            <li><a href="#tujuan">Tujuan simpan</a></li>
            <li><a href="#password">Password backup</a></li>
            <li><a href="#tabel">Tabel</a></li>
            <li><a href="#aturan">Aturan simpan</a></li>
            <li><a href="#email">Email pemberitahuan</a></li>
            <li><a href="#s3">S3</a></li>
            <li><a href="#gdrive">Google Drive</a></li>
            <li><a href="#uji">Uji tujuan simpan</a></li>
        </ol>
    </nav>

<div class="settings-body">
<form method="post" action="{{ route('manggdb-backup.settings.update') }}" class="stack" id="settings-form">
    @csrf

    <fieldset id="database">
        <legend>Database dan jadwal</legend>
        <div role="group" aria-labelledby="connections-label">
            <p class="field-title" id="connections-label">Database yang dibackup</p>
            @forelse ($availableConnections as $name => $info)
                {{-- Koneksi yang sudah dicentang tetap bisa diubah walau servernya sedang tidak bisa dihubungi. --}}
                <label class="check"><input type="checkbox" name="connections[]" value="{{ $name }}" @checked(in_array($name, $checkedConnections, true)) @disabled(! $info['reachable'] && ! in_array($name, $checkedConnections, true))>
                    <span>{{ $name }} <span class="choice-note">{{ $info['detail'] }}</span></span></label>
            @empty
                <p class="muted">Tidak ada koneksi MySQL, MariaDB, atau PostgreSQL di config/database.php.</p>
            @endforelse
        </div>
        <div>
            <label for="times">Jam backup harian</label>
            <input type="text" id="times" name="times" value="{{ $old('times', $v['times']) }}" placeholder="02:00, 13:00">
            <span class="hint">Format HH:MM, pisahkan dengan koma. Zona waktu {{ config('app.timezone') }}. Kosongkan untuk mematikan backup otomatis.</span>
        </div>
    </fieldset>

    <fieldset id="tujuan">
        <legend>Tujuan simpan</legend>
        <div role="group" aria-labelledby="disks-label">
            <p class="field-title" id="disks-label">Simpan ke</p>
            @foreach ($availableDisks as $name => $info)
                @php($fromPanel = in_array($name, [\Manggcen\ManggdbBackup\Support\Settings::S3_DISK, \Manggcen\ManggdbBackup\Support\Settings::GDRIVE_DISK], true))
                <label class="check"><input type="checkbox" name="disks[]" value="{{ $name }}" @checked(in_array($name, $checkedDisks, true)) @disabled($info['problem'] && ! $fromPanel && ! in_array($name, $checkedDisks, true))>
                    <span>{{ $info['label'] }} <span class="mono muted">{{ $name }}</span>
                        <span class="choice-note @if ($info['problem']) choice-problem @endif">{{ $info['problem'] ?? $info['detail'] }}</span></span></label>
            @endforeach
            <span class="hint">S3 dari panel memakai isian di bagian <a href="#s3">S3</a> di bawah. S3 dari file .env memakai AWS_* di server. Cukup pakai salah satu.</span>
        </div>
        <div>
            <label for="path">Folder</label>
            <input type="text" id="path" name="path" value="{{ $old('path', $v['path']) }}" required>
            <span class="hint">Backup disimpan di folder ini pada setiap tujuan, satu subfolder per database.</span>
        </div>
    </fieldset>

    <fieldset id="password">
        <legend>Password backup</legend>
        <div>
            <label for="password">{{ $v['has_password'] ? 'Ganti password backup' : 'Password backup' }}</label>
            <input type="password" id="password" name="password" autocomplete="new-password" placeholder="{{ $v['has_password'] ? 'Kosongkan bila tidak diganti' : 'Minimal 8 karakter' }}">
            <span class="hint">File backup dikunci zip AES-256 dan bisa dibuka 7-Zip dengan password ini. Simpan juga di tempat lain: tanpa password, backup tidak bisa dibuka sama sekali.</span>
        </div>
        @if ($v['has_password'])
            <label class="check"><input type="checkbox" name="remove_password" value="1"> Hapus password (backup berikutnya tidak dikunci)</label>
        @endif
    </fieldset>

    <fieldset id="tabel">
        <legend>Tabel</legend>
        <div>
            <label for="exclude_tables">Tabel yang tidak dibackup</label>
            <input type="text" id="exclude_tables" name="exclude_tables" value="{{ $old('exclude_tables', $v['exclude_tables']) }}">
        </div>
        <div>
            <label for="schema_only_tables">Tabel yang dibackup strukturnya saja</label>
            <input type="text" id="schema_only_tables" name="schema_only_tables" value="{{ $old('schema_only_tables', $v['schema_only_tables']) }}">
            <span class="hint">Cocok untuk sessions, cache, dan log besar yang isinya tidak perlu dikembalikan.</span>
        </div>
    </fieldset>

    <fieldset id="aturan">
        <legend>Aturan simpan</legend>
        <div class="grid-2">
            <div><label for="r1">Simpan semua selama (hari)</label><input type="number" min="0" id="r1" name="retention[keep_all_days]" value="{{ $old('retention.keep_all_days', $v['retention']['keep_all_days'] ?? 7) }}"></div>
            <div><label for="r2">Lalu 1 per hari selama (hari)</label><input type="number" min="0" id="r2" name="retention[keep_daily_days]" value="{{ $old('retention.keep_daily_days', $v['retention']['keep_daily_days'] ?? 16) }}"></div>
            <div><label for="r3">Lalu 1 per minggu selama (minggu)</label><input type="number" min="0" id="r3" name="retention[keep_weekly_weeks]" value="{{ $old('retention.keep_weekly_weeks', $v['retention']['keep_weekly_weeks'] ?? 8) }}"></div>
            <div><label for="r4">Lalu 1 per bulan selama (bulan)</label><input type="number" min="0" id="r4" name="retention[keep_monthly_months]" value="{{ $old('retention.keep_monthly_months', $v['retention']['keep_monthly_months'] ?? 4) }}"></div>
            <div><label for="r5">Batas total per database (MB, 0 = tanpa batas)</label><input type="number" min="0" id="r5" name="retention[max_megabytes]" value="{{ $old('retention.max_megabytes', $v['retention']['max_megabytes'] ?? 5000) }}"></div>
        </div>
        <span class="hint">Backup terbaru tidak pernah dihapus.</span>
    </fieldset>

    <fieldset id="email">
        <legend>Email pemberitahuan</legend>
        <div>
            <label for="mail_to">Kirim ke</label>
            <input type="text" id="mail_to" name="mail_to" value="{{ $old('mail_to', $v['mail_to']) }}" placeholder="email@example.com">
            <span class="hint">Dikirim saat backup gagal, memakai pengaturan email aplikasi (MAIL_*). Kosongkan bila tidak perlu.</span>
        </div>
        <label class="check"><input type="checkbox" name="notify_success" value="1" @checked(old('notify_success', $v['notify_success']))> Kirim juga saat backup berhasil</label>
    </fieldset>

    <fieldset id="s3">
        <legend>S3: AWS asli atau penyedia lain</legend>
        <p class="muted small">Isian ini dipakai oleh tujuan <strong>S3 dari panel ini</strong> (<span class="mono">manggdb-s3</span>). Centang juga di <a href="#tujuan">Tujuan simpan</a>. Butuh paket league/flysystem-aws-s3-v3. Kosongkan semua kolom untuk menghapus pengaturan S3.</p>
        <p class="small">Penyedia lain seperti IDCloudHost memakai cara yang sama dengan AWS. Bedanya hanya di endpoint dan path-style:</p>
        <dl class="providers">
            <div><dt>AWS asli</dt><dd>Endpoint dikosongkan, path-style tidak dicentang, region sesuai bucket.</dd></div>
            <div><dt>IDCloudHost</dt><dd>Endpoint <span class="mono">https://is3.cloudhost.id</span>, path-style dicentang.</dd></div>
            <div><dt>MinIO</dt><dd>Endpoint alamat server MinIO, path-style dicentang.</dd></div>
            <div><dt>Cloudflare R2</dt><dd>Endpoint <span class="mono">https://ID-AKUN.r2.cloudflarestorage.com</span>, region <span class="mono">auto</span>.</dd></div>
            <div><dt>Wasabi</dt><dd>Endpoint <span class="mono">https://s3.REGION.wasabisys.com</span>, region sama dengan di endpoint.</dd></div>
        </dl>
        <div class="grid-2">
            <div><label for="s3k">Access key</label><input type="text" id="s3k" name="s3[key]" value="{{ $old('s3.key', $v['s3']['key'] ?? '') }}" autocomplete="off"></div>
            <div><label for="s3s">Secret key</label><input type="password" id="s3s" name="s3[secret]" autocomplete="new-password" placeholder="{{ $v['s3']['has_secret'] ? 'Tersimpan, kosongkan bila tidak diganti' : '' }}"></div>
            <div><label for="s3b">Bucket</label><input type="text" id="s3b" name="s3[bucket]" value="{{ $old('s3.bucket', $v['s3']['bucket'] ?? '') }}"></div>
            <div><label for="s3r">Region</label><input type="text" id="s3r" name="s3[region]" value="{{ $old('s3.region', $v['s3']['region'] ?? '') }}" placeholder="ap-southeast-1"></div>
            <div><label for="s3e">Endpoint (kosongkan untuk AWS asli)</label><input type="url" id="s3e" name="s3[endpoint]" value="{{ $old('s3.endpoint', $v['s3']['endpoint'] ?? '') }}" placeholder="https://..."></div>
        </div>
        <label class="check"><input type="checkbox" name="s3[use_path_style_endpoint]" value="1" @checked(old('s3.use_path_style_endpoint', $v['s3']['use_path_style_endpoint'] ?? false))> Path-style endpoint (IDCloudHost, MinIO)</label>
    </fieldset>

    <fieldset id="gdrive">
        <legend>Google Drive</legend>
        <p class="muted small">Membuat disk <span class="mono">manggdb-gdrive</span>. Cara termudah: jalankan <span class="mono">php artisan manggdb-backup:gdrive-auth</span> di server, isiannya tersimpan otomatis.</p>
        <div class="grid-2">
            <div><label for="gc">Client ID</label><input type="text" id="gc" name="gdrive[client_id]" value="{{ $old('gdrive.client_id', $v['gdrive']['client_id'] ?? '') }}" autocomplete="off"></div>
            <div><label for="gs">Client secret</label><input type="password" id="gs" name="gdrive[client_secret]" autocomplete="new-password" placeholder="{{ $v['gdrive']['has_secret'] ? 'Tersimpan, kosongkan bila tidak diganti' : '' }}"></div>
            <div><label for="gt">Refresh token</label><input type="password" id="gt" name="gdrive[refresh_token]" autocomplete="new-password" placeholder="{{ $v['gdrive']['has_token'] ? 'Tersimpan, kosongkan bila tidak diganti' : '' }}"></div>
            <div><label for="gf">ID folder (opsional)</label><input type="text" id="gf" name="gdrive[folder_id]" value="{{ $old('gdrive.folder_id', $v['gdrive']['folder_id'] ?? '') }}"></div>
        </div>
    </fieldset>

    <div class="savebar">
        <button type="submit" class="btn btn-primary">Simpan pengaturan</button>
        <span class="muted small">Berlaku untuk backup berikutnya.</span>
    </div>
</form>

<form method="post" action="{{ route('manggdb-backup.settings.test') }}" id="uji">
    @csrf
    <fieldset>
        <legend>Uji tujuan simpan</legend>
        <p class="muted small">Menulis, membaca, lalu menghapus satu file kecil di setiap tujuan yang sudah disimpan. Simpan pengaturan dulu bila baru mengubah tujuan.</p>
        <div class="actions"><button type="submit" class="btn">Uji tujuan simpan</button></div>
    </fieldset>
</form>
</div>
</div>
@endsection
