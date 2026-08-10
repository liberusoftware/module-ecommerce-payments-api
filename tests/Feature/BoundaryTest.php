<?php

use Symfony\Component\Finder\Finder;

/*
 * What this package is allowed to know about.
 *
 * The rule the fleet settled in wave five is that a commerce module imports no
 * sibling commerce module: everything that crosses is an identifier or a value
 * already resolved. This package presents exactly one module and must mention
 * no other — not in code, and not in prose, because the check the fleet runs is
 * a text grep over `src/` and a docblock counts.
 *
 * Every assertion below is written as a *general* property — every commerce
 * namespace this package mentions is its own — rather than as a list of names
 * it must not mention. A test that spells out a forbidden token puts that token
 * in the repository in order to look for it, and that has cost this fleet two
 * red builds already.
 */

/** @return list<string> */
function sourceFiles(): array
{
    $paths = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/src')->name('*.php') as $file) {
        $paths[] = (string) $file->getRealPath();
    }

    return $paths;
}

it('mentions no commerce module but the one it presents', function () {
    $mentioned = [];

    foreach (sourceFiles() as $path) {
        preg_match_all('/Liberu\\\\Ecommerce\\\\(\w+)/', (string) file_get_contents($path), $matches);

        $mentioned = [...$mentioned, ...$matches[1]];
    }

    expect($mentioned)->not->toBeEmpty();

    expect(array_values(array_unique($mentioned)))->toBe(['Payments']);
});

/*
 * A transport reaches a module through what that module publishes for the
 * purpose — its actions, its queries, its read models, its enumerations, its
 * refusals. It does not reach past those into the namespace where the rows
 * live, because a transport coupled to somebody else's rows breaks the day a
 * column is renamed, and because a read model is the thing whose shape the
 * module promised to keep.
 *
 * Asserted as a property of every import in the package rather than as one
 * forbidden name, for the reason given at the top of this file.
 */
it('imports only namespaces the presented module publishes for a consumer', function () {
    $published = ['Actions', 'Data', 'Enums', 'Exceptions', 'Queries', 'Support'];

    // This package's own root, read from the manifest rather than written out,
    // so the test says "anything that is not ours" as a property.
    $composer = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/composer.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $own = (string) array_key_first($composer['autoload']['psr-4']);

    foreach (sourceFiles() as $path) {
        preg_match_all(
            '/^use\s+(Liberu\\\\Ecommerce\\\\[^;\s]+);/m',
            (string) file_get_contents($path),
            $matches,
        );

        foreach ($matches[1] as $imported) {
            if (str_starts_with($imported.'\\', $own)) {
                continue;
            }

            $segments = explode('\\', $imported);

            expect($segments[3] ?? '')->toBeIn(
                $published,
                basename($path).' imports from a namespace that is not published for consumers',
            );
        }
    }
});

it('names no provider, no gateway product and no HTTP client', function () {
    /*
     * The module treats a gateway as a string it has no opinion about, and a
     * transport over it inherits that whole. A package that named one could not
     * be installed by a host on a different provider, and a `--prefer-lowest`
     * matrix would start resolving somebody else's release history.
     *
     * Checked as a property rather than as a list of vendors: nothing in `src/`
     * reaches the network at all, which is a stronger statement than "not those
     * eight" and needs no vendor's name written into this repository to say it.
     */
    foreach (sourceFiles() as $path) {
        $source = (string) file_get_contents($path);

        expect($source)->not->toContain('Illuminate\Support\Facades\Http')
            ->and($source)->not->toContain('file_get_contents(\'http')
            ->and($source)->not->toContain('curl_');
    }
});

it('registers no listener, because subscribing to another module\'s event is an import', function () {
    // The host is the only place entitled to know that two modules exist. It
    // subscribes and calls the other module's action; nothing here reaches
    // sideways.
    foreach (sourceFiles() as $path) {
        expect((string) file_get_contents($path))->not->toContain('Event::listen');
    }
});

it('ships no framework provider registration, so installing it boots nothing', function () {
    $composer = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/composer.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect($composer['extra']['laravel']['providers'] ?? [])->toBe([]);
});

it('names the same package in its manifest as in its requirements', function () {
    $root = dirname(__DIR__, 2);

    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $module = json_decode((string) file_get_contents($root.'/module.json'), true, 512, JSON_THROW_ON_ERROR);

    $required = array_filter(
        $composer['require'],
        fn (string $package): bool => str_starts_with($package, 'liberusoftware/'),
        ARRAY_FILTER_USE_KEY,
    );

    expect($module['requires']['packages'])->toBe($required)
        ->and($composer['version'])->toBe($module['version'])
        ->and($composer['extra']['liberu']['name'])->toBe($module['name'])
        ->and($module['category'])->toBe('adapter');
});
