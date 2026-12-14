<?php

use App\Exceptions\AsistenciaQrException;
use App\Exceptions\MatriculaHorarioConflictException;
use App\Exceptions\ObjectStorageException;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\LogApiRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('notificaciones:purge-expired-anuncios')
            ->dailyAt('00:00')
            ->timezone('America/Lima');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['usuario.activo' => EnsureUserIsActive::class]);
        $middleware->prependToGroup('api', LogApiRequest::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthorizationException $exception, Request $request) {
            if ($request->is('api/*')) {
                $message = $exception->getMessage();
                if ($message === '' || $message === 'This action is unauthorized.') {
                    $message = 'No tiene permiso para realizar esta acción.';
                }

                return ApiResponse::error('FORBIDDEN', $message, 403);
            }
        });
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('UNAUTHENTICATED', 'Autenticación requerida.', 401);
            }
        });
        $exceptions->render(function (AsistenciaQrException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status);
            }
        });
        $exceptions->render(function (MatriculaHorarioConflictException $exception, Request $request) {
            if ($request->is('api/*')) {
                $extra = [];
                if (is_array($exception->conflictoHorario) && $exception->conflictoHorario !== []) {
                    $extra['conflicto_horario'] = $exception->conflictoHorario;
                }

                return ApiResponse::error(
                    MatriculaHorarioConflictException::CODE,
                    MatriculaHorarioConflictException::USER_MESSAGE,
                    422,
                    $exception->errors(),
                    $extra,
                );
            }
        });
        $exceptions->render(function (ObjectStorageException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error(
                    ObjectStorageException::CODE,
                    $exception->getMessage(),
                    ObjectStorageException::STATUS,
                );
            }
        });
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('VALIDATION_ERROR', 'Los datos enviados no son válidos.', 422, $exception->errors());
            }
        });
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('HTTP_ERROR', $exception->getMessage() ?: 'La solicitud no puede procesarse.', $exception->getStatusCode());
            }
        });
    })->create();
