<?php

declare(strict_types=1);

use Anthropic\Exceptions\BadRequestException;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Resources\Skills as LaravelSkills;
use Anthropic\Resources\Skills;
use Anthropic\Resources\SkillVersions;
use Anthropic\Resources\UserProfiles;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\ValueObjects\Upload;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

// The skill is the Skills guide's example, `financial_skill/`; the responses are the Skills reference's examples.

/**
 * The uploads a faked call sent.
 *
 * @return list<Upload>
 */
function sentSkillFiles(string $resource, int $call = 0): array
{
    $request = Anthropic::sent($resource)[$call];
    $parameters = $resource === SkillVersions::class ? $request->args()[1] : $request->args()[0];

    return is_array($parameters) && is_array($parameters['files'] ?? null) ? array_values($parameters['files']) : throw new RuntimeException('No files were sent.');
}

/**
 * A temporary copy of the guide's skill, as a local directory.
 */
function localSkill(): string
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'anthropic-'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR.'financial_skill';
    mkdir($directory, recursive: true);
    file_put_contents($directory.DIRECTORY_SEPARATOR.'SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");

    return $directory;
}

function removeLocalSkill(string $directory): void
{
    unlink($directory.DIRECTORY_SEPARATOR.'SKILL.md');
    rmdir($directory);
    rmdir(dirname($directory));
}

beforeEach(function () {
    config(['anthropic.api_key' => 'sk-ant-test']);
});

test('a skill is created from a disk directory, each file under the directory\'s name and opened only when it\'s sent', function () {
    Anthropic::fake([SkillResponse::fake(), SkillVersionResponse::fake()]);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('allFiles')->with('skills/financial_skill')->andReturn(['skills/financial_skill/scripts/analyze.py', 'skills/financial_skill/SKILL.md']);
    Storage::set('s3', $disk);

    $skill = Anthropic::skills()->createFromDisk('s3', '/skills/financial_skill/', ['display_name' => 'Financial skill']);
    Anthropic::skills()->createVersionFromDisk('skill_01JAbcdefghijklmnopqrstuvw', 's3', 'skills/financial_skill');
    $files = sentSkillFiles(Skills::class);

    // nothing was opened while the requests were built
    $opened = null;
    $disk->shouldReceive('readStream')->once()->with('skills/financial_skill/SKILL.md')->andReturnUsing(function () use (&$opened) {
        $opened = fopen('php://memory', 'r+b');
        fwrite($opened, "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");
        rewind($opened);

        return $opened;
    });
    $disk->shouldReceive('readStream')->once()->with('skills/financial_skill/scripts/analyze.py')->andReturnNull();

    expect(Anthropic::skills())->toBeInstanceOf(LaravelSkills::class)
        ->and($skill->id)->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->and(array_map(fn (Upload $upload): string => $upload->filename, $files))->toBe(['financial_skill/SKILL.md', 'financial_skill/scripts/analyze.py'])
        ->and(Anthropic::sent(Skills::class)[0]->args()[0]['display_name'])->toBe('Financial skill')
        ->and((string) $files[0]->stream)->toContain('name: financial-skill')
        // closed at its end
        ->and(is_resource($opened))->toBeFalse()
        ->and(fn () => $files[1]->stream->read(1024))->toThrow(RuntimeException::class, "The [s3] disk couldn't open [skills/financial_skill/scripts/analyze.py] for the skill.")
        ->and(array_map(fn (Upload $upload): string => $upload->filename, sentSkillFiles(SkillVersions::class)))->toBe(['financial_skill/SKILL.md', 'financial_skill/scripts/analyze.py'])
        ->and(Anthropic::sent(SkillVersions::class)[0]->args()[0])->toBe('skill_01JAbcdefghijklmnopqrstuvw')
        ->and(fn () => Anthropic::skills()->createFromDisk('s3', ''))->toThrow(InvalidArgumentException::class, 'The [s3] disk has no file under [] to upload as a skill.');
});

test('anthropic:skills:push creates a skill from a directory, or pushes a new version of one', function () {
    Anthropic::fake([SkillResponse::fake(), SkillVersionResponse::fake()]);
    $directory = localSkill();

    try {
        $this->artisan('anthropic:skills:push', ['path' => $directory, '--display-name' => 'Financial skill'])
            ->expectsOutputToContain('Created the skill [display_name]: skill_01JAbcdefghijklmnopqrstuvw, version latest_version_id.')
            ->expectsOutputToContain('--skill=skill_01JAbcdefghijklmnopqrstuvw')
            ->assertSuccessful();
        $this->artisan('anthropic:skills:push', ['path' => $directory, '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw'])
            ->expectsOutputToContain('Pushed version id of [name] (skill_01JAbcdefghijklmnopqrstuvw).')
            ->assertSuccessful();
        $this->artisan('anthropic:skills:push', ['path' => $directory.DIRECTORY_SEPARATOR.'missing'])
            ->expectsOutputToContain("An upload reads a directory that exists: [missing] isn't one.")
            ->assertFailed();
        // a blank --skill, as an unset variable in a deploy script gives it, would create a new skill each run
        $this->artisan('anthropic:skills:push', ['path' => $directory, '--skill' => ' '])
            ->expectsOutputToContain('--skill takes the ID of the skill to push a new version of.')
            ->assertFailed();
        $this->artisan('anthropic:skills:push', ['path' => $directory, '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw', '--display-name' => 'Financial skill'])
            ->expectsOutputToContain('--display-name labels a new skill')
            ->assertFailed();

        expect(array_map(fn (Upload $upload): string => $upload->filename, sentSkillFiles(Skills::class)))->toBe(['financial_skill/SKILL.md'])
            ->and(Anthropic::sent(Skills::class)[0]->args()[0]['display_name'])->toBe('Financial skill')
            ->and(array_map(fn (Upload $upload): string => $upload->filename, sentSkillFiles(SkillVersions::class)))->toBe(['financial_skill/SKILL.md']);

        foreach ([...sentSkillFiles(Skills::class), ...sentSkillFiles(SkillVersions::class)] as $upload) {
            $upload->stream->close();
        }
    } finally {
        removeLocalSkill($directory);
    }
});

test('anthropic:skills:push reads a directory relative to the app\'s base path', function () {
    Anthropic::fake([SkillResponse::fake()]);
    $directory = localSkill();
    $this->app->setBasePath(dirname($directory));

    try {
        $this->artisan('anthropic:skills:push', ['path' => 'financial_skill'])
            ->expectsOutputToContain('Created the skill [display_name]')
            ->assertSuccessful();

        $files = sentSkillFiles(Skills::class);

        expect($files[0]->filename)->toBe('financial_skill/SKILL.md');
        $files[0]->stream->close();
    } finally {
        removeLocalSkill($directory);
    }
});

test('anthropic:skills:push reads a disk\'s directory with --disk', function () {
    Storage::fake('skills');
    Storage::disk('skills')->put('financial_skill/SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");

    Anthropic::fake([SkillResponse::fake(), SkillResponse::fake()]);

    // a path the disk folds (`./`, a doubled or trailing separator) names the files as the plain one does
    $this->artisan('anthropic:skills:push', ['path' => './financial_skill//', '--disk' => 'skills'])
        ->expectsOutputToContain('Created the skill [display_name]')
        ->assertSuccessful();

    expect(sentSkillFiles(Skills::class)[0]->filename)->toBe('financial_skill/SKILL.md')
        ->and((string) sentSkillFiles(Skills::class)[0]->stream)->toContain('name: financial-skill');
});

test('anthropic:skills:push pushes a version from a disk, on the connection named', function () {
    Storage::fake('skills');
    Storage::disk('skills')->put('financial_skill/SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");
    // another skill whose directory starts the same
    Storage::disk('skills')->put('financial_skill_old/SKILL.md', 'old');
    config(['anthropic.connections.tools' => ['api_key' => 'sk-ant-tools']]);
    Anthropic::fake([SkillVersionResponse::fake()]);

    $this->artisan('anthropic:skills:push', ['path' => 'financial_skill', '--disk' => 'skills', '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw', '--connection' => 'tools'])
        ->expectsOutputToContain('Pushed version id of [name]')
        ->assertSuccessful();

    expect(array_map(fn (Upload $upload): string => $upload->filename, sentSkillFiles(SkillVersions::class)))->toBe(['financial_skill/SKILL.md']);
    Anthropic::assertSentOn('tools', SkillVersions::class);
});

test('a skill leaves out a directory whose name starts the same, and a disk that stops halfway throws', function () {
    Anthropic::fake([SkillResponse::fake()]);
    $disk = Mockery::mock(FilesystemAdapter::class);
    // composed: a disk that lists by prefix, as S3 does
    $disk->shouldReceive('allFiles')->with('financial_skill')->andReturn(['financial_skill/SKILL.md', 'financial_skill_old/SKILL.md']);
    // a socket that ends its read with nothing, before the end of the file
    [$local, $remote] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_timeout($local, 0, 1000);
    fwrite($remote, '---');
    $disk->shouldReceive('readStream')->with('financial_skill/SKILL.md')->andReturn($local);
    Storage::set('s3', $disk);

    Anthropic::skills()->createFromDisk('s3', 'financial_skill');
    $files = sentSkillFiles(Skills::class);

    expect(array_map(fn (Upload $upload): string => $upload->filename, $files))->toBe(['financial_skill/SKILL.md'])
        ->and(fn () => (string) $files[0]->stream->getContents())->toThrow(RuntimeException::class, 'The [s3] disk stopped sending [financial_skill/SKILL.md] before its end.');

    fclose($remote);
});

test('anthropic:skills:push shows the API\'s error', function () {
    Storage::fake('skills');
    Storage::disk('skills')->put('financial_skill/SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");
    Anthropic::fake([BadRequestException::fake(['message' => 'files: SKILL.md is not valid'])]);

    $this->artisan('anthropic:skills:push', ['path' => 'financial_skill', '--disk' => 'skills'])
        ->expectsOutputToContain('files: SKILL.md is not valid')
        ->assertFailed();
});

test('anthropic:skills:push sends nothing for a blank argument or a directory without a SKILL.md at its top', function (array $arguments, string $message) {
    Anthropic::fake();
    Storage::fake('skills');
    // composed: an app's own files, which a path left blank by an unset variable would send
    Storage::disk('skills')->put('app/.env', 'DB_PASSWORD=secret');
    Storage::disk('skills')->put('app/financial_skill/SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");
    $this->app->setBasePath(Storage::disk('skills')->path('app'));

    $this->artisan('anthropic:skills:push', $arguments)->expectsOutputToContain($message)->assertFailed();

    Anthropic::assertNothingSent();
})->with([
    'no path' => [['path' => ''], 'The path is the skill\'s directory, with its SKILL.md at the top.'],
    'a blank path' => [['path' => ' '], 'The path is the skill\'s directory, with its SKILL.md at the top.'],
    'no path, a new version' => [['path' => '', '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw'], 'The path is the skill\'s directory, with its SKILL.md at the top.'],
    'the app itself' => [['path' => '.'], 'no SKILL.md at its top'],
    'the app itself, a new version' => [['path' => './', '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw'], 'no SKILL.md at its top'],
    'a disk directory' => [['path' => 'app', '--disk' => 'skills'], 'no SKILL.md at the top of [app]'],
    'a disk directory, a new version' => [['path' => 'app', '--disk' => 'skills', '--skill' => 'skill_01JAbcdefghijklmnopqrstuvw'], 'no SKILL.md at the top of [app]'],
    // each would push the app's own directory, or to the default connection
    'a blank disk' => [['path' => 'financial_skill', '--disk' => ''], '--disk takes the name of a Storage disk.'],
    'a blank connection' => [['path' => 'financial_skill', '--connection' => ' '], '--connection takes the name of an Anthropic connection.'],
]);

test('anthropic:skills:push sends nothing for an option without its value, as an unquoted unset variable leaves it', function (string $command, string $message) {
    Anthropic::fake();
    Storage::fake('skills');
    Storage::disk('skills')->put('financial_skill/SKILL.md', "---\nname: financial-skill\ndescription: Docs example skill.\n---\n");
    $this->app->setBasePath(Storage::disk('skills')->path(''));

    $exit = Artisan::call($command);

    expect($exit)->toBe(1)->and(Artisan::output())->toContain($message);
    Anthropic::assertNothingSent();
})->with([
    'skill' => ['anthropic:skills:push financial_skill --skill', '--skill takes the ID of the skill to push a new version of.'],
    'disk' => ['anthropic:skills:push financial_skill --disk', '--disk takes the name of a Storage disk.'],
    'connection' => ['anthropic:skills:push financial_skill --connection', '--connection takes the name of an Anthropic connection.'],
]);

test('user profiles go through the facade', function () {
    Anthropic::fake([UserProfileResponse::fake()]);

    // the user profiles guide's passthrough profile
    $profile = Anthropic::userProfiles()->create(['name' => 'Acme Analytics, Inc.', 'access_type' => 'passthrough']);

    expect($profile->id)->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9');
    Anthropic::assertSent(UserProfiles::class, fn (string $method, mixed $parameters = null): bool => $method === 'create' && is_array($parameters) && $parameters['access_type'] === 'passthrough');
});
