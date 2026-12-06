@extends('manggdb-backup::layout', ['autoRefresh' => $inProgress])

@section('title', 'Ringkasan')
@section('nav', '1')

@php
    $fmtSize = fn ($bytes) => \Manggcen\ManggdbBackup\Http\Controllers\DashboardController::size($bytes);
    $statusLabel = ['success' => 'Berhasil', 'partial' => 'Sebagian', 'failed' => 'Gagal', 'running' => 'Berjalan', 'queued' => 'Antri'];
    $dayLabel = ['success' => 'berhasil', 'partial' => 'tersimpan sebagian', 'failed' => 'gagal', 'none' => 'tidak ada backup'];
    $triggerLabel = ['scheduled' => 'Terjadwal', 'manual' => 'Panel', 'command' => 'Perintah'];
@endphp

@section('content')
<section class="status status-{{ $state['tone'] }}" aria-labelledby="state-title">
    <div class="status-head">
        <div class="status-text">
            <h1 id="state-title">
                <svg class="status-icon" viewBox="0 0 20 20" aria-hidden="true">
                    @if ($state['tone'] === 'ok')
                        <path d="M4.5 10.5l3.5 3.5 7.5-8" />
                    @elseif ($state['tone'] === 'bad')
                        <path d="M6 6l8 8M14 6l-8 8" />
                    @elseif ($state['tone'] === 'info')
                        <path d="M10 4v6l4 2" />
                    @else
                        <path d="M10 5v6M10 14.5v.5" />
                    @endif
                </svg>
                {{ $state['title'] }}
            </h1>
            <p>{{ $state['detail'] }}</p>
        </div>
        <form method="post" action="{{ route('manggdb-backup.backup') }}">
            @csrf
            <button type="submit" class="btn btn-primary" @disabled($inProgress)>{{ $inProgress ? 'Menunggu backup selesai' : 'Backup sekarang' }}</button>
        </form>
    </div>

    @foreach ($summary as $connection => $item)
        <div class="conn">
            <div class="conn-meta">
                <span class="conn-name">{{ $connection }}</span>
                <span class="muted">{{ $item['successDays'] }} dari 30 hari berhasil</span>
                <span class="muted">Berikutnya {{ $item['next'] ? $item['next']->format('d-m H:i') : 'tidak dijadwalkan' }}</span>
            </div>
            <ol class="strip" aria-label="Backup {{ $connection }} 30 hari terakhir">
                @foreach ($item['days'] as $day)
                    <li class="day day-{{ $day['status'] }}" title="{{ $day['date']->locale('id')->translatedFormat('j M') }}: {{ $dayLabel[$day['status']] }}">
                        <span class="sr-only">{{ $day['date']->locale('id')->translatedFormat('j F') }}: {{ $dayLabel[$day['status']] }}</span>
                    </li>
                @endforeach
            </ol>
        </div>
    @endforeach

    <div class="status-foot">
        <span class="legend"><i class="day day-success"></i>berhasil</span>
        <span class="legend"><i class="day day-partial"></i>sebagian</span>
        <span class="legend"><i class="day day-failed"></i>gagal</span>
        <span class="legend"><i class="day day-none"></i>tidak ada backup</span>
        <span class="legend"><i class="day day-none day-today"></i>hari ini</span>
        <span class="muted schedule">Jadwal {{ $scheduleEnabled && $times ? implode(', ', $times).' '.config('app.timezone') : 'mati' }}</span>
    </div>
</section>

@if ($warnings)
    <ul class="warnings" aria-label="Perlu perhatian">
        @foreach ($warnings as $warning)
            <li>{{ $warning }}</li>
        @endforeach
    </ul>
@endif

<h2 id="history">Riwayat backup</h2>
@if ($logs->isEmpty())
    <div class="table-wrap empty">
        <p>Belum ada riwayat. Backup pertama akan muncul di sini, lengkap dengan tombol unduh.</p>
    </div>
@else
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th scope="col">Waktu</th>
                <th scope="col">Database</th>
                <th scope="col">Status</th>
                <th scope="col">Ukuran</th>
                <th scope="col">Keterangan</th>
                <th scope="col"><span class="sr-only">Aksi</span></th>
            </tr>
            </thead>
            <tbody>
            @foreach ($logs as $log)
                <tr>
                    <td data-label="Waktu">{{ ($log->started_at ?? $log->created_at)?->format('d-m-Y H:i') }}<br><span class="muted small">{{ $triggerLabel[$log->trigger] ?? $log->trigger }}{{ $log->duration_seconds ? ', '.number_format($log->duration_seconds, 1, ',', '.').' detik' : '' }}</span></td>
                    <td data-label="Database" class="inline">{{ $log->connection }}</td>
                    <td data-label="Status" class="inline">
                        <span class="tag tag-{{ $log->status }}">{{ $statusLabel[$log->status] ?? $log->status }}</span>
                        @if ($log->verified_at)
                            <br><span class="small {{ $log->verify_passed ? '' : 'muted' }}">{{ $log->verify_passed ? 'Lulus uji restore' : 'Gagal uji restore' }}</span>
                        @endif
                    </td>
                    <td data-label="Ukuran" class="inline">{{ $fmtSize($log->file_size) }}</td>
                    <td data-label="Keterangan" @class(['is-empty' => trim((string) $log->message) === ''])><span class="message" title="{{ $log->message }}">{{ \Illuminate\Support\Str::limit((string) $log->message, 160) }}</span></td>
                    <td>
                        @if ($log->hasFile())
                            <button type="button" class="btn btn-small" data-download="{{ $log->id }}" data-disks="{{ implode(',', array_keys($log->disks)) }}" data-file="{{ $log->file_name }}">Unduh</button>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="pagination">
        @if ($logs->previousPageUrl())<a class="btn" href="{{ $logs->previousPageUrl() }}#history">Lebih baru</a>@else<span></span>@endif
        @if ($logs->nextPageUrl())<a class="btn" href="{{ $logs->nextPageUrl() }}#history">Lebih lama</a>@endif
    </div>
@endif

<dialog id="download-dialog" aria-labelledby="download-title">
    <form method="post" action="{{ route('manggdb-backup.download') }}" class="stack" id="download-form">
        @csrf
        <h3 id="download-title">Unduh backup</h3>
        <p class="mono" id="download-file"></p>
        <input type="hidden" name="log" id="download-log">
        <div id="download-disk-wrap">
            <label for="download-disk">Ambil dari</label>
            <select name="disk" id="download-disk"></select>
        </div>
        <div>
            <label for="download-pin">PIN unduh</label>
            <input type="password" name="pin" id="download-pin" inputmode="numeric" autocomplete="off" required pattern="\d{6,8}">
            <span class="hint">PIN 6 sampai 8 angka yang dibuat saat instalasi.</span>
        </div>
        <div class="actions">
            <button type="submit" class="btn btn-primary">Unduh file</button>
            <button type="button" class="btn" id="download-cancel">Batal</button>
        </div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
    var dialog = document.getElementById('download-dialog');
    if (!dialog) return;
    var select = document.getElementById('download-disk');

    document.querySelectorAll('[data-download]').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('download-log').value = button.dataset.download;
            document.getElementById('download-file').textContent = button.dataset.file;
            select.innerHTML = '';
            button.dataset.disks.split(',').forEach(function (disk) {
                var option = document.createElement('option');
                option.value = disk;
                option.textContent = disk;
                select.appendChild(option);
            });
            document.getElementById('download-disk-wrap').hidden = select.options.length < 2;
            document.getElementById('download-pin').value = '';
            dialog.showModal();
            document.getElementById('download-pin').focus();
        });
    });

    document.getElementById('download-cancel').addEventListener('click', function () { dialog.close(); });
    // PIN tidak dibiarkan tersisa di form setelah unduhan dimulai.
    document.getElementById('download-form').addEventListener('submit', function () {
        setTimeout(function () { document.getElementById('download-pin').value = ''; dialog.close(); }, 0);
    });
})();
</script>
@endpush
