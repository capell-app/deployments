<?php

declare(strict_types=1);

use Capell\Deployments\Actions\PrepareComposerRequirementCommitAction;
use Capell\Deployments\Actions\PrepareComposerRequirementRemovalCommitAction;
use Capell\Deployments\Data\ComposerRequirementData;
use Capell\Deployments\Data\RepoFile;

/**
 * A customer's composer.json with the things a decode and re-encode destroys:
 * empty objects, non-ASCII text, slashes and the file's own indentation.
 */
function customerComposerJson(string $indent): string
{
    return implode("\n", [
        '{',
        $indent . '"name": "acme/café-site",',
        $indent . '"description": "Sitio de Zoë – naïve ✓ https://acme.example/path",',
        $indent . '"require": {',
        $indent . $indent . '"php": "^8.4",',
        $indent . $indent . '"capell-app/core": "^1.0",',
        $indent . $indent . '"capell-app/removal-example": "^1.0",',
        $indent . $indent . '"capell-app/other": "^2.0"',
        $indent . '},',
        $indent . '"require-dev": {},',
        $indent . '"extra": {},',
        $indent . '"config": {',
        $indent . $indent . '"platform": {},',
        $indent . $indent . '"sort-packages": true',
        $indent . '}',
        '}',
        '',
    ]);
}

/** @return array{removed: list<string>, added: list<string>} */
function lineChanges(string $before, string $after): array
{
    $old = explode("\n", $before);
    $new = explode("\n", $after);

    return ['removed' => array_values(array_diff($old, $new)), 'added' => array_values(array_diff($new, $old))];
}

/** @return array<mixed, mixed> */
function composerArray(string $json): array
{
    $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($decoded));

    return $decoded;
}

function composerObject(string $json): stdClass
{
    $decoded = json_decode($json, flags: JSON_THROW_ON_ERROR);
    throw_unless($decoded instanceof stdClass, RuntimeException::class);

    return $decoded;
}

function assertObjectsIntact(string $json): void
{
    $composer = composerObject($json);

    expect($composer->{'require-dev'})->toBeObject()
        ->and($composer->extra)->toBeObject()
        ->and($composer->config->platform)->toBeObject()
        ->and($composer->description)->toContain('Zoë – naïve ✓')
        ->and($json)->not->toContain('\u');
}

dataset('composer json indentation', [
    'two spaces' => ['  '],
    'four spaces' => ['    '],
    'tab' => ["\t"],
]);

it('adds one requirement and leaves every other byte of composer.json alone', function (string $indent): void {
    $before = customerComposerJson($indent);

    $after = PrepareComposerRequirementCommitAction::run(
        new ComposerRequirementData('capell-app/new-extension', '^3.1'),
        new RepoFile('composer.json', $before, 'sha'),
    )->content;

    expect(lineChanges($before, $after))->toBe([
        // The member before gains the comma that now follows it; nothing else changes.
        'removed' => [$indent . $indent . '"capell-app/other": "^2.0"'],
        'added' => [
            $indent . $indent . '"capell-app/other": "^2.0",',
            $indent . $indent . '"capell-app/new-extension": "^3.1"',
        ],
    ]);
    assertObjectsIntact($after);
    expect(composerArray($after)['require'])->toHaveKey('capell-app/new-extension', '^3.1');
})->with('composer json indentation');

it('changes only the constraint line when the requirement already exists', function (string $indent): void {
    $before = customerComposerJson($indent);

    $after = PrepareComposerRequirementCommitAction::run(
        new ComposerRequirementData('capell-app/removal-example', '^1.5'),
        new RepoFile('composer.json', $before, 'sha'),
    )->content;

    expect(lineChanges($before, $after))->toBe([
        'removed' => [$indent . $indent . '"capell-app/removal-example": "^1.0",'],
        'added' => [$indent . $indent . '"capell-app/removal-example": "^1.5",'],
    ]);
    assertObjectsIntact($after);
})->with('composer json indentation');

it('adds a repository without reflowing the file', function (string $indent): void {
    $before = customerComposerJson($indent);
    config()->set('capell-deployments.allowed_repository_hosts', ['github.com']);

    $after = PrepareComposerRequirementCommitAction::run(
        new ComposerRequirementData('capell-app/new-extension', '^3.1', 'https://github.com/capell-app/new-extension'),
        new RepoFile('composer.json', $before, 'sha'),
    )->content;

    assertObjectsIntact($after);
    expect(composerArray($after)['repositories'])->toBe([['type' => 'vcs', 'url' => 'https://github.com/capell-app/new-extension']])
        ->and(lineChanges($before, $after)['removed'])->toBe([$indent . $indent . '"capell-app/other": "^2.0"']);
})->with('composer json indentation');

it('removes one requirement line and leaves every other byte alone', function (string $indent): void {
    $before = customerComposerJson($indent);

    $after = PrepareComposerRequirementRemovalCommitAction::run(
        ['capell-app/removal-example'],
        new RepoFile('composer.json', $before, 'sha'),
    )->content;

    expect(lineChanges($before, $after))->toBe([
        'removed' => [$indent . $indent . '"capell-app/removal-example": "^1.0",'],
        'added' => [],
    ]);
    assertObjectsIntact($after);
    expect(composerArray($after)['require'])->not->toHaveKey('capell-app/removal-example');
})->with('composer json indentation');

it('removes the last and the first requirement without leaving a dangling comma', function (): void {
    $before = customerComposerJson('  ');

    $withoutLast = PrepareComposerRequirementRemovalCommitAction::run(['capell-app/other'], new RepoFile('composer.json', $before, 'sha'))->content;
    assertObjectsIntact($withoutLast);
    expect(composerArray($withoutLast)['require'])->toBe(['php' => '^8.4', 'capell-app/core' => '^1.0', 'capell-app/removal-example' => '^1.0'])
        ->and(lineChanges($before, $withoutLast)['added'])->toBe(['    "capell-app/removal-example": "^1.0"']);

    $first = "{\n\t\"require\": {\n\t\t\"capell-app/a\": \"^1.0\",\n\t\t\"capell-app/b\": \"^1.0\"\n\t}\n}\n";
    $withoutFirst = PrepareComposerRequirementRemovalCommitAction::run(['capell-app/a'], new RepoFile('composer.json', $first, 'sha'))->content;
    expect($withoutFirst)->toBe("{\n\t\"require\": {\n\t\t\"capell-app/b\": \"^1.0\"\n\t}\n}\n");
});

it('keeps an emptied require an object', function (): void {
    $after = PrepareComposerRequirementRemovalCommitAction::run(
        ['capell-app/a'],
        new RepoFile('composer.json', "{\n  \"require\": {\n    \"capell-app/a\": \"^1.0\"\n  },\n  \"extra\": {}\n}\n", 'sha'),
    )->content;

    expect(composerObject($after)->require)->toBeObject()
        ->and(composerObject($after)->extra)->toBeObject();
});

it('adds a require object to a composer.json that has none', function (): void {
    $after = PrepareComposerRequirementCommitAction::run(
        new ComposerRequirementData('capell-app/new-extension', '^3.1'),
        new RepoFile('composer.json', "{\n  \"name\": \"acme/site\",\n  \"extra\": {}\n}\n", 'sha'),
    )->content;

    expect(composerArray($after))->toBe(['name' => 'acme/site', 'extra' => [], 'require' => ['capell-app/new-extension' => '^3.1']])
        ->and(composerObject($after)->extra)->toBeObject();
});
