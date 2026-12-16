<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Walks every API route, so a new one cannot be left open by accident. */
class SecuritySweepTest extends TestCase
{
    private const PUBLIC = [
        'POST api/v1/auth/login',
        'POST api/v1/auth/forgot-password',
        'POST api/v1/auth/reset-password',
        'GET api/v1/branding',
        'GET api/v1/branding/logo',
    ];

    /** Routes any signed-in person may use; each limits its data to the caller. */
    private const ANY_USER = [
        'POST api/v1/auth/logout', 'GET api/v1/auth/me', 'PUT api/v1/auth/password', 'PUT api/v1/auth/profile',
        'GET api/v1/dashboard', 'GET api/v1/work-queue', 'GET api/v1/employee-lookups', 'GET api/v1/me/employee',
        'GET api/v1/document-categories', 'GET api/v1/leave-types', 'GET api/v1/public-holidays',
        'GET api/v1/leave-settings', 'GET api/v1/leave-balances', 'GET api/v1/leaves', 'POST api/v1/leaves',
        'GET api/v1/leaves/pending-count', 'POST api/v1/leaves/preview',
        // Scoped to the caller's own exit and those of people they supervise or head.
        'GET api/v1/offboarding', 'GET api/v1/offboarding/mine',
        'GET api/v1/notifications', 'GET api/v1/notifications/unread-count', 'POST api/v1/notifications/read-all',
        'GET api/v1/notification-preferences', 'PUT api/v1/notification-preferences',
        'GET api/v1/recruitment/interviews', 'GET api/v1/onboarding/mine', 'GET api/v1/onboarding/tasks',
        'GET api/v1/onboarding/self',
        'GET api/v1/hr-requests', 'POST api/v1/hr-requests', 'GET api/v1/announcements', 'GET api/v1/reports',
        'GET api/v1/contracts', 'GET api/v1/performance/scale', 'GET api/v1/performance/cycles',
        'GET api/v1/performance/targets', 'GET api/v1/performance/reviews',
        // Own training only, sent for HR to verify.
        'GET api/v1/training-records', 'POST api/v1/training-records',
    ];

    /** @return list<array{0: string, 1: string}> method and path */
    private function routes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (ApiRoute $r) => str_starts_with($r->uri(), 'api/v1/'))
            ->flatMap(fn (ApiRoute $r) => collect($r->methods())->reject(fn ($m) => $m === 'HEAD')
                ->map(fn ($m) => [$m, $r->uri()]))
            ->values()->all();
    }

    private function url(string $uri): string
    {
        $named = strtr($uri, [
            '{notification}' => '00000000-0000-0000-0000-000000000000',
            '{report}' => 'employees',
            '{which}' => 'attachment',
        ]);

        // Every other placeholder is a record number that does not exist.
        return '/'.preg_replace('/\{[^}]+\}/', '999999', $named);
    }

    public function test_every_route_except_sign_in_requires_authentication(): void
    {
        foreach ($this->routes() as [$method, $uri]) {
            if (in_array("{$method} {$uri}", self::PUBLIC, true)) {
                continue;
            }

            $this->assertSame(401, $this->json($method, $this->url($uri))->status(), "{$method} {$uri}");
        }
    }

    public function test_an_account_with_no_role_duties_cannot_use_management_routes(): void
    {
        $this->actingAs($this->userWithRole(RoleName::Employee));
        $checked = 0;

        foreach ($this->routes() as [$method, $uri]) {
            $name = "{$method} {$uri}";

            if (in_array($name, [...self::PUBLIC, ...self::ANY_USER], true)) {
                continue;
            }

            $this->app['cache']->flush(); // rate limits are not under test
            $status = $this->json($method, $this->url($uri))->status();
            // Never a success, a validation answer (checks ran too early) or a crash.
            $this->assertContains($status, [403, 404], "{$name} answered {$status}");
            $checked++;
        }

        $this->assertGreaterThan(80, $checked);
    }
}
