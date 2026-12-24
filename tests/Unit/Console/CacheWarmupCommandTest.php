<?php declare(strict_types=1);

use Piccolo\Console\{CacheClearCommand, CacheWarmupCommand};
use Piccolo\{Environment, Paths};
use Postino\Generator\ClientGenerator;
use Postino\Loader\FileCacheLoader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fixtures\FakeContainer;

test('does nothing outside production, where the caches are disabled', function () {
    $directory = sys_get_temp_dir() . '/piccolo-cache-' . bin2hex(random_bytes(4));
    mkdir($directory);
    touch($directory . '/routes.cache.php');

    $tester = new CommandTester(new CacheWarmupCommand(
        Environment::Development,
        new CacheClearCommand($directory),
        new FakeContainer()
    ));

    expect($tester->execute([]))->toBe(Command::SUCCESS)
        ->and(preg_replace('/\s+/', ' ', $tester->getDisplay()))->toContain('only enabled in production')
        ->and(file_exists($directory . '/routes.cache.php'))->toBeTrue();

    unlink($directory . '/routes.cache.php');
    rmdir($directory);
});

test('generates in production the caches of the routes, and the HTTP clients where the loader of Postino looks for them', function () {
    $root = sys_get_temp_dir() . '/piccolo-app-' . bin2hex(random_bytes(4));
    foreach (['config', 'src', 'storage/cache'] as $directory) {
        mkdir($root . '/' . $directory, recursive: true);
    }

    file_put_contents($root . '/config/configuration.php', <<<'PHP'
        <?php return new Borsch\Config\Config(['APP_ENV' => 'production', 'LOG_STREAM' => 'php://memory']);
        PHP);
    copy(fixtureApp() . '/config/routes.php', $root . '/config/routes.php');
    file_put_contents($root . '/src/WarmupApiInterface.php', <<<'PHP'
        <?php
        interface WarmupApiInterface
        {
            #[Postino\Attribute\Get('/items')]
            public function all(): array;
        }
        PHP);
    require $root . '/src/WarmupApiInterface.php';

    $timezone = date_default_timezone_get();
    $displayErrors = ini_get('display_errors');

    try {
        $tester = command($root, 'cache:warmup');
        $client = new FileCacheLoader(cache_path('postino'))->fileFor(new ClientGenerator()->className('WarmupApiInterface'));

        expect($tester->execute([]))->toBe(Command::SUCCESS)
            ->and(display($tester))->toContain('1 HTTP client(s) generated.')
            ->and($root . '/storage/cache/routes.cache.php')->toBeFile()
            ->and($client)->toBeFile();
    } finally {
        new CommandTester(new CacheClearCommand($root . '/storage/cache'))->execute([]);
        array_map(unlink(...), glob($root . '/{config,src}/*.php', GLOB_BRACE));
        foreach (['config', 'src', 'storage/cache', 'storage', ''] as $directory) {
            rmdir($root . '/' . $directory);
        }

        date_default_timezone_set($timezone);
        ini_set('display_errors', $displayErrors);
        Paths::setCurrent(new Paths(dirname(__DIR__, 3)));
    }
});
