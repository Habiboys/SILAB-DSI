<?php

namespace Tests\Feature;

use App\Http\Controllers\GantiJadwalPiketController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GantiJadwalResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        $user = new class extends User {
            public function getCurrentLab() { return ['all_access' => true]; }
        };
        $user->name = 'Reviewer';
        Auth::shouldReceive('user')->andReturn($user);
        Auth::shouldReceive('id')->andReturn('reviewer');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('ganti_jadwal_piket', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('status');
            $table->string('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('catatan_admin')->nullable();
            $table->timestamps();
        });
        DB::table('ganti_jadwal_piket')->insert(['id' => 'request', 'status' => 'pending']);
    }

    private function request(array $data, bool $inertia = true): Request
    {
        $request = Request::create('/approve', 'POST', $data);
        if ($inertia) $request->headers->set('X-Inertia', 'true');
        $request->headers->set('referer', 'http://localhost/piket/ganti-jadwal/admin');
        $request->setLaravelSession(app('session.store'));
        return $request;
    }

    public function test_missing_action_uses_inertia_validation(): void
    {
        $this->expectException(ValidationException::class);
        app(GantiJadwalPiketController::class)->approveReject($this->request([]), 'request');
    }

    public function test_approve_and_reject_redirect_and_persist_the_decision(): void
    {
        foreach (['approve' => 'approved', 'reject' => 'rejected'] as $action => $status) {
            DB::table('ganti_jadwal_piket')->where('id', 'request')->update(['status' => 'pending']);
            $response = app(GantiJadwalPiketController::class)->approveReject($this->request(['action' => $action, 'catatan_admin' => 'Oke']), 'request');
            $this->assertTrue($response->isRedirect());
            $this->assertDatabaseHas('ganti_jadwal_piket', ['id' => 'request', 'status' => $status, 'catatan_admin' => 'Oke', 'approved_by' => 'reviewer']);
        }
    }

    public function test_json_validation_remains_available(): void
    {
        $response = app(GantiJadwalPiketController::class)->approveReject($this->request([], false), 'request');
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('action', $response->getData(true)['errors']);
    }
}
