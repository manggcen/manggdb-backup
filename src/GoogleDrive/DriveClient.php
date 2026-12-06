<?php

namespace Manggcen\ManggdbBackup\GoogleDrive;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Manggcen\ManggdbBackup\Exceptions\BackupException;

/**
 * Klien kecil Google Drive API v3 (OAuth refresh token), tanpa google/apiclient yang besar.
 */
class DriveClient
{
    public const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private const API = 'https://www.googleapis.com/drive/v3';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3';

    /** Kelipatan 256 KiB sesuai aturan upload resumable Google. */
    private const CHUNK_BYTES = 8 * 1024 * 1024;

    private ?string $accessToken = null;

    private int $expiresAt = 0;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $refreshToken,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function findChild(string $parentId, string $name, ?bool $folder = null): ?array
    {
        $query = sprintf("name = '%s' and '%s' in parents and trashed = false", $this->escape($name), $this->escape($parentId));
        if ($folder !== null) {
            $query .= ' and mimeType '.($folder ? '=' : '!=')." '".self::FOLDER_MIME."'";
        }

        return $this->search($query, 1)[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function children(string $parentId): array
    {
        return $this->search(sprintf("'%s' in parents and trashed = false", $this->escape($parentId)));
    }

    /** @return list<array<string, mixed>> */
    private function search(string $query, int $limit = 0): array
    {
        $files = [];
        $pageToken = null;

        do {
            $response = $this->request()->get(self::API.'/files', array_filter([
                'q' => $query,
                'fields' => 'nextPageToken,files(id,name,mimeType,size,modifiedTime)',
                'pageSize' => $limit ?: 1000,
                'pageToken' => $pageToken,
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
                'orderBy' => 'name',
            ]));
            $this->ensureOk($response, 'membaca daftar file');

            array_push($files, ...($response->json('files') ?? []));
            $pageToken = $response->json('nextPageToken');
        } while ($pageToken && ($limit === 0 || count($files) < $limit));

        return $files;
    }

    /** @return array<string, mixed> */
    public function metadata(string $fileId): array
    {
        $response = $this->request()->get(self::API.'/files/'.rawurlencode($fileId), [
            'fields' => 'id,name,mimeType,size,modifiedTime',
            'supportsAllDrives' => 'true',
        ]);
        $this->ensureOk($response, 'membaca info file');

        return $response->json();
    }

    public function createFolder(string $parentId, string $name): string
    {
        $response = $this->request()
            ->withQueryParameters(['supportsAllDrives' => 'true'])
            ->post(self::API.'/files', ['name' => $name, 'mimeType' => self::FOLDER_MIME, 'parents' => [$parentId]]);
        $this->ensureOk($response, "membuat folder {$name}");

        return (string) $response->json('id');
    }

    /**
     * Upload resumable bertahap, aman untuk file besar.
     *
     * @param  resource  $stream
     */
    public function upload(string $parentId, string $name, $stream, ?string $existingId = null): string
    {
        $size = $this->streamSize($stream);

        $start = $existingId
            ? $this->request()->withQueryParameters(['uploadType' => 'resumable', 'supportsAllDrives' => 'true'])
                ->withHeaders(['X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => (string) $size])
                ->patch(self::UPLOAD.'/files/'.rawurlencode($existingId), (object) [])
            : $this->request()->withQueryParameters(['uploadType' => 'resumable', 'supportsAllDrives' => 'true'])
                ->withHeaders(['X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => (string) $size])
                ->post(self::UPLOAD.'/files', ['name' => $name, 'parents' => [$parentId]]);
        $this->ensureOk($start, "memulai upload {$name}");

        $session = $start->header('Location');
        if (! $session) {
            throw new BackupException('Google Drive tidak memberi alamat upload.');
        }

        if ($size === 0) {
            $response = $this->request()->withHeaders(['Content-Range' => 'bytes */0'])->withBody('', 'application/octet-stream')->put($session);
            $this->ensureOk($response, "upload {$name}");

            return (string) $response->json('id');
        }

        $offset = 0;
        while ($offset < $size) {
            $chunk = (string) fread($stream, self::CHUNK_BYTES);
            if ($chunk === '') {
                throw new BackupException('File berhenti terbaca sebelum upload selesai.');
            }

            $end = $offset + strlen($chunk) - 1;
            $response = $this->request()
                ->withHeaders(['Content-Range' => "bytes {$offset}-{$end}/{$size}"])
                ->withBody($chunk, 'application/octet-stream')
                ->put($session);

            if ($response->status() === 308) {
                $offset = $end + 1;

                continue;
            }

            $this->ensureOk($response, "upload {$name}");

            return (string) $response->json('id');
        }

        throw new BackupException("Upload {$name} tidak diselesaikan Google Drive.");
    }

    /** @return resource */
    public function download(string $fileId)
    {
        $sink = fopen('php://temp/maxmemory:'.(8 * 1024 * 1024), 'w+b');
        $response = $this->request()
            ->withOptions(['sink' => $sink])
            ->get(self::API.'/files/'.rawurlencode($fileId), ['alt' => 'media', 'supportsAllDrives' => 'true']);
        $this->ensureOk($response, 'mengunduh file');

        rewind($sink);

        return $sink;
    }

    public function delete(string $fileId): void
    {
        $response = $this->request()->delete(self::API.'/files/'.rawurlencode($fileId).'?supportsAllDrives=true');
        if ($response->status() !== 404) {
            $this->ensureOk($response, 'menghapus file');
        }
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(300)->retry(3, 1000, throw: false);
    }

    private function accessToken(): string
    {
        if ($this->accessToken && time() < $this->expiresAt - 60) {
            return $this->accessToken;
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $this->refreshToken,
        ]);

        if (! $response->successful() || ! $response->json('access_token')) {
            $code = (string) $response->json('error');
            $error = match ($code) {
                // Google hanya menulis "Bad Request" untuk token yang dicabut/kedaluwarsa.
                'invalid_grant' => 'akses dicabut atau kedaluwarsa (invalid_grant). Aplikasi OAuth yang masih berstatus Testing kedaluwarsa setelah 7 hari',
                'invalid_client', 'unauthorized_client' => 'Client ID atau Client secret salah ('.$code.')',
                default => $response->json('error_description') ?? ($code ?: mb_substr($response->body(), 0, 200)),
            };
            throw new BackupException('Login Google Drive gagal: '.$error.'. Jalankan ulang manggdb-backup:gdrive-auth.');
        }

        $this->accessToken = (string) $response->json('access_token');
        $this->expiresAt = time() + (int) $response->json('expires_in', 3600);

        return $this->accessToken;
    }

    private function ensureOk(Response $response, string $action): void
    {
        if ($response->successful()) {
            return;
        }

        $message = $response->json('error.message') ?? mb_substr($response->body(), 0, 300);
        throw new BackupException("Google Drive gagal {$action} (HTTP {$response->status()}): {$message}");
    }

    /** @param resource $stream */
    private function streamSize($stream): int
    {
        $stat = fstat($stream);
        $position = ftell($stream) ?: 0;

        if (is_array($stat) && isset($stat['size']) && stream_get_meta_data($stream)['seekable']) {
            return (int) $stat['size'] - $position;
        }

        throw new BackupException('Upload Google Drive butuh stream yang ukurannya diketahui.');
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}
