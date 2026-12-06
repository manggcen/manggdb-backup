<?php

namespace Manggcen\ManggdbBackup\Support;

use Illuminate\Support\Facades\Hash;

/** Status dan kredensial panel web. Password panel dan PIN unduh disimpan sebagai hash. */
class Panel
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function installed(): bool
    {
        return (bool) $this->settings->get('panel_password');
    }

    public function hasPin(): bool
    {
        return (string) $this->settings->get('download_pin') !== '';
    }

    /** Panel bisa dibuka: diizinkan config, dinyalakan, dan password sudah dibuat. */
    public function enabled(): bool
    {
        return (bool) config('manggdb-backup.panel.enabled')
            && $this->installed()
            && (bool) $this->settings->get('panel_enabled', false);
    }

    public function setEnabled(bool $enabled): void
    {
        $this->settings->set('panel_enabled', $enabled);
    }

    public function setPassword(string $password): void
    {
        $this->settings->set('panel_password', Hash::make($password));
    }

    public function setPin(string $pin): void
    {
        $this->settings->set('download_pin', Hash::make($pin));
    }

    public function checkPassword(string $password): bool
    {
        $hash = (string) $this->settings->get('panel_password');

        return $hash !== '' && Hash::check($password, $hash);
    }

    public function checkPin(string $pin): bool
    {
        $hash = (string) $this->settings->get('download_pin');

        return $hash !== '' && Hash::check($pin, $hash);
    }

    /** Berubah setiap password diganti, supaya sesi login lama ikut tidak berlaku. */
    public function passwordFingerprint(): string
    {
        return substr(hash('sha256', (string) $this->settings->get('panel_password')), 0, 20);
    }

    public static function validPassword(string $password): bool
    {
        return mb_strlen($password) >= 10;
    }

    public static function validPin(string $pin): bool
    {
        return (bool) preg_match('/^\d{6,8}$/', $pin);
    }

    /** CSS panel disisipkan langsung ke halaman: tidak perlu publish aset. */
    public static function css(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/resources/css/panel.css');
    }

    public function url(): string
    {
        return url(trim((string) config('manggdb-backup.panel.path'), '/'));
    }
}
