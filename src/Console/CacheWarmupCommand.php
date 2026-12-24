<?php declare(strict_types=1);

namespace Piccolo\Console;

use Piccolo\{Application, ConfigFile, Environment};
use Mezzio\Router\RouterInterface;
use Postino\Generator\Compiler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{ArrayInput, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * CacheWarmupCommand
 *
 * Regenerates the caches enabled in production (the route definitions read from the handler attributes, and the
 * FastRoute dispatch data), to be run on each deployment: the routes are then never scanned nor compiled by a request,
 * and the cache directory can be read-only.
 *
 * When Postino (debuss-a/postino) is installed, the classes of the HTTP client interfaces found in `src/` are generated
 * too, in `storage/cache/postino`: give this directory to its FileCacheLoader, cache_path('postino').
 *
 * The services are resolved from the container once the previous caches are removed, as the router loads its cache
 * when it is created.
 */
#[AsCommand(name: 'cache:warmup', description: 'Regenerates the production caches (routes, HTTP clients)')]
class CacheWarmupCommand extends Command
{

    public function __construct(
        private readonly Environment $environment,
        private readonly CacheClearCommand $cacheClear,
        private readonly ContainerInterface $container
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->environment->isProduction()) {
            $io->note('The caches are only enabled in production (APP_ENV=production), there is nothing to warm up.');

            return Command::SUCCESS;
        }

        $this->cacheClear->run(new ArrayInput([]), $output);

        // Registering the routes generates the cache of the route definitions (see config/routes.php), then the first
        // match compiles them for FastRoute, which writes its own cache.
        $application = $this->container->get(Application::class);
        ConfigFile::closure(config_path('routes.php'))($application, $this->container);

        $request = $this->container->get(ServerRequestFactoryInterface::class)->createServerRequest('GET', '/');
        $this->container->get(RouterInterface::class)->match($request);

        $this->generateHttpClients($io);

        $io->success('The caches have been warmed up.');

        return Command::SUCCESS;
    }

    /**
     * Postino is optional: without it, there is nothing to generate.
     */
    private function generateHttpClients(SymfonyStyle $io): void
    {
        if (!class_exists(Compiler::class) || !is_dir(source_path())) {
            return;
        }

        $clients = new Compiler()->compile([source_path()], cache_path('postino'));

        $io->writeln(sprintf(' %d HTTP client(s) generated.', count($clients)));
    }
}
