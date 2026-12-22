<?php

declare(strict_types=1);

namespace Modules\Settings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Settings\Support\EmailConfiguration;
use Symfony\Component\HttpFoundation\Response;

class ApplyEmailSettings
{
    public function __construct(private readonly EmailConfiguration $configuration) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->configuration->run(fn () => $next($request), $request->attributes->get('settings.table_exists'));
    }
}
