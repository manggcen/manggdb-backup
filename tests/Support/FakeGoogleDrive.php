<?php

namespace Manggcen\ManggdbBackup\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Google Drive tiruan di memori untuk Http::fake(). */
class FakeGoogleDrive
{
    /** @var array<string, array{id: string, name: string, parent: string, mimeType: string, content: string}> */
    public array $files = [];

    /** @var array<string, array{name: string, parent: string|null, id: string|null, content: string}> */
    private array $sessions = [];

    private int $sequence = 0;

    public int $tokenRequests = 0;

    public bool $rejectToken = false;

    public static function install(): self
    {
        $drive = new self();
        Http::fake(fn (Request $request) => $drive->handle($request));

        return $drive;
    }

    public function handle(Request $request): PromiseInterface
    {
        $url = $request->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $method = $request->method();

        if (str_contains($url, 'oauth2.googleapis.com/token')) {
            $this->tokenRequests++;

            return $this->rejectToken
                ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)
                : Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]);
        }

        if (($request->header('Authorization')[0] ?? '') !== 'Bearer fake-token') {
            return Http::response(['error' => ['message' => 'unauthorized']], 401);
        }

        if (str_starts_with($url, 'https://upload.fake/session/')) {
            return $this->uploadChunk(basename($path), $request);
        }

        if ($path === '/upload/drive/v3/files' && $method === 'POST') {
            $data = $request->data();

            return $this->startSession($data['name'], $data['parents'][0], null);
        }

        if (preg_match('#^/upload/drive/v3/files/(.+)$#', $path, $m) && $method === 'PATCH') {
            $file = $this->files[$m[1]];

            return $this->startSession($file['name'], $file['parent'], $file['id']);
        }

        if ($path === '/drive/v3/files' && $method === 'GET') {
            return Http::response(['files' => $this->search((string) $query['q'], (int) ($query['pageSize'] ?? 1000))]);
        }

        if ($path === '/drive/v3/files' && $method === 'POST') {
            $data = $request->data();
            $id = $this->store($data['name'], $data['parents'][0], $data['mimeType'], '');

            return Http::response(['id' => $id]);
        }

        if (preg_match('#^/drive/v3/files/(.+)$#', $path, $m)) {
            $file = $this->files[$m[1]] ?? null;
            if (! $file) {
                return Http::response(['error' => ['message' => 'File not found']], 404);
            }

            if ($method === 'DELETE') {
                $this->deleteTree($file['id']);

                return Http::response('', 204);
            }

            if (($query['alt'] ?? null) === 'media') {
                return Http::response($file['content']);
            }

            return Http::response($this->describe($file));
        }

        return Http::response(['error' => ['message' => "tidak ditangani: {$method} {$url}"]], 500);
    }

    public function pathOf(string $id): string
    {
        $parts = [];
        while (isset($this->files[$id])) {
            array_unshift($parts, $this->files[$id]['name']);
            $id = $this->files[$id]['parent'];
        }

        return implode('/', $parts);
    }

    private function startSession(string $name, string $parent, ?string $existingId): PromiseInterface
    {
        $session = 's'.(++$this->sequence);
        $this->sessions[$session] = ['name' => $name, 'parent' => $parent, 'id' => $existingId, 'content' => ''];

        return Http::response('', 200, ['Location' => "https://upload.fake/session/{$session}"]);
    }

    private function uploadChunk(string $session, Request $request): PromiseInterface
    {
        $range = $request->header('Content-Range')[0] ?? '';
        $this->sessions[$session]['content'] .= $request->body();

        preg_match('#bytes (?:(\d+)-(\d+)|\*)/(\d+)#', $range, $m);
        $total = (int) $m[3];

        if (strlen($this->sessions[$session]['content']) < $total) {
            return Http::response('', 308);
        }

        $s = $this->sessions[$session];
        if ($s['id']) {
            $this->files[$s['id']]['content'] = $s['content'];
            $id = $s['id'];
        } else {
            $id = $this->store($s['name'], $s['parent'], 'application/octet-stream', $s['content']);
        }

        return Http::response(['id' => $id]);
    }

    private function store(string $name, string $parent, string $mime, string $content): string
    {
        $id = 'f'.(++$this->sequence);
        $this->files[$id] = ['id' => $id, 'name' => $name, 'parent' => $parent, 'mimeType' => $mime, 'content' => $content];

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function search(string $q, int $limit): array
    {
        preg_match("#'((?:\\\\.|[^'])*)' in parents#", $q, $parent);
        preg_match("#name = '((?:\\\\.|[^'])*)'#", $q, $name);
        preg_match("#mimeType (=|!=) '([^']*)'#", $q, $mime);

        $parentId = stripcslashes($parent[1]);
        $results = [];
        foreach ($this->files as $file) {
            if ($file['parent'] !== $parentId) {
                continue;
            }
            if ($name && $file['name'] !== str_replace(["\\'", '\\\\'], ["'", '\\'], $name[1])) {
                continue;
            }
            if ($mime && (($file['mimeType'] === $mime[2]) !== ($mime[1] === '='))) {
                continue;
            }
            $results[] = $this->describe($file);
        }

        return array_slice($results, 0, $limit);
    }

    /** @return array<string, mixed> */
    private function describe(array $file): array
    {
        return [
            'id' => $file['id'],
            'name' => $file['name'],
            'mimeType' => $file['mimeType'],
            'size' => (string) strlen($file['content']),
            'modifiedTime' => '2026-12-05T01:00:00.000Z',
        ];
    }

    private function deleteTree(string $id): void
    {
        foreach ($this->files as $child) {
            if ($child['parent'] === $id) {
                $this->deleteTree($child['id']);
            }
        }
        unset($this->files[$id]);
    }
}
