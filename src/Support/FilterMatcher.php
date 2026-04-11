<?php

namespace Perfbase\Slim\Support;

class FilterMatcher
{
    /**
     * @param array<int, string> $components
     * @param array<int, string> $filters
     */
    public static function matches(array $components, array $filters): bool
    {
        foreach ($filters as $filter) {
            if ($filter === '*' || $filter === '.*') {
                return true;
            }

            if (self::isRegexPattern($filter)) {
                foreach ($components as $component) {
                    if (self::safeRegexMatch($filter, $component)) {
                        return true;
                    }
                }

                continue;
            }

            foreach ($components as $component) {
                if (fnmatch($filter, $component)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $components
     * @param array<int, string> $include
     * @param array<int, string> $exclude
     */
    public static function passesFilters(array $components, array $include, array $exclude): bool
    {
        if ($include === [] || !self::matches($components, $include)) {
            return false;
        }

        if ($exclude !== [] && self::matches($components, $exclude)) {
            return false;
        }

        return true;
    }

    private static function isRegexPattern(string $filter): bool
    {
        return preg_match('/^\/(?:\\\\.|[^\/\\\\])*\/[A-Za-z]*$/', $filter) === 1;
    }

    private static function safeRegexMatch(string $pattern, string $value): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return preg_match($pattern, $value) === 1;
        } finally {
            restore_error_handler();
        }
    }
}
