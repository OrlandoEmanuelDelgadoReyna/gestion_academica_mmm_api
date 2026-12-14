<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LogApiRequest;
use App\Models\Curso;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Monolog\Handler\StreamHandler;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ApiRequestLogTest extends TestCase
{
    /** @var list<MessageLogged> */
    private array $apiLogs = [];

    private Usuario $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'logging.api_channel' => 'api_test',
            'logging.channels.api_test' => [
                'driver' => 'monolog',
                'level' => 'debug',
                'handler' => StreamHandler::class,
                'handler_with' => [
                    'stream' => 'php://memory',
                ],
            ],
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            if ($event->message === 'api.request') {
                $this->apiLogs[] = $event;
            }
        });

        $this->seed(\Database\Seeders\InstitutionalCatalogSeeder::class);
        $this->admin = Usuario::query()->where('nombre_usuario', 'admin')->firstOrFail();
    }

    public function test_successful_login_is_logged_without_credentials_or_token(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nombre_usuario' => 'admin',
            'contrasena' => 'Admin123*',
            'nombre_dispositivo' => 'flutter',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'usuario']);

        $context = $this->onlyApiLog();
        $this->assertSame('info', $this->apiLogs[0]->level);
        $this->assertSame('login_exitoso', $context['evento']);
        $this->assertSame('POST', $context['method']);
        $this->assertSame('api/v1/login', $context['path']);
        $this->assertSame('api/v1/login', $context['route']);
        $this->assertSame(200, $context['status']);
        $this->assertIsInt($context['duration_ms']);
        $this->assertNull($context['usuario_id']);
        $this->assertLogHasNoSecrets($context, (string) $response->json('token'));
    }

    public function test_failed_login_is_logged_without_the_password(): void
    {
        $this->postJson('/api/v1/login', [
            'nombre_usuario' => 'admin',
            'contrasena' => 'clave-incorrecta',
        ])->assertUnauthorized();

        $context = $this->onlyApiLog();
        $this->assertSame('warning', $this->apiLogs[0]->level);
        $this->assertSame('login_fallido', $context['evento']);
        $this->assertSame('api/v1/login', $context['path']);
        $this->assertSame(401, $context['status']);
        $this->assertLogHasNoSecrets($context, 'clave-incorrecta');
    }

    public function test_invalid_login_payload_is_logged_as_failure(): void
    {
        $this->postJson('/api/v1/login', [
            'contrasena' => 'Admin123*',
        ])->assertUnprocessable();

        $context = $this->onlyApiLog();
        $this->assertSame('login_fallido', $context['evento']);
        $this->assertSame(422, $context['status']);
        $this->assertSame('warning', $this->apiLogs[0]->level);
        $this->assertLogHasNoSecrets($context, 'Admin123*');
    }

    public function test_course_read_create_and_update_use_the_laravel_route(): void
    {
        $iglesiaId = $this->admin->miembro->iglesia_id;

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/cursos?busqueda=Juan+Perez')->assertOk();

        $consulta = $this->onlyApiLog();
        $this->assertSame('consulta', $consulta['evento']);
        $this->assertSame('GET', $consulta['method']);
        $this->assertSame('api/v1/cursos', $consulta['path']);
        $this->assertSame('api/v1/cursos', $consulta['route']);
        $this->assertSame(200, $consulta['status']);
        $this->assertSame($this->admin->id, $consulta['usuario_id']);
        $this->assertLogHasNoSecrets($consulta, 'Juan');
        $this->apiLogs = [];

        $created = $this->postJson('/api/v1/cursos', [
            'iglesia_id' => $iglesiaId,
            'codigo' => 'LOG-101',
            'nombre' => 'Curso de prueba',
            'activo' => true,
        ])->assertCreated();

        $registro = $this->onlyApiLog();
        $this->assertSame('registro', $registro['evento']);
        $this->assertSame('POST', $registro['method']);
        $this->assertSame('api/v1/cursos', $registro['path']);
        $this->assertSame(201, $registro['status']);
        $this->assertLogHasNoSecrets($registro, 'Curso de prueba');
        $this->apiLogs = [];

        $cursoId = $created->json('data.id');
        $this->putJson("/api/v1/cursos/{$cursoId}", [
            'nombre' => 'Curso actualizado',
        ])->assertOk()
            ->assertJsonPath('data.nombre', 'Curso actualizado');

        $actualizacion = $this->onlyApiLog();
        $this->assertSame('actualizacion', $actualizacion['evento']);
        $this->assertSame('PUT', $actualizacion['method']);
        $this->assertSame("api/v1/cursos/{$cursoId}", $actualizacion['path']);
        $this->assertSame('api/v1/cursos/{curso}', $actualizacion['route']);
        $this->assertSame(200, $actualizacion['status']);
        $this->assertStringNotContainsString('index.php', (string) json_encode($actualizacion));
    }

    public function test_logout_is_logged_without_the_token(): void
    {
        $token = $this->postJson('/api/v1/login', [
            'nombre_usuario' => 'admin',
            'contrasena' => 'Admin123*',
        ])->assertOk()->json('token');
        $this->apiLogs = [];

        $this->withToken($token)->postJson('/api/v1/logout')->assertNoContent();

        $context = $this->onlyApiLog();
        $this->assertSame('cierre_sesion', $context['evento']);
        $this->assertSame('api/v1/logout', $context['path']);
        $this->assertSame(204, $context['status']);
        $this->assertSame('info', $this->apiLogs[0]->level);
        $this->assertLogHasNoSecrets($context, (string) $token);
    }

    public function test_unauthenticated_api_call_is_logged_once(): void
    {
        $this->getJson('/api/v1/cursos')->assertUnauthorized();

        $context = $this->onlyApiLog();
        $this->assertSame('consulta', $context['evento']);
        $this->assertSame(401, $context['status']);
        $this->assertSame('warning', $this->apiLogs[0]->level);
        $this->assertNull($context['usuario_id']);
    }

    public function test_profile_health_and_other_statuses_are_not_duplicated(): void
    {
        $this->get('/up')->assertOk();
        $this->assertSame([], $this->apiLogs);

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/me')->assertOk();
        $this->assertSame([], $this->apiLogs);

        $this->getJson('/api/v1/cursos/999999')->assertNotFound();
        $this->assertSame([], $this->apiLogs);
    }

    public function test_delete_and_server_error_do_not_record_the_body(): void
    {
        $request = Request::create('/api/v1/usuarios/9', 'DELETE');
        $route = new Route(['DELETE'], 'api/v1/usuarios/{usuario}', static fn () => 'ok');
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);
        $request->attributes->set('api_log_started_at', hrtime(true));

        $body = '{"token":"sanctum-plain-token","contrasena":"Admin123*","nombre":"Juan Perez"}';
        $response = new Response($body, 204);
        app(LogApiRequest::class)->terminate($request, $response);

        $this->assertSame($body, $response->getContent());
        $context = $this->onlyApiLog();
        $this->assertSame('eliminacion', $context['evento']);
        $this->assertSame('api/v1/usuarios/9', $context['path']);
        $this->assertSame('api/v1/usuarios/{usuario}', $context['route']);
        $this->assertSame(204, $context['status']);
        $this->assertLogHasNoSecrets($context, 'sanctum-plain-token');
        $this->apiLogs = [];

        $failed = Request::create('/api/v1/cursos', 'GET');
        $failedRoute = new Route(['GET'], 'api/v1/cursos', static fn () => 'ok');
        $failedRoute->bind($failed);
        $failed->setRouteResolver(static fn () => $failedRoute);
        $failed->attributes->set('api_log_started_at', hrtime(true));
        $error = new Response($body, 500);
        app(LogApiRequest::class)->terminate($failed, $error);

        $this->assertSame($body, $error->getContent());
        $errorLog = $this->onlyApiLog();
        $this->assertSame('error', $this->apiLogs[0]->level);
        $this->assertSame('consulta', $errorLog['evento']);
        $this->assertSame(500, $errorLog['status']);
        $this->assertLogHasNoSecrets($errorLog, 'Juan Perez');
    }

    public function test_existing_course_response_is_unchanged(): void
    {
        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $curso = Curso::query()->create([
            'iglesia_id' => $this->admin->miembro->iglesia_id,
            'codigo' => 'LOG-201',
            'nombre' => 'Hermenéutica',
            'activo' => true,
        ]);

        $this->getJson("/api/v1/cursos/{$curso->id}")
            ->assertOk()
            ->assertJsonPath('data.codigo', 'LOG-201')
            ->assertJsonPath('data.nombre', 'Hermenéutica');
    }

    /** @return array<string, mixed> */
    private function onlyApiLog(): array
    {
        $this->assertCount(1, $this->apiLogs);

        return $this->apiLogs[0]->context;
    }

    /** @param array<string, mixed> $context */
    private function assertLogHasNoSecrets(array $context, string $secret): void
    {
        $encoded = (string) json_encode($context);
        $this->assertStringNotContainsString($secret, $encoded);
        $this->assertStringNotContainsString('contrasena', $encoded);
        $this->assertStringNotContainsString('nombre_usuario', $encoded);
        $this->assertStringNotContainsString('Authorization', $encoded);
        $this->assertArrayNotHasKey('token', $context);
        $this->assertArrayNotHasKey('password', $context);
    }
}
