---
title: Files
weight: 10
---

Upload a document once and reference it by `file_id` on later Messages calls. Good for repeated PDFs and images, and for reading outputs the code execution tool or Skills produce. The Files API is generally available, so no beta header is needed anywhere. If you put `files-api-2025-04-14` in `config('anthropic.beta')` or `ANTHROPIC_BETA` for an earlier version, take it out: with it, the Files calls keep the beta's shapes, and `expiresAt` stays `null`.

## Uploading a file

Hand `upload()` the file from a request. It goes under the name it was uploaded with, any character the API refuses in a name (`?`, `:`, `|` and the like) turned into `_`, and the API works out its type:

```php
use Anthropic\Laravel\Facades\Anthropic;

$file = Anthropic::files()->upload(['file' => $request->file('pdf')]);

$file->id;        // 'file_011CNha8iCJcU1wXNR6q4V8w'
$file->filename;  // 'lease.pdf'
$file->mimeType;  // 'application/pdf'
$file->sizeBytes; // 102400
```

A file on a disk goes the same way, S3 included. Either way the bytes are copied into the request in chunks, which PHP keeps in memory up to 2 MB and in a temporary file beyond that, so a large file never sits in memory whole, though it needs room in the temp directory:

```php
$file = Anthropic::files()->uploadFromDisk('s3', 'contracts/lease.pdf');
```

The API works out this file's type too. It reads a CSV as `text/csv`, which a `document` block refuses, so for a CSV, Markdown or other text file Claude should read there, pass the type:

```php
$file = Anthropic::files()->uploadFromDisk('s3', 'exports/prices.csv', contentType: 'text/plain');
```

Add `expires_in_seconds` (3,600 to 7,776,000) to either and the API deletes the file's contents when the time's up: `uploadFromDisk('s3', $path, ['expires_in_seconds' => 86400])`, then `$file->expiresAt`. Max size is 500 MB per file, 1 TB per organization.

## Keeping the ID on a model

The `AsAnthropicFile` cast keeps a `file_id` column and reads it back as a file you can put in a message or act on:

```php
use Anthropic\Laravel\Casts\AsAnthropicFile;

class Document extends Model
{
    protected $fillable = ['anthropic_file'];

    protected $casts = ['anthropic_file' => AsAnthropicFile::class];
}

$document->update(['anthropic_file' => Anthropic::files()->upload(['file' => $request->file('pdf')])]);

$document->anthropic_file->id;         // 'file_011CNha8iCJcU1wXNR6q4V8w'
$document->anthropic_file->metadata(); // a FileResponse
$document->anthropic_file->delete();
$document->update(['anthropic_file' => null]);
```

It takes a `FileResponse`, the file or its ID, and the model's array and JSON hold the ID. Never fill the column from request input: an API key reads every file in its workspace, so an ID a user sends can be another customer's document. Its calls go through the default connection; `AsAnthropicFile::class.':support'` names another.

## Referencing a file in a message

```php
$response = Anthropic::messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 1024,
    'messages' => [[
        'role' => 'user',
        'content' => [
            ['type' => 'text', 'text' => 'Summarise the key terms.'],
            $document->anthropic_file->block(),
        ],
    ]],
]);
```

`block()` gives a `document` block; `block('image')` for an image, `block('container_upload')` for a code execution input (CSV, XLSX, JSON and the like).

## Listing files

```php
foreach (Anthropic::files()->iterate(['limit' => 100]) as $file) {
    $file->filename;
}
```

`list()` gives one page, its `nextPage` the next page's `page`. The old `after_id` and `before_id` cursors still work: such a list goes out with the Files API's former beta header and answers as it always did. With a Managed Agents beta in `betas`, `scope_id` filters by a session's files (the first one, `managed-agents-2026-04-01`, takes `after_id` and `before_id` too).

## Downloading a file

Only files produced by the [code execution tool](https://platform.claude.com/docs/en/agents-and-tools/tool-use/code-execution-tool) or [Skills](https://platform.claude.com/docs/en/build-with-claude/skills-guide), and those a [Managed Agents](./managed-agents.md#picking-up-the-result) session wrote, can be downloaded; check `downloadable` first. `downloadToDisk()` writes one onto a disk, through a temporary stream, so S3 gets the size it needs, and a download that fails or is cut off halfway throws and leaves nothing behind:

```php
Anthropic::files()->downloadToDisk('file_011CPMxVD3fHLUhvTqtsQA5w', 's3', 'outputs/chart.png');
```

`download()` returns the bytes as a string, and `downloadStream()` a PSR-7 stream. Don't hand that stream to `Storage::put()`, which takes the connection out of it and stores a cut-off file as if it were whole: `downloadToDisk()` checks. Under `Anthropic::fake()` both download helpers answer from a queued string and record a `download` call.

## Pruning old files

A workspace's files belong to every app and person sharing its key, the code execution tool's outputs included, so pruning asks you for the age:

```bash
php artisan anthropic:files:prune --days=30 --dry-run
php artisan anthropic:files:prune --days=30 --force
```

`--dry-run` lists what would go. Without `--force`, production asks first. `expires_in_seconds` at upload is the gentler way to keep the workspace tidy.

## Errors worth catching

```php
use Anthropic\Exceptions\ErrorException;
use Illuminate\Support\Facades\Log;

try {
    $file = Anthropic::files()->upload(['file' => $request->file('pdf')]);
} catch (ErrorException $e) {
    Log::warning('Anthropic file upload failed', ['type' => $e->getErrorType(), 'message' => $e->getMessage()]);

    return back()->withErrors(['pdf' => 'Could not upload the document.']);
}
```

Common ones: `404` for an ID that doesn't exist or belongs to another workspace, `413` past 500 MB, `400` over the 1 TB cap, and `400` for a name the API refuses when you build the `Upload` yourself.

## Rate limits

Anthropic caps Files calls at roughly 500 per minute. If you upload in a loop, throttle the queued job:

```php
use Illuminate\Queue\Middleware\RateLimited;

public function middleware(): array
{
    return [new RateLimited('anthropic-files')];
}

// AppServiceProvider boot()
RateLimiter::for('anthropic-files', fn () => Limit::perMinute(450));
```

Every Files call is free. Tokens are billed only when a file is referenced in a Messages request.

---

For full request and response schemas, see the [Files page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/files) or the [Files API guide](https://platform.claude.com/docs/en/build-with-claude/files) on the Anthropic docs.
