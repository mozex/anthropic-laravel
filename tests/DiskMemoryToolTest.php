<?php

declare(strict_types=1);

use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Tools\DiskMemoryTool;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Tools\Memory\FilesystemMemoryTool;
use Anthropic\Tools\Memory\MemoryTool;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;
use Tests\TestCase;

uses(TestCase::class);

// The memory tool page's commands and their example paths and texts.

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function diskMemoryCall(MemoryTool $memory, array $input): array
{
    return $memory->result(['type' => 'tool_use', 'id' => 'toolu_01C4D5E6F7G8H9I0J1K2L3M4', 'name' => 'memory', 'input' => $input]);
}

test('a disk answers every command as the client\'s filesystem tool does', function () {
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'memory-parity-'.bin2hex(random_bytes(6));
    $script = [
        ['command' => 'view', 'path' => '/memories'],
        ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => "Meeting notes:\n- Discussed project timeline\n- Next steps defined\n"],
        ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'x'],
        ['command' => 'create', 'path' => '/memories/customers/acme/preferences.txt', 'file_text' => "Favorite color: blue\n"],
        ['command' => 'view', 'path' => '/memories'],
        ['command' => 'view', 'path' => '/memories/notes.txt', 'view_range' => [2, -1]],
        ['command' => 'str_replace', 'path' => '/memories/customers/acme/preferences.txt', 'old_str' => 'Favorite color: blue', 'new_str' => 'Favorite color: green'],
        ['command' => 'str_replace', 'path' => '/memories/notes.txt', 'old_str' => 'e', 'new_str' => 'x'],
        ['command' => 'insert', 'path' => '/memories/notes.txt', 'insert_line' => 3, 'insert_text' => "- Review memory tool documentation\n"],
        ['command' => 'view', 'path' => '/memories/notes.txt'],
        ['command' => 'rename', 'old_path' => '/memories/customers', 'new_path' => '/memories/archive/customers'],
        ['command' => 'view', 'path' => '/memories/archive/customers/acme/preferences.txt'],
        ['command' => 'create', 'path' => '/memories/notes.txt/todo.txt', 'file_text' => 'x'],
        ['command' => 'create', 'path' => '/memories/empty/x.txt', 'file_text' => 'x'],
        ['command' => 'delete', 'path' => '/memories/empty/x.txt'],
        ['command' => 'rename', 'old_path' => '/memories/empty', 'new_path' => '/memories/moved'],
        ['command' => 'view', 'path' => '/memories/moved'],
        ['command' => 'view', 'path' => "/memories/dev\u{200D}notes.md"],
        ['command' => 'rename', 'old_path' => '/memories/notes.txt', 'new_path' => '/memories/archive'],
        ['command' => 'delete', 'path' => '/memories/archive'],
        ['command' => 'delete', 'path' => '/memories/'],
        ['command' => 'view', 'path' => '/memories/../.env'],
        ['command' => 'view', 'path' => '/memories'],
    ];

    try {
        $files = new FilesystemMemoryTool($base);
        $disk = new DiskMemoryTool(Storage::fake('memory'));

        foreach ($script as $input) {
            expect(diskMemoryCall($disk, $input))->toBe(diskMemoryCall($files, $input));
        }
    } finally {
        (new Filesystem)->deleteDirectory($base);
    }
});

test('each user\'s memory is a directory of its own, and nothing outside it can be reached', function () {
    $disk = Storage::fake('memory');
    $disk->put('memories/2/secret.txt', 'secret');
    $disk->put('.env', 'APP_KEY=secret');
    $memory = new DiskMemoryTool($disk, 'memories/1');

    diskMemoryCall($memory, ['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'Prefers email follow-ups.']);

    expect($disk->get('memories/1/notes.txt'))->toBe('Prefers email follow-ups.')
        ->and(diskMemoryCall($memory, ['command' => 'view', 'path' => '/memories/../2/secret.txt']))->toMatchArray(['content' => 'Error: Path /memories/../2/secret.txt would escape /memories directory', 'is_error' => true])
        ->and(diskMemoryCall($memory, ['command' => 'view', 'path' => '/memories/..\\..\\.env'])['is_error'])->toBeTrue()
        ->and(diskMemoryCall($memory, ['command' => 'delete', 'path' => '/memories/.']))->toMatchArray(['content' => 'Error: Cannot delete the /memories directory itself', 'is_error' => true])
        ->and((new DiskMemoryTool($disk, 'memories/1'))->toArray())->toBe(['type' => 'memory_20250818', 'name' => 'memory']);
});

test('the facade runner runs a disk\'s memory tool', function () {
    $disk = Storage::fake('memory');
    $fake = Anthropic::fake([
        // the memory tool page's first call: a view of /memories
        CreateResponse::fake(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_01C4D5E6F7G8H9I0J1K2L3M4', 'name' => 'memory', 'input' => ['command' => 'view', 'path' => '/memories']]]]),
        CreateResponse::fake(),
    ]);

    Anthropic::messages()->toolRunner(['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Help me respond to this customer service ticket.']]], [new DiskMemoryTool($disk)])->runUntilDone();

    expect($fake->sent(Messages::class)[1]->args()[0]['messages'][0]['content'][0]['content'])
        ->toBe("Here're the files and directories up to 2 levels deep in /memories, excluding hidden items and node_modules:\n0B\t/memories");
});

test('a disk\'s failure names the path under /memories, never the disk\'s', function (string $command, Closure $driver, string $error) {
    $mock = Mockery::mock(FilesystemOperator::class);
    $driver($mock);
    $memory = new DiskMemoryTool(new FilesystemAdapter($mock, Mockery::mock(League\Flysystem\FilesystemAdapter::class)), 'memories/1');

    try {
        diskMemoryCall($memory, ['command' => 'view', 'path' => $command]);
        $message = null;
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toBe($error);
})->with([
    'a read' => ['/memories/notes.txt', function ($mock): void {
        $mock->shouldReceive('fileExists')->andReturn(true);
        $mock->shouldReceive('read')->andThrow(UnableToCheckExistence::forLocation('memories/1/notes.txt', new RuntimeException('/var/www/storage/app/memories/1/notes.txt')));
    }, "The memory tool couldn't read /memories/notes.txt."],
    'a listing' => ['/memories/archive', function ($mock): void {
        $mock->shouldReceive('fileExists')->andReturn(false);
        $mock->shouldReceive('directoryExists')->andReturn(true);
        $mock->shouldReceive('listContents')->andThrow(UnableToCheckExistence::forLocation('memories/1/archive', new RuntimeException('/var/www/storage/app/memories/1/archive')));
    }, "The memory tool couldn't list /memories/archive."],
    'an existence check' => ['/memories/notes.txt', function ($mock): void {
        $mock->shouldReceive('fileExists')->andThrow(UnableToCheckExistence::forLocation('memories/1/notes.txt', new RuntimeException('/var/www/storage/app/memories/1/notes.txt')));
    }, "The memory tool couldn't check /memories/notes.txt."],
]);

test('a directory moved into a case variant of itself is never deleted with its files in it', function () {
    $disk = Storage::fake('memory');
    $memory = new DiskMemoryTool($disk);
    diskMemoryCall($memory, ['command' => 'create', 'path' => '/memories/projects/a.txt', 'file_text' => 'x']);

    $answer = rescue(fn () => diskMemoryCall($memory, ['command' => 'rename', 'old_path' => '/memories/projects', 'new_path' => '/memories/Projects/archive']), report: false);

    // a case-sensitive disk moves it; a case-insensitive one refuses, the file kept
    expect(collect($disk->allFiles())->contains(fn (string $file): bool => str_ends_with(strtolower($file), 'a.txt')))->toBeTrue()
        ->and($answer === null || $answer['content'] === 'Successfully renamed /memories/projects to /memories/Projects/archive')->toBeTrue();
});

test('the directory is normalized, and one with .. is refused', function () {
    $disk = Storage::fake('memory');
    $memory = new DiskMemoryTool($disk, './memories/./1');

    diskMemoryCall($memory, ['command' => 'create', 'path' => '/memories/a/b.txt', 'file_text' => 'x']);
    diskMemoryCall($memory, ['command' => 'rename', 'old_path' => '/memories/a', 'new_path' => '/memories/c']);

    expect($disk->get('memories/1/c/b.txt'))->toBe('x')
        ->and(diskMemoryCall(new DiskMemoryTool($disk, '.'), ['command' => 'view', 'path' => '/memories/memories/1/c/b.txt'])['content'])->toEndWith("     1\tx")
        ->and(fn () => new DiskMemoryTool($disk, 'memories/../secrets'))->toThrow(InvalidArgumentException::class, '`..`');
});

test('a directory with an empty part, as an ID that is missing leaves, is refused: it would be everyone\'s', function (string $directory) {
    $disk = Storage::fake('memory');

    expect(fn () => new DiskMemoryTool($disk, $directory))->toThrow(InvalidArgumentException::class, "The memory directory [{$directory}] has an empty part: is an ID missing from it?");
})->with(['memories/', 'memories//notes', '/notes', '', 'memories/ ']);

test('a write or a delete the disk fails, or anything it throws, is a failure that names no path of the disk', function (array $input, Closure $driver, string $error) {
    $mock = Mockery::mock(FilesystemOperator::class);
    $driver($mock);
    $memory = new DiskMemoryTool(new FilesystemAdapter($mock, Mockery::mock(League\Flysystem\FilesystemAdapter::class)), 'memories/1');

    expect(fn () => diskMemoryCall($memory, $input))->toThrow(function (RuntimeException $e) use ($error): void {
        expect($e->getMessage())->toBe($error);
    });
})->with([
    'a write' => [['command' => 'create', 'path' => '/memories/notes.txt', 'file_text' => 'x'], function ($mock): void {
        $mock->shouldReceive('fileExists', 'directoryExists')->andReturn(false);
        // Laravel's disk answers false for it, unless it's set to throw
        $mock->shouldReceive('write')->andThrow(UnableToWriteFile::atLocation('/var/www/storage/app/memories/1/notes.txt'));
    }, "The memory tool couldn't write /memories/notes.txt."],
    'a delete' => [['command' => 'delete', 'path' => '/memories/notes.txt'], function ($mock): void {
        $mock->shouldReceive('fileExists')->andReturn(true);
        $mock->shouldReceive('delete')->andThrow(UnableToDeleteFile::atLocation('/var/www/storage/app/memories/1/notes.txt'));
    }, "The memory tool couldn't delete /memories/notes.txt."],
    // what PHP's directory iterator throws, a RuntimeException too, for one it can't open
    'an iterator\'s exception' => [['command' => 'delete', 'path' => '/memories/archive'], function ($mock): void {
        $mock->shouldReceive('fileExists')->andReturn(false);
        $mock->shouldReceive('directoryExists')->andReturn(true);
        $mock->shouldReceive('deleteDirectory')->andThrow(new UnexpectedValueException('RecursiveDirectoryIterator::__construct(/var/www/storage/app/memories/1/archive): Failed to open directory: Permission denied'));
    }, "The memory tool couldn't delete /memories/archive."],
    'an exception from a check' => [['command' => 'view', 'path' => '/memories/notes.txt'], function ($mock): void {
        $mock->shouldReceive('fileExists')->andThrow(new UnexpectedValueException('/var/www/storage/app/memories/1/notes.txt'));
    }, "The memory tool couldn't check /memories/notes.txt."],
]);

test('on Windows, a path with a colon, which would name a hidden stream of a file, is refused', function () {
    if (PHP_OS_FAMILY !== 'Windows') {
        $this->markTestSkipped('Hidden streams are Windows\' own.');
    }

    expect(diskMemoryCall(new DiskMemoryTool(Storage::fake('memory')), ['command' => 'create', 'path' => '/memories/notes.txt:s', 'file_text' => 'hidden']))
        ->toMatchArray(['content' => "Error: The path /memories/notes.txt:s can't contain `:` on this system.", 'is_error' => true]);
});
