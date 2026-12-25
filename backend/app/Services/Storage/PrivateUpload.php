<?php

namespace App\Services\Storage;

use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PrivateUpload
{
    private const DOCUMENT_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const PROOF_EXTENSIONS = [
        ...self::DOCUMENT_EXTENSIONS,
        'text/csv' => 'csv',
        'text/plain' => 'csv',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    public function __construct(private readonly PrivateStorageCleanup $cleanup) {}

    public function store(UploadedFile $file, string $directory, Connection $connection, int $companyId, bool $proof = false): array
    {
        $mime = $file->getMimeType();
        $extension = ($proof ? self::PROOF_EXTENSIONS : self::DOCUMENT_EXTENSIONS)[$mime] ?? null;
        $clientExtension = strtolower($file->getClientOriginalExtension());
        $clientExtension = $clientExtension === 'jpeg' ? 'jpg' : $clientExtension;
        if ($extension === null || $clientExtension !== $extension) {
            throw ValidationException::withMessages(['file' => ['Choose a supported file with an extension matching its contents.']]);
        }

        $disk = config('filesystems.default', 'local');
        abort_if($disk === 'public' || config('filesystems.disks.'.$disk.'.visibility') === 'public', 503, 'Private storage is unavailable.');
        $filename = Str::uuid().'.'.$extension;
        $path = $directory.'/'.$filename;

        try {
            $stored = $file->storeAs($directory, $filename, ['disk' => $disk, 'visibility' => 'private']);
            abort_unless($stored === $path, 503, 'Private storage could not save the file.');
        } catch (Throwable $error) {
            $this->cleanup->discardUpload($connection, $companyId, $disk, $path);
            throw $error;
        }

        return ['disk' => $disk, 'path' => $path, 'mime_type' => $mime];
    }
}
