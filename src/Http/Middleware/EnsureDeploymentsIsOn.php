<?php

declare(strict_types=1);

namespace Capell\Deployments\Http\Middleware;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Http\Middleware\EnsureInstalledRuntimeAvailable;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Deployments\Providers\DeploymentsServiceProvider;
use Closure;
use Illuminate\Foundation\Console\RouteCacheCommand;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Stands in front of every Deployments address that `route:cache` saves. The saved file is read by every later request and
 * by every server it is copied to, whatever the extension's state was, or whether the database could be read, when it was
 * written. So the addresses are always in it, and this asks for the state of now.
 *
 * Each package with public addresses has its own copy, because no package may need another one to be on disk.
 */
final readonly class EnsureDeploymentsIsOn
{
    public function __construct(private Router $router, private InstalledRuntimeLifecycle $lifecycle) {}

    /** Whether the application is being booted by `route:cache`, on the command line or inside a request. */
    public static function routesAreBeingSaved(): bool
    {
        return class_exists(RouteCacheCommand::class, false)
            && in_array(RouteCacheCommand::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true);
    }

    /** @param Closure(): void $routes */
    public static function guard(Router $router, Closure $routes): void
    {
        $router->group(['middleware' => [self::class, EnsureInstalledRuntimeAvailable::class . ':' . DeploymentsServiceProvider::$packageName]], $routes);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isOff()) {
            $this->refuseAsUnknownAddress($request);
        }

        return $next($request);
    }

    /** Off only when the site's records say so. When they cannot be read, a payment or a message must not be turned away for good. */
    private function isOff(): bool
    {
        return ! CapellCore::isPackageEnabled(DeploymentsServiceProvider::$packageName)
            && ! $this->lifecycle->packageFailed(DeploymentsServiceProvider::$packageName)
            && ! CapellCore::getExtensionRecordsReadFailure() instanceof Throwable;
    }

    private function refuseAsUnknownAddress(Request $request): never
    {
        $unknown = '/' . Str::uuid()->toString();

        try {
            // The page route of a site takes a GET of any address, so other methods get a 405 there and a 404 elsewhere.
            $this->router->getRoutes()->match(Request::create($request->getSchemeAndHttpHost() . $unknown, $request->method()));
        } catch (MethodNotAllowedHttpException $exception) {
            throw new MethodNotAllowedHttpException(
                explode(', ', (string) ($exception->getHeaders()['Allow'] ?? '')),
                str_replace(ltrim($unknown, '/'), $request->path(), $exception->getMessage()),
                headers: ['Cache-Control' => 'no-store'],
            );
        } catch (NotFoundHttpException) {
            // Said below, about the address that was asked for.
        }

        throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()), headers: ['Cache-Control' => 'no-store']);
    }
}
