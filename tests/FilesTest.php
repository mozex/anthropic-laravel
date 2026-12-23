<?php

declare(strict_types=1);

use Anthropic\Contracts\TransporterContract;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Exceptions\PermissionDeniedException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Laravel\Casts\AsAnthropicFile;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Files\AnthropicFile;
use Anthropic\Laravel\Resources\Files as LaravelFiles;
use Anthropic\Resources\Files;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\ValueObjects\Transporter\Response as TransporterResponse;
use Anthropic\ValueObjects\Upload;
use Carbon\CarbonInterval;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Prompts\Prompt;
use Tests\TestCase;

uses(TestCase::class);

// The files are the Files reference's examples (`file_011CNha8iCJcU1wXNR6q4V8w`, document.pdf); the bytes are composed.

class FileHolder extends Model
{
    protected $table = 'file_holders';

    protected $guarded = [];

    protected $casts = ['document' => AsAnthropicFile::class, 'chart' => AsAnthropicFile::class.':support'];
}

/**
 * The upload a faked call sent.
 */
function sentUpload(int $call = 0): Upload
{
    $file = Anthropic::sent(Files::class)[$call]->args()[0]['file'] ?? null;

    return $file instanceof Upload ? $file : throw new RuntimeException('No upload was sent.');
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test']);
});

test('an uploaded file goes under the name it was uploaded with, its type left to the API', function () {
    Anthropic::fake([FileResponse::fake()]);

    Anthropic::files()->upload(['file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'), 'expires_in_seconds' => 3600]);

    expect(sentUpload()->filename)->toBe('report.pdf')
        ->and(sentUpload()->contentType)->toBeNull()
        ->and(Anthropic::sent(Files::class)[0]->args()[0]['expires_in_seconds'])->toBe(3600);
});

test('a file on a disk uploads as a stream, never read whole, under its name, its type left to the API unless it\'s given', function (array $arguments, ?string $contentType) {
    Anthropic::fake([FileResponse::fake()]);
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, '%PDF-1.4');
    rewind($stream);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('readStream')->with('contracts/a.pdf')->andReturn($stream);
    // a disk can read notes with code in them as a script
    $disk->shouldNotReceive('get', 'mimeType');
    Storage::set('contracts', $disk);

    Anthropic::files()->uploadFromDisk('contracts', 'contracts/a.pdf', ['expires_in_seconds' => 3600], ...$arguments);

    expect(sentUpload()->filename)->toBe('a.pdf')
        ->and(sentUpload()->contentType)->toBe($contentType)
        ->and(Anthropic::sent(Files::class)[0]->args()[0]['expires_in_seconds'])->toBe(3600)
        ->and((string) sentUpload()->stream)->toBe('%PDF-1.4')
        ->and(fn () => Anthropic::files()->uploadFromDisk('local', 'missing.pdf'))->toThrow(InvalidArgumentException::class, 'The [local] disk has no file at [missing.pdf] to upload.');
})->with(['left to the API' => [[], null], 'given' => [['contentType' => 'text/plain'], 'text/plain']]);

test('a file downloads onto a disk as a stream, and the facade walks the pages', function () {
    Storage::fake('s3');
    Anthropic::fake(['chart bytes', FileListResponse::fake(['next_page' => 'page_2']), FileListResponse::fake()]);

    Anthropic::files()->downloadToDisk('file_011CNha8iCJcU1wXNR6q4V8w', 's3', 'out/chart.png');
    $walked = iterator_to_array(Anthropic::files()->iterate(), false);

    Storage::disk('s3')->assertExists('out/chart.png');
    expect(Storage::disk('s3')->get('out/chart.png'))->toBe('chart bytes')
        ->and($walked)->toHaveCount(2);
});

test('a file_id column reads as an AnthropicFile, set from a response or an ID, serialized as the ID', function () {
    Anthropic::fake([FileResponse::fake(), DeletedFileResponse::fake()]);
    $holder = new FileHolder;
    $holder->document = FileResponse::fake();
    $holder->chart = 'file_011CPMxVD3fHLUhvTqtsQA5w';

    expect($holder->getAttributes())->toBe(['document' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'chart' => 'file_011CPMxVD3fHLUhvTqtsQA5w'])
        ->and($holder->document)->toBeInstanceOf(AnthropicFile::class)
        ->and($holder->document?->block())->toBe(['type' => 'document', 'source' => ['type' => 'file', 'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w']])
        ->and($holder->document?->block('container_upload'))->toBe(['type' => 'container_upload', 'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w'])
        ->and($holder->chart?->connection)->toBe('support')
        ->and($holder->toArray())->toBe(['document' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'chart' => 'file_011CPMxVD3fHLUhvTqtsQA5w'])
        ->and($holder->document?->metadata()->filename)->toBe('document.pdf')
        ->and($holder->document?->delete()->type)->toBe('file_deleted');

    expect($holder->toJson())->toBe('{"document":"file_011CNha8iCJcU1wXNR6q4V8w","chart":"file_011CPMxVD3fHLUhvTqtsQA5w"}');

    $holder->document = null;
    $holder->chart = '';
    expect($holder->document)->toBeNull()
        ->and($holder->chart)->toBeNull();
});

test('anthropic:files:prune deletes files older than the days, lists them on a dry run, and needs the days', function () {
    // composed: an old file and a new one, by their creation times
    $page = FileListResponse::fake(['data' => [
        ['id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'created_at' => '2025-01-01T00:00:00Z'],
        ['id' => 'file_011CPMxVD3fHLUhvTqtsQA5w', 'type' => 'file', 'filename' => 'chart.png', 'mime_type' => 'image/png', 'size_bytes' => 2048, 'created_at' => now()->toIso8601ZuluString(), 'downloadable' => true, 'expires_at' => null],
    ]]);
    Anthropic::fake([$page, $page, DeletedFileResponse::fake()]);

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--dry-run' => true])
        ->expectsOutputToContain('1 file(s) older than 30 days would be deleted.')
        ->assertSuccessful();
    $this->artisan('anthropic:files:prune', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain('1 of 1 file(s) deleted.')
        ->assertSuccessful();
    $this->artisan('anthropic:files:prune')
        ->expectsOutputToContain('--days takes the age')
        ->assertFailed();

    Anthropic::assertSent(Files::class, fn (string $method, mixed $fileId = null): bool => $method === 'delete' && $fileId === 'file_011CNha8iCJcU1wXNR6q4V8w');
    Anthropic::assertNotSent(Files::class, fn (string $method, mixed $fileId = null): bool => $method === 'delete' && $fileId === 'file_011CPMxVD3fHLUhvTqtsQA5w');
});

test('a download reaches a disk with a size and a rewind, though its body has neither', function () {
    $pumped = false;
    $client = Mockery::mock(Files::class);
    // a streamed body: no size, no seeking
    $client->shouldReceive('downloadStream')->with('file_011CNha8iCJcU1wXNR6q4V8w')->andReturn(new PumpStream(function () use (&$pumped): string|false {
        [$bytes, $pumped] = [$pumped ? false : 'chart bytes', true];

        return $bytes;
    }));
    $client->shouldReceive('retrieveMetadata')->with('file_011CNha8iCJcU1wXNR6q4V8w')->andReturn(FileResponse::fake(['size_bytes' => 11]));
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('writeStream')->once()->withArgs(fn (string $path, mixed $stream): bool => $path === 'out/chart.png'
        && is_resource($stream)
        && ftell($stream) === 0
        && (fstat($stream)['size'] ?? null) === 11
        && stream_get_contents($stream, -1, 0) === 'chart bytes')->andReturn(true);
    $disk->shouldNotReceive('put');
    Storage::set('s3', $disk);

    (new LaravelFiles($client))->downloadToDisk('file_011CNha8iCJcU1wXNR6q4V8w', 's3', 'out/chart.png');
});

test('a download that fails halfway writes nothing to the disk', function () {
    $pumped = false;
    $client = Mockery::mock(Files::class);
    // a body that breaks after its first chunk
    $client->shouldReceive('downloadStream')->andReturn(new PumpStream(function () use (&$pumped): string {
        [$first, $pumped] = [! $pumped, true];

        return $first ? 'chart' : throw new RuntimeException('Connection reset.');
    }));
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldNotReceive('writeStream');
    Storage::set('s3', $disk);

    expect(fn () => (new LaravelFiles($client))->downloadToDisk('file_011CNha8iCJcU1wXNR6q4V8w', 's3', 'out/chart.png'))
        ->toThrow(RuntimeException::class, 'Connection reset.');
});

test('a download cut off partway writes nothing to the disk', function (array $headers, string $exception) {
    // what PHP's stream gives when the connection closes early: the bytes so far, then its end
    $body = FnStream::decorate(Utils::streamFor('chart'), ['getSize' => fn (): ?int => null, 'isSeekable' => fn (): bool => false]);
    $transporter = Mockery::mock(TransporterContract::class);
    $transporter->shouldReceive('requestStream')->once()->andReturn(new Response(200, $headers, $body));
    $transporter->shouldReceive('requestObject')->andReturn(TransporterResponse::from(FileResponse::fake(['size_bytes' => 11])->toArray(), []));
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldNotReceive('writeStream');
    Storage::set('s3', $disk);

    expect(fn () => (new LaravelFiles(new Files($transporter)))->downloadToDisk('file_011CNha8iCJcU1wXNR6q4V8w', 's3', 'out/chart.png'))
        ->toThrow($exception, '5 of 11 bytes arrived');
})->with([
    'a body with its length' => [['Content-Length' => '11'], TransporterException::class],
    'a body without one, by the file\'s size' => [[], RuntimeException::class],
]);

test('a file goes under a name the API takes, and an upload PHP refused or a file that\'s gone says so', function () {
    Anthropic::fake([FileResponse::fake(), FileResponse::fake(), FileResponse::fake(), FileResponse::fake(), FileResponse::fake()]);
    $path = tempnam(sys_get_temp_dir(), 'anthropic');
    file_put_contents($path, '%PDF-1.4');
    // composed: names a browser can send, and a Livewire-style upload kept on a cloud disk
    $cloud = new class($path, 'scan.pdf', null, null, true) extends UploadedFile
    {
        public function getRealPath(): string
        {
            return 'livewire-tmp/scan.pdf';
        }

        /**
         * @return resource
         */
        public function readStream()
        {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, 'cloud bytes');
            rewind($stream);

            return $stream;
        }
    };

    Anthropic::files()->upload(['file' => new File($path)]);
    Anthropic::files()->upload(['file' => UploadedFile::fake()->create('Why?: a|b.pdf', 1)]);
    Anthropic::files()->upload(['file' => UploadedFile::fake()->create(str_repeat('a', 300).'.pdf', 1)]);
    Anthropic::files()->upload(['file' => $cloud]);
    Anthropic::files()->upload(['file' => UploadedFile::fake()->create("R\xe9sum\xe9.pdf", 1)]);

    expect(sentUpload()->filename)->toBe(basename($path))
        ->and(sentUpload()->contentType)->toBeNull()
        ->and(sentUpload(1)->filename)->toBe('Why__ a_b.pdf')
        ->and(sentUpload(2)->filename)->toBe(str_repeat('a', 251).'.pdf')
        ->and(sentUpload(3)->filename)->toBe('scan.pdf')
        ->and((string) sentUpload(3)->stream)->toBe('cloud bytes')
        ->and(sentUpload(4)->filename)->toBe('R_sum_.pdf')
        ->and(fn () => Anthropic::files()->upload(['file' => new UploadedFile($path, 'big.pdf', null, UPLOAD_ERR_INI_SIZE, true)]))->toThrow(InvalidArgumentException::class, 'The file "big.pdf" exceeds your upload_max_filesize ini directive')
        ->and(fn () => Anthropic::files()->upload(['file' => new File($path.'.gone', false)]))->toThrow(InvalidArgumentException::class, 'The file to upload is gone: ['.basename($path).'.gone] has no path.');

    unlink($path);
});

test('anthropic:files:prune refuses days so many that the date they reach back to is in the future', function (string $days) {
    Anthropic::fake([FileListResponse::fake(['data' => [['created_at' => now()->toIso8601ZuluString()]]])]);

    $this->artisan('anthropic:files:prune', ['--days' => $days, '--force' => true])
        ->expectsOutputToContain('in whole days from 1 to 36500')
        ->assertFailed();

    Anthropic::assertNotSent(Files::class);
})->with(['0', '36501', '1000000000000000']);

test('anthropic:files:prune ends in one error, and deletes nothing, when the list can\'t be walked to its end', function () {
    // composed: a page that says there's more and gives no cursor
    Anthropic::fake([FileListResponse::fake(['data' => [['created_at' => '2025-01-01T00:00:00Z']], 'has_more' => true, 'last_id' => null, 'next_page' => null])]);

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain('gives no new cursor')
        ->assertFailed();

    Anthropic::assertNotSent(Files::class, fn (string $method): bool => $method === 'delete');
});

test('anthropic:files:prune keeps a file whose date it can\'t read, names it, and fails', function () {
    // composed: a date that isn't one, on a file listed before an old one
    $pages = [
        FileListResponse::fake(['data' => [['created_at' => 'soon']], 'next_page' => 'page_2']),
        FileListResponse::fake(['data' => [['id' => 'file_011CPMxVD3fHLUhvTqtsQA5w', 'created_at' => '2025-01-01T00:00:00Z']]]),
    ];
    Anthropic::fake([...$pages, ...$pages, DeletedFileResponse::fake()]);

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--dry-run' => true])
        ->expectsOutputToContain('1 file(s) older than 30 days would be deleted.')
        ->assertFailed();

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain("file_011CNha8iCJcU1wXNR6q4V8w is kept: its date [soon] can't be read.")
        ->expectsOutputToContain('1 of 1 file(s) deleted.')
        ->assertFailed();

    Anthropic::assertNotSent(Files::class, fn (string $method, mixed $fileId = null): bool => $method === 'delete' && $fileId === 'file_011CNha8iCJcU1wXNR6q4V8w');
});

test('anthropic:files:prune walks every page, waits out a rate limit and takes a file already gone as deleted', function () {
    Sleep::fake();
    // composed: an old file on each of two pages
    Anthropic::fake([
        FileListResponse::fake(['data' => [['created_at' => '2025-01-01T00:00:00Z']], 'next_page' => 'page_2']),
        FileListResponse::fake(['data' => [['id' => 'file_011CPMxVD3fHLUhvTqtsQA5w', 'created_at' => '2025-01-01T00:00:00Z']]]),
        RateLimitException::fake(headers: ['retry-after' => '2']),
        DeletedFileResponse::fake(),
        NotFoundException::fake(),
    ]);

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain('2 of 2 file(s) deleted.')
        ->assertSuccessful();

    Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 2);
    Anthropic::assertSent(Files::class, fn (string $method, mixed $parameters = null): bool => $method === 'list' && is_array($parameters) && ($parameters['page'] ?? null) === 'page_2');
});

test('anthropic:files:prune goes on past a file it can\'t delete, and fails', function () {
    // composed: two old files, the first refused
    Anthropic::fake([
        FileListResponse::fake(['data' => [['created_at' => '2025-01-01T00:00:00Z']], 'next_page' => 'page_2']),
        FileListResponse::fake(['data' => [['id' => 'file_011CPMxVD3fHLUhvTqtsQA5w', 'created_at' => '2025-01-01T00:00:00Z']]]),
        PermissionDeniedException::fake(),
        DeletedFileResponse::fake(),
    ]);

    $this->artisan('anthropic:files:prune', ['--days' => 30, '--force' => true])
        ->expectsOutputToContain('file_011CNha8iCJcU1wXNR6q4V8w:')
        ->expectsOutputToContain('1 of 2 file(s) deleted.')
        ->assertFailed();

    Anthropic::assertSent(Files::class, fn (string $method, mixed $fileId = null): bool => $method === 'delete' && $fileId === 'file_011CPMxVD3fHLUhvTqtsQA5w');
});

test('anthropic:files:prune asks first in production, and deletes nothing on a no', function () {
    app()->detectEnvironment(fn (): string => 'production');
    // outside the testing environment, a prompt without a terminal takes its default and asks nothing
    Prompt::fallbackWhen(true);
    Anthropic::fake([FileListResponse::fake(['data' => [['created_at' => '2025-01-01T00:00:00Z']]])]);

    $this->artisan('anthropic:files:prune', ['--days' => 30])
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    Anthropic::assertNotSent(Files::class, fn (string $method): bool => $method === 'delete');
});
