<?php

namespace Manggcen\ManggdbBackup\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\DatabaseServer;
use Manggcen\ManggdbBackup\Support\Disks;
use Manggcen\ManggdbBackup\Support\Settings;
use Throwable;

class SettingsController
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function edit(): View
    {
        $s3 = (array) $this->settings->get('s3', []);
        $gdrive = (array) $this->settings->get('gdrive', []);

        return view('manggdb-backup::settings', [
            'availableDisks' => $this->availableDisks(),
            'availableConnections' => $this->availableConnections(),
            'values' => [
                'connections' => (array) config('manggdb-backup.connections', []),
                'disks' => (array) config('manggdb-backup.disks', []),
                'path' => (string) config('manggdb-backup.path'),
                'times' => implode(', ', (array) config('manggdb-backup.schedule.times', [])),
                'has_password' => (string) config('manggdb-backup.password') !== '',
                'exclude_tables' => implode(', ', (array) config('manggdb-backup.exclude_tables', [])),
                'schema_only_tables' => implode(', ', (array) config('manggdb-backup.schema_only_tables', [])),
                'mail_to' => implode(', ', (array) config('manggdb-backup.notifications.mail_to', [])),
                'notify_success' => (bool) config('manggdb-backup.notifications.on_success'),
                'retention' => (array) config('manggdb-backup.retention', []),
                's3' => array_merge($s3, ['secret' => null, 'has_secret' => ! empty($s3['secret'])]),
                'gdrive' => array_merge($gdrive, ['client_secret' => null, 'refresh_token' => null, 'has_secret' => ! empty($gdrive['client_secret']), 'has_token' => ! empty($gdrive['refresh_token'])]),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $list = fn (?string $value) => array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $value) ?: []), fn ($v) => $v !== ''));

        $input = [
            'connections' => (array) $request->input('connections', []),
            'disks' => (array) $request->input('disks', []),
            'path' => trim((string) $request->input('path'), " /"),
            'times' => $list($request->input('times')),
            'exclude_tables' => $list($request->input('exclude_tables')),
            'schema_only_tables' => $list($request->input('schema_only_tables')),
            'mail_to' => $list($request->input('mail_to')),
            'password' => (string) $request->input('password'),
            'retention' => (array) $request->input('retention', []),
            's3' => (array) $request->input('s3', []),
            'gdrive' => (array) $request->input('gdrive', []),
        ];

        $validator = Validator::make($input, [
            'connections' => ['required', 'array', 'min:1'],
            'connections.*' => ['string', 'in:'.implode(',', $this->connectionNames())],
            'disks' => ['required', 'array', 'min:1'],
            'disks.*' => ['string', 'not_in:public'],
            'path' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9_.\/-]+$/', 'not_regex:/\.\./'],
            'times' => ['array'],
            'times.*' => ['regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'exclude_tables.*' => ['regex:/^[A-Za-z0-9_$.]+$/'],
            'schema_only_tables.*' => ['regex:/^[A-Za-z0-9_$.]+$/'],
            'mail_to.*' => ['email'],
            'password' => ['nullable', 'string', 'min:8', 'max:200'],
            'retention.keep_all_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'retention.keep_daily_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'retention.keep_weekly_weeks' => ['required', 'integer', 'min:0', 'max:520'],
            'retention.keep_monthly_months' => ['required', 'integer', 'min:0', 'max:240'],
            'retention.max_megabytes' => ['required', 'integer', 'min:0', 'max:100000000'],
            's3.bucket' => ['nullable', 'string', 'max:255'],
            's3.endpoint' => ['nullable', 'url', 'max:255'],
        ], [
            'times.*.regex' => 'Format jam harus HH:MM, mis. 02:00, 13:30.',
            'path.regex' => 'Folder hanya boleh huruf, angka, garis bawah, titik, strip, dan garis miring.',
            'path.not_regex' => 'Folder tidak boleh berisi "..".',
            'disks.*.not_in' => 'Disk "public" bisa diakses lewat internet, jangan dipakai untuk backup.',
            'disks.required' => 'Pilih minimal satu tujuan simpan.',
            'connections.required' => 'Pilih minimal satu database.',
            'exclude_tables.*.regex' => 'Nama tabel tidak valid.',
            'schema_only_tables.*.regex' => 'Nama tabel tidak valid.',
            'mail_to.*.email' => 'Alamat email tidak valid.',
            'password.min' => 'Password backup minimal 8 karakter.',
        ]);

        // Disk harus ada setelah pengaturan S3/Drive baru diterapkan.
        $validator->after(function ($validator) use ($input) {
            $known = $this->availableDisks($input);
            foreach ($input['disks'] as $disk) {
                if (! isset($known[$disk])) {
                    $validator->errors()->add('disks', "Disk {$disk} belum dikonfigurasi.");
                } elseif ($known[$disk]['problem']) {
                    $validator->errors()->add('disks', "{$known[$disk]['label']} ({$disk}). {$known[$disk]['problem']}");
                }
            }
        });

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->except(['password', 's3.secret', 'gdrive.client_secret', 'gdrive.refresh_token']));
        }

        $this->settings->set('connections', array_values($input['connections']));
        $this->settings->set('disks', array_values($input['disks']));
        $this->settings->set('path', $input['path']);
        $this->settings->set('times', $input['times']);
        $this->settings->set('exclude_tables', $input['exclude_tables']);
        $this->settings->set('schema_only_tables', $input['schema_only_tables']);
        $this->settings->set('mail_to', $input['mail_to']);
        $this->settings->set('notify_success', $request->boolean('notify_success'));
        $this->settings->set('retention', array_map('intval', $input['retention']));

        if ($request->boolean('remove_password')) {
            $this->settings->set('password', null);
        } elseif ($input['password'] !== '') {
            $this->settings->set('password', $input['password']);
        }

        foreach (['s3', 'gdrive'] as $key) {
            $value = $this->credentialsAfterSave($key, $input[$key], $request->boolean('s3.use_path_style_endpoint'));
            $value === null ? $this->settings->forget($key) : $this->settings->set($key, $value);
        }

        $this->settings->apply();

        return redirect()->route('manggdb-backup.settings')->with('success', 'Pengaturan disimpan.');
    }

    public function testDisks(): RedirectResponse
    {
        $results = [];
        $base = trim((string) config('manggdb-backup.path'), '/');

        foreach ((array) config('manggdb-backup.disks', []) as $disk) {
            try {
                // Strict: alasan gagal (kredensial salah, token dicabut) ikut ditampilkan.
                $storage = Disks::strict($disk);
                $path = $base.'/.manggdb-backup-check';
                $storage->put($path, 'ok');
                if ($storage->get($path) !== 'ok') {
                    throw new \RuntimeException('isi file uji tidak sama setelah dibaca lagi');
                }
                $storage->delete($path);
                $results[] = ['disk' => $disk, 'ok' => true, 'message' => "bisa ditulis ke {$base}"];
            } catch (Throwable $e) {
                $results[] = ['disk' => $disk, 'ok' => false, 'message' => mb_strimwidth($e->getMessage(), 0, 300, '...')];
            }
        }

        return redirect()->route('manggdb-backup.settings')->with('diskResults', $results);
    }

    /**
     * Kredensial S3/Drive yang akan tersimpan dari isian form, atau null bila dihapus.
     * Kolom rahasia yang dikosongkan berarti "tetap pakai yang lama", kecuali semua kolom
     * dikosongkan: itu berarti pengaturan S3/Drive dihapus, termasuk rahasianya.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    private function credentialsAfterSave(string $key, array $input, bool $pathStyle = false): ?array
    {
        [$plain, $secret, $value] = $key === 's3'
            ? [['key', 'region', 'bucket', 'endpoint'], ['secret'], ['use_path_style_endpoint' => $pathStyle]]
            : [['client_id', 'folder_id'], ['client_secret', 'refresh_token'], []];

        $current = (array) $this->settings->get($key, []);
        $typed = false;

        foreach ($plain as $field) {
            $value[$field] = trim((string) ($input[$field] ?? '')) ?: null;
            $typed = $typed || $value[$field] !== null;
        }
        foreach ($secret as $field) {
            $new = trim((string) ($input[$field] ?? ''));
            $typed = $typed || $new !== '';
            $value[$field] = $new !== '' ? $new : ($current[$field] ?? null);
        }

        return $typed ? $value : null;
    }

    /**
     * Tujuan yang bisa dipilih: semua disk aplikasi kecuali "public", plus S3/Drive dari panel.
     * Keduanya selalu tampil, supaya bisa dicentang dan diisi dalam sekali simpan.
     *
     * @param  array<string, mixed>|null  $pending  input yang belum disimpan
     * @return array<string, array{label: string, detail: string, problem: ?string}>
     */
    private function availableDisks(?array $pending = null): array
    {
        $configs = array_filter((array) config('filesystems.disks', []), fn ($disk, $name) => $name !== 'public' && is_array($disk), ARRAY_FILTER_USE_BOTH);

        // Disk dari panel dinilai dari isian yang akan disimpan, bukan dari config request ini
        // (yang masih memuat pengaturan lama).
        unset($configs[Settings::S3_DISK], $configs[Settings::GDRIVE_DISK]);
        [$s3, $gdrive] = $pending === null
            ? [(array) $this->settings->get('s3', []), (array) $this->settings->get('gdrive', [])]
            : [(array) $this->credentialsAfterSave('s3', (array) ($pending['s3'] ?? [])), (array) $this->credentialsAfterSave('gdrive', (array) ($pending['gdrive'] ?? []))];

        $disks = [];
        foreach ($configs as $name => $config) {
            $disks[$name] = Disks::describe((string) $name, $config);
        }
        $disks[Settings::S3_DISK] = Disks::describe(Settings::S3_DISK, ['driver' => 's3'] + $s3);
        $disks[Settings::GDRIVE_DISK] = [
            'label' => 'Google Drive dari panel ini',
            'detail' => '',
            'problem' => empty($gdrive['refresh_token']) ? 'Belum diatur: isi bagian Google Drive pada Pengaturan.' : null,
        ];

        return $disks;
    }

    /**
     * Koneksi yang bisa dipilih, dengan server yang sebenarnya.
     *
     * @return array<string, array{detail: string, reachable: bool}>
     */
    private function availableConnections(): array
    {
        $connections = [];
        $seen = [];

        foreach ($this->connectionNames() as $name) {
            try {
                $db = DatabaseConfig::fromConnection($name);
            } catch (Throwable $e) {
                $connections[$name] = ['detail' => $e->getMessage(), 'reachable' => false];

                continue;
            }

            $server = DatabaseServer::detect($name);
            if (! $server) {
                $connections[$name] = ['detail' => "{$db->database}, tidak bisa dihubungi", 'reachable' => false];

                continue;
            }

            // Laravel membawa koneksi mysql dan mariadb yang sama-sama membaca DB_* di .env.
            $key = implode('|', [$server->product, $db->host, $db->port, $db->socket, $db->database]);
            $connections[$name] = [
                'detail' => "{$server->label()}, database {$db->database}".(isset($seen[$key]) ? ". Sama dengan {$seen[$key]}, cukup centang salah satu" : ''),
                'reachable' => true,
            ];
            $seen[$key] ??= $name;
        }

        return $connections;
    }

    /** @return list<string> */
    private function connectionNames(): array
    {
        return array_keys(array_filter(
            (array) config('database.connections', []),
            fn ($connection) => in_array($connection['driver'] ?? '', ['mysql', 'mariadb', 'pgsql'], true),
        ));
    }
}
