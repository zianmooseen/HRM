<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\StorageCleanupTask;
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

    public function test_failed_delete_is_retried_after_the_document_is_inaccessible(): void
    {
        $document = $this->existingDocument();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('delete')->with($document->path)->twice()->andReturn(false, true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->deleteJson('/api/documents/'.$document->id)->assertOk();
        $this->getJson('/api/documents/'.$document->id.'/download')->assertNotFound();
        $this->deleteJson('/api/documents/'.$document->id)->assertNotFound();
        $this->assertDatabaseCount('storage_cleanup_tasks', 1);
        $this->assertDatabaseHas('storage_cleanup_tasks', ['status' => 'pending', 'attempts' => 1]);
        $this->assertSame(1, AuditLog::where('action', 'document.deleted')->count());

        $this->travel(2)->minutes();
        $this->artisan('storage:cleanup-private')->assertSuccessful();
        $this->artisan('storage:cleanup-private')->assertSuccessful();
        $this->assertDatabaseHas('storage_cleanup_tasks', ['status' => 'completed', 'attempts' => 2, 'last_error_type' => null]);
        $this->assertNotNull(StorageCleanupTask::firstOrFail()->completed_at);
    }

    public function test_storage_cleanup_has_a_terminal_status_after_five_failures(): void
    {
        $document = $this->existingDocument();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('delete')->with($document->path)->times(5)->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->deleteJson('/api/documents/'.$document->id)->assertOk();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->travel(32)->minutes();
            $this->artisan('storage:cleanup-private')->assertSuccessful();
        }

        $this->assertDatabaseHas('storage_cleanup_tasks', ['status' => 'failed', 'attempts' => 5, 'completed_at' => null]);
    }

    public function test_failed_deletion_audit_rolls_back_metadata_and_storage_task(): void
    {
        $document = $this->existingDocument();
        Storage::fake('local')->put($document->path, 'synthetic PDF');
        $event = 'eloquent.creating: '.AuditLog::class;
        AuditLog::getEventDispatcher()->listen($event, function (AuditLog $log): void {
            if ($log->action === 'document.deleted') {
                throw new \RuntimeException('Injected audit failure.');
            }
        });
        try {
            $this->deleteJson('/api/documents/'.$document->id)->assertStatus(500);
        } finally {
            AuditLog::getEventDispatcher()->forget($event);
        }

        $this->assertSame('active', $document->fresh()->status);
        $this->assertDatabaseCount('storage_cleanup_tasks', 0);
        Storage::disk('local')->assertExists($document->path);
    }

    public function test_read_failure_returns_an_api_error_before_sending_file_headers(): void
    {
        $document = $this->existingDocument();
        $disk = \Mockery::mock(FilesystemAdapter::class)->makePartial();
        $disk->shouldReceive('exists')->with($document->path)->once()->andReturn(true);
        $disk->shouldReceive('mimeType')->with($document->path)->zeroOrMoreTimes()->andReturn('application/pdf');
        $disk->shouldReceive('size')->with($document->path)->zeroOrMoreTimes()->andReturn(6);
        $disk->shouldReceive('readStream')->with($document->path)->zeroOrMoreTimes()->andReturn(null);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->getJson('/api/documents/'.$document->id.'/download')->assertStatus(503)->assertJsonPath('success', false);
    }

    public function test_private_download_streams_original_bytes(): void
    {
        $document = $this->existingDocument();
        Storage::fake('local')->put($document->path, 'synthetic PDF bytes');

        $this->get('/api/documents/'.$document->id.'/download')->assertOk()->assertStreamedContent('synthetic PDF bytes');
    }

    private function existingDocument(): Document
    {
        return Document::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'document_type' => 'contract', 'disk' => 'local', 'path' => 'private/document.pdf', 'original_file_name' => 'document.pdf',
            'mime_type' => 'application/pdf', 'title' => 'Synthetic contract', 'size_bytes' => 6, 'status' => 'active', 'uploaded_by' => $this->actor->id]);
    }
}
