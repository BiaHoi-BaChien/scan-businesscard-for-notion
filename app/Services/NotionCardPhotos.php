<?php

namespace App\Services;

use DomainException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class NotionCardPhotos
{
    public function upload(PendingRequest $notion, string $side, array $photo): ?array
    {
        $mime = $photo['mime'];
        $filename = $side.($mime === 'image/jpeg' ? '.jpg' : '.png');

        try {
            $upload = (clone $notion)->post('file_uploads', [
                'mode' => 'single_part',
                'filename' => $filename,
                'content_type' => $mime,
            ]);
            $id = $upload->json('id');
            if (! $upload->successful() || ! is_string($id) || $id === '') {
                return null;
            }

            $sent = (clone $notion)
                ->attach('file', $photo['contents'], $filename, ['Content-Type' => $mime])
                ->post('file_uploads/'.rawurlencode($id).'/send');
            if (! $sent->successful() || $sent->json('status') !== 'uploaded') {
                return null;
            }
        } catch (ConnectionException) {
            return null;
        }

        return ['type' => 'file_upload', 'file_upload' => ['id' => $id], 'name' => $filename];
    }

    public function verified(Response $page, string $property, array $expected, array $photos): bool
    {
        $attached = $this->verifiedAttachments($page, $property, $expected, $photos);

        return $attached !== null && count($attached) === count($expected);
    }

    /** Return the verified subset, or null if any attachment cannot be identified safely. */
    private function verifiedAttachments(Response $page, string $property, array $expected, array $photos): ?array
    {
        $files = $page->json('properties')[$property]['files'] ?? null;
        if (! $page->successful() || ! is_array($files) || ! array_is_list($files)
            || $page->json('in_trash') || $page->json('archived') || ! $expected
            || count($expected) !== count($photos) || count($files) > count($expected)) {
            return null;
        }

        // The upload list and originals share the same side order. Notion may reorder the results.
        $photos = array_values($photos);
        $names = array_column($expected, 'name');
        $attached = [];
        foreach ($files as $file) {
            $name = $file['name'] ?? null;
            $index = array_search($name, $names, true);
            if ($index === false || isset($attached[$name])) {
                return null;
            }

            $matches = match ($file['type'] ?? null) {
                'file_upload' => ($file['file_upload']['id'] ?? null) === $expected[$index]['file_upload']['id'],
                'file' => $this->matchesOriginal($file['file']['url'] ?? null, $photos[$index]['contents']),
                default => false,
            };
            if (! $matches) {
                return null;
            }
            $attached[$name] = true;
        }

        return $attached;
    }

    private function matchesOriginal(mixed $url, string $original): bool
    {
        // Hosted files have rotating signed URLs. Never send the integration token to storage.
        if (! is_string($url) || ! Str::startsWith($url, [
            'https://prod-files-secure.s3.us-west-2.amazonaws.com/',
            'https://s3.us-west-2.amazonaws.com/prod-files-secure/',
            'https://s3.us-west-2.amazonaws.com/secure.notion-static.com/',
        ])) {
            return false;
        }

        try {
            $download = Http::withoutRedirecting()->timeout(10)
                ->withOptions(['stream' => true, 'read_timeout' => 10, 'decode_content' => false])
                ->get($url);
            if (! $download->ok()) {
                return false;
            }

            // Bound reads to the original size plus one byte to detect a longer replacement.
            $stream = $download->toPsrResponse()->getBody();
            $bytes = Utils::copyToString($stream, strlen($original) + 1);

            return $stream->eof() && hash_equals($original, $bytes);
        } catch (ConnectionException|InvalidArgumentException|RuntimeException) {
            return false;
        } finally {
            if (isset($download)) {
                $download->close();
            }
        }
    }

    /**
     * Notion replaces the entire files property. Reuse the original upload ID for
     * each side already attached, and stop if another file would be overwritten.
     * An empty result means the page already contains every expected photo.
     */
    public function prepareRetry(PendingRequest $notion, array $result, array $photos): array
    {
        $property = $result['photo_property'];
        $path = 'pages/'.rawurlencode($result['page_id']);
        $expected = $result['files'];
        $attached = $this->verifiedAttachments((clone $notion)->get($path), $property, $expected, $photos);
        if ($attached === null) {
            throw new DomainException('Notionの添付を元の写真と照合できなかったため、更新を中止しました。写真欄とアクセス権限を確認してください。');
        }
        if (count($attached) === count($expected)) {
            return [];
        }

        $files = [];
        foreach ($photos as $side => $photo) {
            $previous = $expected[count($files)];
            if (isset($attached[$previous['name']])) {
                $files[] = $previous;

                continue;
            }

            $file = $this->upload($notion, $side, $photo);
            if (! $file) {
                throw new DomainException('写真の再送に失敗しました。しばらく待ってからもう一度お試しください。');
            }
            $files[] = $file;
        }

        // Uploads can take several seconds. Don't replace a list edited in the meantime.
        if ($this->verifiedAttachments((clone $notion)->get($path), $property, $expected, $photos) !== $attached) {
            throw new DomainException('写真の再送中に添付内容が変わったか、再確認できなかったため、更新を中止しました。Notionで写真を確認してください。');
        }

        return $files;
    }
}
