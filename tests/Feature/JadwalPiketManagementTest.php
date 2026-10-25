<?php

namespace Tests\Feature;

use App\Models\{JadwalPiket, KepengurusanLab, KepengurusanUser, Laboratorium, Struktur, TahunKepengurusan, User};
use App\Models\Permission\{Permission, Role};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JadwalPiketManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $assistant;
    private JadwalPiket $schedule;
    private KepengurusanLab $period;

    protected function setUp(): void
    {
        parent::setUp();
        config(['logging.default' => 'single', 'logging.channels.single.level' => 'debug']);
        $lab = Laboratorium::create(['nama' => 'Schedule test', 'is_active' => true]);
        $year = TahunKepengurusan::create(['tahun' => '2026/2027', 'mulai' => '2026-01-01', 'selesai' => '2027-12-31', 'isactive' => true]);
        $this->period = KepengurusanLab::create(['laboratorium_id' => $lab->id, 'tahun_kepengurusan_id' => $year->id, 'is_active' => true]);
        $role = Role::findOrCreate('admin', 'web');
        foreach (['piket.view', 'piket.view-jadwal', 'piket.manage-jadwal'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->admin = User::factory()->create(['access_lab_id' => $lab->id]);
        $this->admin->assignRole($role);
        $assistantRole = Role::findOrCreate('asisten', 'web');
        $structure = Struktur::create(['struktur' => 'Asisten Test', 'default_role_id' => $assistantRole->id]);
        $this->assistant = User::factory()->create();
        $member = KepengurusanUser::create(['user_id' => $this->assistant->id, 'kepengurusan_lab_id' => $this->period->id, 'struktur_id' => $structure->id, 'is_active' => true]);
        $this->schedule = JadwalPiket::create(['hari' => 'senin', 'kepengurusan_lab_id' => $this->period->id, 'kepengurusan_user_id' => $member->id]);
    }

    public function test_admin_with_permission_can_edit_and_delete_a_schedule(): void
    {
        $this->actingAs($this->admin)->put(route('piket.jadwal.update', $this->schedule), [
            'user_id' => $this->assistant->id, 'hari' => 'selasa', 'kepengurusan_lab_id' => $this->period->id,
        ])->assertSessionHasNoErrors()->assertRedirect()
            ->assertSessionHas('success', 'Jadwal piket berhasil diperbarui.');
        $this->assertSame('selasa', $this->schedule->fresh()->hari);

        $this->delete(route('piket.jadwal.destroy', $this->schedule))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSoftDeleted($this->schedule);
    }

    public function test_edit_validation_uses_session_errors_and_preserves_the_schedule(): void
    {
        $this->actingAs($this->admin)->from('/piket/jadwal')->put(route('piket.jadwal.update', $this->schedule), [
            'user_id' => $this->assistant->id, 'hari' => 'invalid', 'kepengurusan_lab_id' => $this->period->id,
        ])->assertRedirect()->assertSessionHasErrors('hari');
        $this->assertSame('senin', $this->schedule->fresh()->hari);
    }

    public function test_admin_cannot_edit_or_delete_another_laboratorys_schedule(): void
    {
        $otherLab = Laboratorium::create(['nama' => 'Other lab', 'is_active' => true]);
        $this->admin->update(['access_lab_id' => $otherLab->id]);
        $this->actingAs($this->admin)->put(route('piket.jadwal.update', $this->schedule), [
            'user_id' => $this->assistant->id, 'hari' => 'selasa',
        ])->assertForbidden();
        $this->delete(route('piket.jadwal.destroy', $this->schedule))->assertForbidden();
        $this->assertSame('senin', $this->schedule->fresh()->hari);
        $this->assertNotSoftDeleted($this->schedule);
    }

    public function test_admin_without_manage_permission_cannot_edit_or_delete(): void
    {
        Role::findByName('admin', 'web')->revokePermissionTo('piket.manage-jadwal');
        $this->admin->unsetRelation('roles');
        $this->actingAs($this->admin)->put(route('piket.jadwal.update', $this->schedule), [
            'user_id' => $this->assistant->id, 'hari' => 'selasa',
        ])->assertForbidden();
        $this->delete(route('piket.jadwal.destroy', $this->schedule))->assertForbidden();
        $this->assertNotSoftDeleted($this->schedule);
    }
}
