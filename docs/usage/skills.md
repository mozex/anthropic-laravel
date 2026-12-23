---
title: Skills
weight: 10
---

A skill is a folder of instructions and scripts Claude loads in the code execution container. Keep your skills in your repository or on a disk, and push them to the Skills API from Artisan or from code. The Skills API is generally available, so no beta header is needed; if `skills-2025-10-02` is in `config('anthropic.beta')`, take it out.

## Pushing a skill from Artisan

Point `anthropic:skills:push` at the skill's directory, the one with `SKILL.md` at its top. A relative path starts at your app's base path:

```bash
php artisan anthropic:skills:push resources/skills/financial_skill
```

It creates the skill and prints its ID. Push each later change as a new version of it:

```bash
php artisan anthropic:skills:push resources/skills/financial_skill --skill=skill_01AbCdEfGhIjKlMnOpQrStUv
```

`--display-name` labels a new skill (its `SKILL.md` name without it), `--disk=s3` reads the directory from a disk, and `--connection` picks the Anthropic connection. A version is a whole snapshot, so every push sends every file. A blank path, `--skill`, `--disk` or `--connection` is refused, and so is a directory without a `SKILL.md` at its top, so an unset variable in a deploy script can't upload your app.

## Creating a skill from a disk

`createFromDisk()` sends every file below a directory on any disk, each named with the directory's last part and its path inside it. Each file is opened only when the request reaches it, so S3 doesn't hold a connection per file. Dot files go too, a `.env` included, here and with `anthropic:skills:push`, so keep the directory to the skill's own files:

```php
use Anthropic\Laravel\Facades\Anthropic;

$skill = Anthropic::skills()->createFromDisk('s3', 'skills/financial_skill');

$skill->id;              // 'skill_01AbCdEfGhIjKlMnOpQrStUv'
$skill->latestVersionId; // 'skver_01AbCdEfGhIjKlMnOpQrStUv'

$version = Anthropic::skills()->createVersionFromDisk($skill->id, 's3', 'skills/financial_skill');
```

A local directory goes through the client's `Upload::fromDirectory()`:

```php
use Anthropic\ValueObjects\Upload;

$skill = Anthropic::skills()->create(['files' => Upload::fromDirectory(resource_path('skills/financial_skill'))]);
```

Keep the ID where the code that sends messages can read it, such as `config('services.skills.financial')`, and name the skill in a request's `container`:

```php
$response = Anthropic::messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 4096,
    'container' => [
        'skills' => [['type' => 'custom', 'skill_id' => config('services.skills.financial'), 'version' => 'latest']],
    ],
    'messages' => [['role' => 'user', 'content' => 'Use the financial skill on this quarter\'s numbers.']],
    'tools' => [['type' => 'code_execution_20250825', 'name' => 'code_execution']],
]);
```

`latest` runs whatever you pushed last, so a push reaches production at once. To control that, keep the version ID the command prints in config too and send it in place of `latest`.

## Managing skills and versions

`list()`, `iterate()`, `retrieve()` and `delete()` work as on the client, and so does `versions()`: `list()` newest first, `retrieve($skillId)` for `latest`, `download($skillId, $versionId)` for a zip archive of your own skill's files. Deleting a skill deletes all of its versions, and a skill's only version can't be deleted on its own.

Under `Anthropic::fake()`, skills calls are recorded under `Anthropic\Resources\Skills` and version calls under `Anthropic\Resources\SkillVersions`:

```php
use Anthropic\Resources\Skills;
use Anthropic\Responses\Skills\SkillResponse;

Anthropic::fake([SkillResponse::fake()]);

$this->artisan('anthropic:skills:push', ['path' => 'resources/skills/financial_skill'])->assertSuccessful();

Anthropic::assertSent(Skills::class, fn (string $method) => $method === 'create');
```

---

For every field and the version rules, see the [Skills page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/skills) or the [Skills guide](https://platform.claude.com/docs/en/build-with-claude/skills-guide) on the Anthropic docs.
