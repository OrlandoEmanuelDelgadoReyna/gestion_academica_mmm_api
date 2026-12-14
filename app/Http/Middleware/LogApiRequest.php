<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** One access line per API request, without bodies, tokens, or personal data. */
final class LogApiRequest
{
    private const SUCCESS = [200, 201, 204];

    private const CLIENT_ERROR = [401, 403, 422];

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('api_log_started_at', hrtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $this->shouldLog($request, $response)) {
            return;
        }

        $status = $response->getStatusCode();
        $started = $request->attributes->get('api_log_started_at');
        $duration = is_int($started) ? (int) round((hrtime(true) - $started) / 1_000_000) : null;

        Log::channel((string) config('logging.api_channel', 'stderr'))->log(
            $this->level($status),
            'api.request',
            [
                'evento' => $this->evento($request, $status),
                'method' => $request->getMethod(),
                'path' => $request->path(),
                'route' => $request->route()?->uri(),
                'status' => $status,
                'duration_ms' => $duration,
                'usuario_id' => $this->usuarioId($request),
            ],
        );
    }

    private function shouldLog(Request $request, Response $response): bool
    {
        if (! $request->is('api/*') || $request->isMethod('OPTIONS')) {
            return false;
        }

        if (preg_match('/\.(?:css|js|png|jpe?g|gif|ico|svg|webp|map|txt)$/i', $request->path()) === 1) {
            return false;
        }

        $status = $response->getStatusCode();
        if ($this->isLogin($request) && $status === 429) {
            return true;
        }

        if (! in_array($status, [...self::SUCCESS, ...self::CLIENT_ERROR, 500], true)) {
            return false;
        }

        if (in_array($status, self::SUCCESS, true) && $this->isQuietRead($request)) {
            return false;
        }

        return true;
    }

    private function isLogin(Request $request): bool
    {
        return $request->isMethod('POST') && $request->path() === 'api/v1/login';
    }

    private function isQuietRead(Request $request): bool
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return false;
        }

        return in_array($request->path(), [
            'api/v1/me',
            'api/v1/notificaciones/no-leidas/count',
        ], true);
    }

    private function level(int $status): string
    {
        return match (true) {
            $status >= 500 => 'error',
            in_array($status, [...self::CLIENT_ERROR, 429], true) => 'warning',
            default => 'info',
        };
    }

    private function evento(Request $request, int $status): string
    {
        if ($this->isLogin($request)) {
            return $status === 200 ? 'login_exitoso' : 'login_fallido';
        }

        if ($request->isMethod('POST') && $request->path() === 'api/v1/logout') {
            return 'cierre_sesion';
        }

        return match ($request->getMethod()) {
            'POST' => 'registro',
            'PUT', 'PATCH' => 'actualizacion',
            'DELETE' => 'eliminacion',
            default => 'consulta',
        };
    }

    private function usuarioId(Request $request): ?int
    {
        $id = $request->user()?->getAuthIdentifier();
        if (is_int($id)) {
            return $id;
        }

        if (is_string($id) && ctype_digit($id)) {
            return (int) $id;
        }

        return null;
    }
}
