<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class SetAppLocale
{
    public const SUPPORTED_LOCALES = ['id', 'en'];

    public const SESSION_KEY = 'app_locale';

    public const SHARED_COOKIE_KEY = 'mukrim_lang';

    public const SHARED_ROOT_DOMAIN = 'mukrim.my.id';

    public static function sharedCookieDomain(Request $request): ?string
    {
        $host = strtolower((string) $request->getHost());

        if ($host === self::SHARED_ROOT_DOMAIN || str_ends_with($host, '.'.self::SHARED_ROOT_DOMAIN)) {
            return '.'.self::SHARED_ROOT_DOMAIN;
        }

        return null;
    }

    public static function queueLocaleCookie(Request $request, string $locale): void
    {
        $locale = in_array($locale, self::SUPPORTED_LOCALES, true) ? $locale : 'id';
        $minutes = 60 * 24 * 365;

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $locale);
        }

        Cookie::queue(cookie(
            self::SHARED_COOKIE_KEY,
            $locale,
            $minutes,
            '/',
            self::sharedCookieDomain($request),
            $request->isSecure(),
            false,
            false,
            'lax'
        ));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $queryLocale = strtolower((string) $request->query('lang', ''));

        if (in_array($queryLocale, self::SUPPORTED_LOCALES, true)) {
            $locale = $queryLocale;
            self::queueLocaleCookie($request, $locale);
        } else {
            $sharedCookie = strtolower((string) $request->cookie(self::SHARED_COOKIE_KEY, ''));
            $sessionLocale = $request->hasSession()
                ? strtolower((string) $request->session()->get(self::SESSION_KEY, ''))
                : '';

            if (in_array($sharedCookie, self::SUPPORTED_LOCALES, true)) {
                $locale = $sharedCookie;
            } elseif (in_array($sessionLocale, self::SUPPORTED_LOCALES, true)) {
                $locale = $sessionLocale;
            } else {
                $locale = 'id';
            }

            if ($request->hasSession()) {
                $request->session()->put(self::SESSION_KEY, $locale);
            }
        }

        App::setLocale($locale);

        return $next($request);
    }
}
