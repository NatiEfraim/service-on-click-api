<?php

namespace Tests\Feature;

use App\Http\Middleware\ApplyViewAs;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ViewAs;
use Illuminate\Http\Request;
use Mockery;

class ViewAsLegacyHatchReadOnlyTest extends ManagementTestCase
{
    public function test_all_legacy_get_and_head_hatch_operations_are_blocked_before_the_handler(): void
    {
        config(['services.view_as.enabled' => true]);
        $this->actingAs(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail());
        foreach (['GET', 'HEAD'] as $method) {
            foreach (['export-booking-status', 'export-users', 'export-system-references', 'export-org', 'import-booking-json', 'import-application-log-json', 'import-files'] as $operation) {
                $request = Request::create('/api/bookings-super-admin-management/digital-hatch/' . $operation, $method);
                $request->headers->set(ViewAs::HEADER, 'role=approver;types=1');
                $response = app(ApplyViewAs::class)->handle($request, function () {
                    $this->fail('No real hatch controller or import/export may run.');
                });
                $this->assertSame(423, $response->getStatusCode(), $method . ' ' . $operation);
                $this->assertSame(ViewAs::READ_ONLY, json_decode($response->getContent(), true)['code']);
            }
        }
    }

    public function test_normal_reads_and_preflight_remain_usable(): void
    {
        config(['services.view_as.enabled' => true]);
        $this->actingAs(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail());
        $audit = Mockery::mock(AuditService::class);
        $audit->shouldReceive('record')->zeroOrMoreTimes()->andReturn(new \App\Models\AuditLog());
        $this->app->instance(AuditService::class, $audit);
        foreach ([['GET', '/api/bookings-approver-management/bookings'], ['HEAD', '/api/bookings-super-admin-management/application-sync/bookings'], ['OPTIONS', '/api/bookings-super-admin-management/digital-hatch/import-files']] as [$method, $path]) {
            $request = Request::create($path, $method);
            $request->headers->set(ViewAs::HEADER, 'role=approver;types=1');
            $response = app(ApplyViewAs::class)->handle($request, function (Request $request) {
                $this->assertNotNull(ApplyViewAs::of($request));
                return response()->json(['ok' => true]);
            });
            $this->assertSame(200, $response->getStatusCode());
        }
    }

    public function test_without_view_as_the_middleware_preserves_normal_hatch_access(): void
    {
        config(['services.view_as.enabled' => true]);
        $this->actingAs(User::where('personal_number', self::SUPER_ADMIN)->firstOrFail());
        $request = Request::create('/api/bookings-super-admin-management/digital-hatch/import-files', 'GET');
        $response = app(ApplyViewAs::class)->handle($request, fn () => response()->json(['ok' => true]));
        $this->assertSame(200, $response->getStatusCode());
    }
}
