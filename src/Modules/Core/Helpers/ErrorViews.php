<?php

namespace RefinedDigital\CMS\Modules\Core\Helpers;

use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ErrorViews
{
    protected string $publicViewPath = 'core::errors.front-end';
    protected string $adminViewPath = 'core::errors.admin';

    public function register(Exceptions $exceptions) {
        $exceptions->render(fn (Throwable $exception, $request) => $this->render($exception, $request));
    }

    /**
     * Renders any error inside the site's page shell (or the admin's, for a signed in user).
     * Returns null to hand the error back to laravel: json requests, validation and auth
     * redirects, debug mode for real exceptions, or when the shell itself can't render.
     */
    public function render(Throwable $exception, Request $request)
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return null;
        }

        if ($exception instanceof HttpExceptionInterface) {
            $statusCode = $exception->getStatusCode();
        } elseif (config('app.debug')
            || $exception instanceof ValidationException
            || $exception instanceof AuthenticationException
            || $exception instanceof HttpResponseException
        ) {
            return null;
        } else {
            $statusCode = 500;
        }

        // a 405 or a /storage 404 fails outside the web middleware, and a form in the shell needs its session
        // and $errors. this session is empty and never saved
        if (!$request->hasSession()) {
            $request->setLaravelSession(app('session.store'));
            view()->share('errors', new ViewErrorBag());
        }

        $view = $this->findView($request, $statusCode);
        if (!view()->exists($view)) {
            $view = $this->findView($request, 'error');
        }

        try {
            return response()->view($view, [
                'exception' => $exception,
                'statusCode' => $statusCode,
                'title' => Response::$statusTexts[$statusCode] ?? 'Error',
                'message' => $statusCode >= 500
                    ? 'Whoops, looks like something went wrong.'
                    : 'Sorry, that request could not be completed.',
            ], $statusCode, $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []);
        } catch (Throwable $renderError) {
            // e.g. the database is down and the shell needs it: laravel's plain page is better than nothing
            report($renderError);

            return null;
        }
    }

    public function findView(Request $request, int|string $statusCode): string
    {
        // the admin layout needs a signed in user, so guests get the site's own error page
        $path = $request->is('refined/*') && auth()->check() ? $this->adminViewPath : $this->publicViewPath;

        return $path.'.'.$statusCode;
    }

    /**
     * Renders the error through the site's Content block so it is styled like
     * body copy on a normal page, falling back to a plain heading and paragraph.
     */
    public function pageContent(Page404 $page, string $message): string
    {
        $body = '<p>'.e($message).'</p>';
        $class = 'App\\RefinedCMS\\Content\\Blocks\\Content\\Content';
        $template = 'content::Content.Views.content';

        if (!class_exists($class) || !view()->exists($template)) {
            return '<h1>'.e($page->title).'</h1>'.$body;
        }

        // the block view may read any of its fields, so start them all empty
        $content = new \stdClass();
        foreach ((new $class())->getFields() as $field) {
            $content->{Str::snake($field['field'])} = null;
        }
        $content->heading = e($page->title);
        $content->content = $body;

        // the error heading claims the h1
        format()->resetHeadingTag();

        return view($template, [
            'page' => $page,
            'content' => $content,
            'index' => 0,
            'classes' => ['page__block', 'page__block--content'],
            'colours' => [],
            'colourStyles' => '',
        ])->render();
    }
}
