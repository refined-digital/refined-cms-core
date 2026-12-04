<?php

namespace RefinedDigital\CMS\Modules\Core\Providers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\AliasLoader;
use RefinedDigital\CMS\Commands\ConvertCpanel;
use RefinedDigital\CMS\Commands\CreateContentBlock;
use RefinedDigital\CMS\Commands\CreateModule;
use RefinedDigital\CMS\Commands\ConvertFormSchema;
use RefinedDigital\CMS\Commands\InstallCMS;
use RefinedDigital\CMS\Commands\InstallDatabase;
use RefinedDigital\CMS\Commands\InstallSymLink;
use RefinedDigital\CMS\Commands\ReprocessVideos;
use RefinedDigital\CMS\Modules\Core\Aggregates\AssetAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\FormBuilderIntegrationAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\ContentAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\CustomModuleAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\SitemapXMLAggregate;
use RefinedDigital\CMS\Modules\Core\Exceptions\Handler;
use RefinedDigital\CMS\Modules\Core\Exceptions\RegisterErrorViews;
use RefinedDigital\CMS\Modules\Core\Http\Middleware\Admin;
use RefinedDigital\CMS\Modules\Core\Http\Middleware\InjectTenantParameter;
use RefinedDigital\CMS\Modules\Core\Http\Middleware\UserLevel;
use RefinedDigital\CMS\Modules\Core\Http\ResourceRegistrar;
use RefinedDigital\CMS\Modules\Core\Aggregates\CustomModuleRouteAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\PackageAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\PaymentGatewayAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\PublicRouteAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\FrontEndPublicRouteAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\RouteAggregate;
use RefinedDigital\CMS\Modules\Core\Aggregates\ModuleAggregate;
use RefinedDigital\CMS\Modules\Core\Routing\CustomUrlGenerator;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use RefinedDigital\CMS\Commands\InstallPageCache;
use RefinedDigital\CMS\Commands\WarmPageCache;
use RefinedDigital\CMS\Modules\Core\Classes\PageCache;
use RefinedDigital\CMS\Modules\Core\Http\Middleware\CachePage;
use RefinedDigital\CMS\Modules\Core\Http\Middleware\FlashCookie;
use Silber\PageCache\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Validator;


class CMSServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */

    public function boot(Router $router)
    {
        Schema::defaultStringLength(191);

        view()->addNamespace('core', [
            base_path('/resources/views'),
            __DIR__.'/../Resources/views',
        ]);

        view()->composer(
			'core::layouts.master', 'RefinedDigital\CMS\Modules\Core\Http\ViewComposers\MenuComposer'
        );

        $this->publishes([
            __DIR__.'/../Config/rich-editor.php' => config_path('rich-editor.php'),
        ], 'rich-editor');
        $this->publishes([
            __DIR__.'/../Config/searchable-models.php' => config_path('searchable-models.php'),
        ], 'searchable-models');
        $this->publishes([
            __DIR__.'/../Config/colour-set.php' => config_path('colour-set.php'),
        ], 'colour-set');

        Validator::extend('not0', function($attribute, $value) {
            return $value > '0';
        });

        Validator::extend('emails', function($attribute, $value) {
            $rules = [
                'email' => 'email',
            ];
            $emails = explode(',', $value);
            foreach ($emails as $email) {
                $data = [
                    'email' => trim($email)
                ];
                $validator = Validator::make($data, $rules);
                if ($validator->fails()) {
                    return false;
                }
            }
            return true;
        });

        // load in the routes
        $this->loadRoutesFrom(__DIR__.'/../Http/Routes/api.php');
        $this->loadRoutesFrom(__DIR__.'/../Http/Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Http/Routes/channels.php');
        $this->loadRoutesFrom(__DIR__.'/../Http/Routes/auth.php');

        // load in the option for assets
        $this->publishes([
            __DIR__.'/../../../../assets' => public_path('vendor/refined/core')
        ], 'public');

        if ($this->app->runningInConsole()) {

            $this->commands([
                CreateModule::class,
                CreateContentBlock::class,
                ConvertFormSchema::class,
                ReprocessVideos::class,
                InstallPageCache::class,
                WarmPageCache::class,
            ]);

            $publicPathDir = explode('/', public_path());
            $publicPath = $publicPathDir[sizeof($publicPathDir)-1];
            if ($publicPath === 'public') {
              $this->commands([
                ConvertCpanel::class
              ]);
            }

            if (env('APP_NAME') == 'Laravel') {
                $this->commands([
                    InstallCMS::class
                ]);
            }

            try {
                if (
                    env('DB_DATABASE') == 'homestead' ||
                    (\DB::connection()->getDatabaseName() && !\Schema::hasTable('users'))
                ) {
                    $this->commands([
                        InstallDatabase::class
                    ]);
                }
            } catch (\Exception $e) {}

            if (!is_dir(public_path('vendor/refined/core'))) {
                $this->commands([
                    InstallSymLink::class
                ]);
            }
        }

        // register the custom middleware
        $router->aliasMiddleware('userLevel', UserLevel::class);
        $router->aliasMiddleware('admin', Admin::class);

        // bound in boot, not register, so it wins over silber's own provider whatever the load order
        $this->app->singleton(Cache::class, fn ($app) => (new PageCache($app->make('files')))->setContainer($app));

        if (config('pages.page_cache.enabled')) {
            // apache only checks these cookies exist, so they don't need encrypting
            EncryptCookies::except(['refined_admin', 'refined_flash']);

            Event::listen(Login::class, fn () => Cookie::queue('refined_admin', '1', 60 * 24 * 30));
            Event::listen(Logout::class, fn () => Cookie::queue(Cookie::forget('refined_admin')));

            $router->pushMiddlewareToGroup('web', FlashCookie::class);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $frequency = config('pages.page_cache.refresh');
                if ($frequency && CachePage::rulesInstalled()) {
                    $schedule->command('refinedCMS:page-cache-warm --clear')->{$frequency}()->withoutOverlapping();
                }
            });
        }

        // themed error pages for every site, without needing refinedErrorHandler()->register() in bootstrap/app.php
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (method_exists($handler, 'renderable')) {
                $handler->renderable(fn (HttpException $exception, $request) => refinedErrorHandler()->render($exception, $request));
            }
        });

        // cached pages are rendered views pointing at hashed build assets, and every deploy already runs view:clear
        Event::listen(CommandFinished::class, function (CommandFinished $event) {
            if (in_array($event->command, ['view:clear', 'optimize:clear'])) {
                app(Cache::class)->clear();
            }
        });

        // add the custom blade directives
        \Blade::directive('svg', function($expression) {
            $search = ["'", '.svg'];
            $replace = ['', ''];
            $path = str_replace($search, $replace, $expression);
            $path = 'svg/'.$path.'.svg';
            try {
                return file_get_contents(resource_path($path));
             } catch (\Exception $e) {
                 return 'File not found: '. $expression;
            }
        });
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // override the route registrar
        $registrar = new ResourceRegistrar($this->app['router']);
        $this->app->bind('Illuminate\Routing\ResourceRegistrar', function () use ($registrar) {
            return $registrar;
        });

        // load in the helpers
        $this->app->singleton(RouteAggregate::class);
        $this->app->singleton(CustomModuleRouteAggregate::class);
        $this->app->singleton(PublicRouteAggregate::class);
        $this->app->singleton(FrontEndPublicRouteAggregate::class);
        $this->app->singleton(ModuleAggregate::class);
        $this->app->singleton(PackageAggregate::class);
        $this->app->singleton(PaymentGatewayAggregate::class);
        $this->app->singleton(FormBuilderIntegrationAggregate::class);
        $this->app->singleton(AssetAggregate::class);
        $this->app->singleton(CustomModuleAggregate::class);
        $this->app->singleton(SitemapXMLAggregate::class);
        $this->app->singleton(ContentAggregate::class);

        // load in the modules
        $this->mergeConfigFrom(__DIR__.'/../../../../config/modules.php', 'modules');
        $loader = AliasLoader::getInstance();

        $modules = config('modules');
        if (is_array($modules) && sizeof($modules)) {
            foreach($modules as $module) {
                if (isset($module['Provider']) && $module['Provider']) {
                    $this->app->register($module['Provider']);
                }

                if (isset($module['Aliases']) && sizeof($module['Aliases'])) {
                    foreach($module['Aliases'] as $alias) {
                        $loader->alias($alias['name'], $alias['path']);
                    }
                }
            }
        }

        $this->mergeConfigFrom(__DIR__.'/../Config/rich-editor.php', 'rich-editor');
        // a list, so a merge would append the default to the site's own models instead of letting the site replace it
        if (! config()->has('searchable-models')) {
            config(['searchable-models' => require __DIR__.'/../Config/searchable-models.php']);
        }
        $this->mergeConfigFrom(__DIR__.'/../Config/colour-set.php', 'colour-set');

        // welcome emails for new users share the reset token table but last 7 days,
        // only reachable through a signed link (see NewPasswordController)
        config(['auth.passwords.invites' => array_merge(
            config('auth.passwords.users', []),
            ['expire' => 60 * 24 * 7]
        )]);

        // add the custom url generator if multi tenancy
        if (help()->isMultiTenancy()) {
            $this->app->extend('url', function ($service, $app) {
                return new CustomUrlGenerator(
                    $app['router']->getRoutes(),
                    $app['request']
                );
            });
        }
    }
}
