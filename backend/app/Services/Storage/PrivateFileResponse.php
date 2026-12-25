<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PrivateFileResponse
{
    public function make(string $diskName, string $path, ?string $name, ?string $mimeType, bool $inline = false): StreamedResponse
    {
        try {
            $disk = Storage::disk($diskName);
            $exists = $disk->exists($path);
            $size = $exists ? $disk->size($path) : null;
            $stream = $exists ? $disk->readStream($path) : null;
        } catch (Throwable $error) {
            report($error);
            abort(503, 'Private storage is temporarily unavailable.');
        }

        abort_unless($exists, 404, 'Document file was not found.');
        abort_unless(is_resource($stream), 503, 'Private storage could not read the file.');

        $name = trim(preg_replace('/[\x00-\x1f\x7f]/', '', str_replace(['/', '\\'], '_', $name ?? ''))) ?: basename($path);
        $fallback = str_replace('%', '', Str::ascii($name)) ?: 'download';

        return new StreamedResponse(static function () use ($stream): void {
            try {
                if (fpassthru($stream) === false) {
                    report(new RuntimeException('Private storage stream stopped before completing.'));
                }
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mimeType ?: 'application/octet-stream',
            'Content-Length' => $size,
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, $fallback),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
