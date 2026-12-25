<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Document;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class DocumentBoundaryStoryTest extends StoryTestCase
{
    #[DataProvider('sizes')]
    public function test_upload_size_boundary_is_enforced_without_orphan_rows(int $kilobytes, int $status): void
    {
        Storage::fake('local');
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->create('fixture.pdf', $kilobytes, 'application/pdf')])->assertStatus($status);
        $this->assertDatabaseCount('documents', $status === 201 ? 1 : 0);
        if ($status !== 201) {
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    public static function sizes(): array
    {
        return ['DOC-005 below limit' => [10239, 201], 'DOC-005 at limit' => [10240, 201], 'DOC-005 over limit' => [10241, 422]];
    }

    public function test_forbidden_extension_is_rejected_and_original_file_bytes_are_private(): void
    {
        Storage::fake('local');
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->create('executable.exe', 10, 'application/x-msdownload')])->assertUnprocessable();
        $this->assertDatabaseCount('documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_foreign_preview_download_and_delete_preserve_file_and_metadata(): void
    {
        Storage::fake('local');
        $other = Company::create(['name' => 'Foreign']);
        $document = Document::create(['company_id' => $other->id, 'employee_id' => $this->employee->id,
            'document_type' => 'passport', 'disk' => 'local', 'path' => 'foreign/private.png', 'original_file_name' => 'private.png',
            'mime_type' => 'image/png', 'title' => 'Foreign private document', 'size_bytes' => 6, 'status' => 'active', 'uploaded_by' => $this->actor->id]);
        Storage::disk('local')->put($document->path, 'secret');
        $this->getJson('/api/documents/'.$document->id.'/preview')->assertForbidden();
        $this->getJson('/api/documents/'.$document->id.'/download')->assertForbidden();
        $this->deleteJson('/api/documents/'.$document->id)->assertForbidden();
        Storage::disk('local')->assertExists($document->path);
        $this->assertFalse($document->fresh()->trashed());
    }

    public function test_duplicate_filenames_never_overwrite_prior_private_upload(): void
    {
        Storage::fake('local');
        foreach (['first synthetic bytes', 'second synthetic bytes'] as $bytes) {
            $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
                'document_type' => 'contract', 'file' => UploadedFile::fake()->createWithContent('same.pdf', "%PDF-1.4\n".$bytes)])->assertCreated();
        }
        $docs = Document::orderBy('id')->get();
        $this->assertCount(2, $docs);
        $this->assertNotSame($docs[0]->path, $docs[1]->path);
        foreach ($docs as $doc) {
            Storage::disk('local')->assertExists($doc->path);
        }
    }

    public function test_client_filename_traversal_cannot_escape_private_company_directory(): void
    {
        Storage::fake('local');
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->create('../../escape.pdf', 10, 'application/pdf')])->assertCreated();
        $document = Document::firstOrFail();
        $this->assertStringStartsWith('employee-documents/'.$this->company->id.'/'.$this->employee->id.'/', $document->path);
        $this->assertStringNotContainsString('..', $document->path);
        Storage::disk('local')->assertExists($document->path);
    }

    public function test_storage_exception_does_not_leave_successful_document_or_audit(): void
    {
        config(['filesystems.default' => 'local']);
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andThrow(new \RuntimeException('Injected storage failure'));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->create('fixture.pdf', 10, 'application/pdf')])->assertStatus(500);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'document.uploaded']);
    }

    public function test_false_storage_upload_result_never_creates_document_or_audit(): void
    {
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        $disk->shouldReceive('delete')->zeroOrMoreTimes()->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->create('fixture.pdf', 10, 'application/pdf')])->assertStatus(503);

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'document.uploaded']);
    }

    #[DataProvider('filenames')]
    public function test_download_and_inline_preview_use_framework_filenames(string $filename): void
    {
        Storage::fake('local');
        $id = $this->withHeader('Accept', 'application/json')->post('/api/documents', ['employee_id' => $this->employee->id,
            'document_type' => 'contract', 'file' => UploadedFile::fake()->image($filename)])->assertCreated()->json('data.document.id');

        foreach (['download' => 'attachment', 'preview' => 'inline'] as $action => $disposition) {
            $response = $this->get('/api/documents/'.$id.'/'.$action)->assertOk();
            $header = $response->headers->get('content-disposition');
            $this->assertStringStartsWith($disposition.';', $header);
            $this->assertStringContainsString(preg_match('/^[[:ascii:]]+$/u', $filename) ? $filename : "filename*=utf-8''".rawurlencode($filename), $header);
        }
    }

    public static function filenames(): array
    {
        return [['proof.png'], ['scan copy.png'], ['résumé.png'], ['إثبات راتب.png']];
    }
}
