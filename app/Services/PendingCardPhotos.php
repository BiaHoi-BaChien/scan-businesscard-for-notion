<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

class PendingCardPhotos
{
    private const DIRECTORY = 'private/card-photos';

    /** @param array<string, array{mime: string, contents: string}> $photos */
    public function store(string $submissionId, array $photos): bool
    {
        $this->pruneExpired();

        try {
            return Storage::disk('local')->put($this->path($submissionId), Crypt::encrypt($photos), 'private');
        } catch (FilesystemException $exception) {
            report($exception);

            return false;
        }
    }

    /** @return array<string, array{mime: string, contents: string}>|null */
    public function read(string $submissionId): ?array
    {
        $path = $this->path($submissionId);
        try {
            $disk = Storage::disk('local');
            if (! $disk->exists($path)) {
                return null;
            }

            if ($this->expired($path)) {
                $this->delete($path);

                return null;
            }

            $encrypted = $disk->get($path);

            return $encrypted === null ? null : Crypt::decrypt($encrypted);
        } catch (DecryptException|FilesystemException) {
            return null;
        }
    }

    public function discard(?string $submissionId): bool
    {
        return ! $submissionId || $this->delete($this->path($submissionId));
    }

    private function delete(string $path): bool
    {
        try {
            if (Storage::disk('local')->delete($path)) {
                return true;
            }
        } catch (FilesystemException $exception) {
            report($exception);

            return false;
        }

        Log::warning('名刺写真の一時ファイルを削除できませんでした。', ['path' => $path]);

        return false;
    }

    private function pruneExpired(): void
    {
        try {
            $paths = Storage::disk('local')->files(self::DIRECTORY);
        } catch (FilesystemException $exception) {
            report($exception);

            return;
        }

        foreach ($paths as $path) {
            try {
                if (str_ends_with($path, '.enc') && $this->expired($path)) {
                    $this->delete($path);
                }
            } catch (FilesystemException $exception) {
                // A file can disappear between listing and inspection. Continue with the rest.
                report($exception);
            }
        }
    }

    private function path(string $submissionId): string
    {
        return self::DIRECTORY.'/'.hash('sha256', $submissionId).'.enc';
    }

    private function expired(string $path): bool
    {
        return Storage::disk('local')->lastModified($path) <= now()->subMinutes(config('session.lifetime'))->timestamp;
    }
}
