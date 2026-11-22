<?php

use App\Upstream\RepositoryScanner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.github.pr_token' => 'ghp-test']);
});

/**
 * Serve a GitHub-style tarball (everything under one top-level folder) built from the given files.
 * A value of ['link' => target] makes a symlink.
 *
 * @param  array<string, string|array{link: string}>  $files
 */
function fakeTarball(array $files): void
{
    $root = sys_get_temp_dir().'/patchwatch-test-'.Str::random(8);

    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("{$root}/acme-billing-abc/{$path}"));
        is_array($content) ? symlink($content['link'], "{$root}/acme-billing-abc/{$path}") : File::put("{$root}/acme-billing-abc/{$path}", $content);
    }

    Process::path($root)->run(['tar', '-czf', 'repo.tar.gz', 'acme-billing-abc'])->throw();
    Http::fake(['api.github.com/repos/acme/billing/tarball/abc' => Http::response(File::get("{$root}/repo.tar.gz"))]);
    File::deleteDirectory($root);
}

test('a repository is read from its lockfile, its imports and its go.mod', function () {
    fakeTarball([
        'package.json' => json_encode(['dependencies' => ['lodash' => '^4.17.0'], 'devDependencies' => ['vitest' => '^2.0.0']]),
        'package-lock.json' => json_encode(['lockfileVersion' => 3, 'packages' => [
            '' => ['dependencies' => ['lodash' => '^4.17.0']],
            'node_modules/lodash' => ['version' => '4.17.20'],
            'node_modules/vitest' => ['version' => '2.0.0', 'dev' => true],
        ]]),
        'src/app.js' => "import merge from 'lodash/merge';\n",
        'go.mod' => "module acme\n\ngo 1.24\n\nrequire (\n\tgolang.org/x/net v0.17.0\n\tgithub.com/acme/fork v1.0.0 // indirect\n\tgithub.com/acme/local v0.1.0\n)\n\nreplace github.com/acme/fork => github.com/acme/fork-patched v1.0.1\nreplace github.com/acme/local => ../local\n",
    ]);

    $scan = app(RepositoryScanner::class)->scan('acme/billing', 'abc');

    expect(array_keys($scan['dependencies']))->toBe(['npm|lodash', 'go|golang.org/x/net', 'go|github.com/acme/fork-patched'])
        ->and($scan['dependencies']['npm|lodash'])->toMatchArray(['version' => '4.17.20', 'usage' => ['sites' => [['file' => 'src/app.js', 'line' => 1, 'kind' => 'source']], 'bin' => false]])
        ->and($scan['dependencies']['go|github.com/acme/fork-patched']['version'])->toBe('v1.0.1')
        ->and($scan['requires'])->toBe(['lodash' => '^4.17.0'])
        ->and($scan['usage_scanned'])->toBeTrue();
});

test('a symlinked lockfile is never followed out of the checkout', function () {
    $outside = tempnam(sys_get_temp_dir(), 'secret');
    File::put($outside, json_encode(['lockfileVersion' => 3, 'packages' => ['node_modules/stolen' => ['version' => '1.0.0']]]));
    fakeTarball(['package.json' => '{}', 'package-lock.json' => ['link' => $outside]]);

    expect(fn () => app(RepositoryScanner::class)->scan('acme/billing', 'abc'))->toThrow(RuntimeException::class, 'Found no lockfile');

    unlink($outside);
});

test('C and C++ dependencies are read from CMake git fetches and from submodules at their pinned commits', function () {
    fakeTarball([
        'CMakeLists.txt' => <<<'CMAKE'
            include(FetchContent)
            FetchContent_Declare(zlib
              GIT_REPOSITORY https://github.com/madler/zlib.git
              GIT_TAG v1.2.11) # pinned
            # FetchContent_Declare(old GIT_REPOSITORY https://github.com/acme/old.git GIT_TAG v1)
            CPMAddPackage("gh:fmtlib/fmt#10.2.1")
            CPMAddPackage(NAME json GITHUB_REPOSITORY nlohmann/json VERSION 3.11.3)
            FetchContent_Declare(dynamic GIT_REPOSITORY https://github.com/acme/dynamic.git GIT_TAG ${DYNAMIC_TAG})
            CMAKE,
        '.gitmodules' => "[submodule \"third_party/openssl\"]\n\tpath = third_party/openssl\n\turl = git@github.com:openssl/openssl.git\n[submodule \"local\"]\n\tpath = local\n\turl = ../local.git\n",
    ]);
    Http::fake(['api.github.com/repos/acme/billing/git/trees/abc*' => Http::response(['tree' => [
        ['path' => 'third_party/openssl', 'type' => 'commit', 'sha' => str_repeat('b', 40)],
        ['path' => 'local', 'type' => 'commit', 'sha' => str_repeat('c', 40)],
        ['path' => 'CMakeLists.txt', 'type' => 'blob', 'sha' => str_repeat('d', 40)],
    ]])]);

    $scan = app(RepositoryScanner::class)->scan('acme/billing', 'abc');

    expect(array_map(fn (array $dependency) => $dependency['version'], $scan['dependencies']))->toBe([
        'cpp|github.com/madler/zlib' => 'v1.2.11',
        'cpp|github.com/fmtlib/fmt' => '10.2.1',
        'cpp|github.com/nlohmann/json' => '3.11.3',
        'cpp|github.com/openssl/openssl' => str_repeat('b', 40),
    ]);
});
