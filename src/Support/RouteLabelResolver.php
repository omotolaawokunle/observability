<?php

declare(strict_types=1);

namespace Lectern\Observability\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

final class RouteLabelResolver
{
    public function resolve(Request $request): string
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return '_unmatched';
        }

        $name = $route->getName();

        // When routes are cached, Laravel names each unnamed route "generated::<random>", and the random
        // part changes on every deploy. Use the route's URI for those, so the label stays the same.
        if (is_string($name) && $name !== '' && ! str_starts_with($name, 'generated::')) {
            return $name;
        }

        $uri = $route->uri();

        if ($uri !== '') {
            return $uri;
        }

        return '_unmatched';
    }
}
