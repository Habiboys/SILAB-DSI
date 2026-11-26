<?php

namespace App\Http\Controllers;

use App\Models\GantiJadwalPiket;
use App\Models\JadwalPiket;
use App\Models\KepengurusanUser;
use App\Models\PeriodePiket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class GantiJadwalPiketController extends Controller
{



    public function index(Request $request)
    {
        $user = Auth::user();

        $requestKepLabId = $request->input('kepengurusan_lab_id') ?? session('active_kepengurusan_lab_id');
        $userLab = $user->getCurrentLab();

        $kepLabId = null;
        $labInfo = null;

        if ($requestKepLabId) {

            $userDalamKepengurusan = $user->kepengurusan()->where('kepengurusan_lab_id', $requestKepLabId)->exists();
            $userPunyaJadwalDiKep = JadwalPiket::whereHas('kepengurusanUser', fn ($q) => $q->where('user_id', $user->id))
                ->where('kepengurusan_lab_id', $requestKepLabId)->exists();
            if ($userDalamKepengurusan || $userPunyaJadwalDiKep) {
                $kepLab = \App\Models\KepengurusanLab::with('laboratorium')->find($requestKepLabId);
                if ($kepLab) {
                    $kepLabId = $kepLab->id;
                    $labInfo = $kepLab->laboratorium;
                }
            }
        }

        if (!$kepLabId && $userLab && isset($userLab['kepengurusan_lab_id'])) {
            $kepLabId = $userLab['kepengurusan_lab_id'];
            $labInfo = $userLab['laboratorium'] ?? null;
        }

        if (!$kepLabId) {
            return Inertia::render('GantiJadwalPiket', [
                'message'      => 'Silakan pilih tahun kepengurusan di navbar, atau Anda tidak terdaftar di laboratorium.',
                'periodeAktif' => null,
                'jadwalAsisten'=> [],
                'hariTersedia' => [],
                'labInfo'      => $labInfo,
                'permintaan'   => [],
                'allPeriode'   => [],
                'filters'      => [],
                'showForm'     => false,
            ]);
        }

        $periodeAktif = PeriodePiket::where('isactive', true)
            ->where('kepengurusan_lab_id', $kepLabId)
            ->with(['kepengurusanLab.laboratorium'])
            ->first();

        $allPeriode = PeriodePiket::where('kepengurusan_lab_id', $kepLabId)
            ->orderBy('tanggal_mulai', 'desc')
            ->get(['id', 'nama', 'tanggal_mulai', 'tanggal_selesai', 'isactive']);

        if (!$periodeAktif) {
            return Inertia::render('GantiJadwalPiket', [
                'message'      => 'Tidak ada periode piket aktif untuk tahun kepengurusan ini.',
                'periodeAktif' => null,
                'jadwalAsisten'=> [],
                'hariTersedia' => [],
                'labInfo'      => $labInfo,
                'permintaan'   => [],
                'allPeriode'   => $allPeriode,
                'filters'      => [],
                'showForm'     => false,
            ]);
        }

        $jadwalAsisten = JadwalPiket::whereHas('kepengurusanUser', fn ($q) => $q->where('user_id', $user->id))
            ->where('kepengurusan_lab_id', $kepLabId)
            ->with(['kepengurusanUser.user'])
            ->get();

        $hariTersedia = $this->getHariTersedia($kepLabId, $periodeAktif->id, $user->id);

        $filterPeriodeId = $request->input('periode_piket_id');
        $perPage         = min((int) $request->input('perPage', 10), 100);

        $permintaanQuery = GantiJadwalPiket::whereHas('kepengurusanUser', fn ($q) => $q->where('user_id', $user->id))
            ->whereHas('jadwalPiket', fn ($q) => $q->where('kepengurusan_lab_id', $kepLabId))
            ->with(['jadwalPiket', 'periodePiket', 'approvedBy'])
            ->orderBy('created_at', 'desc');

        if ($filterPeriodeId) {
            $permintaanQuery->where('periode_piket_id', $filterPeriodeId);
        }

        $permintaan = $permintaanQuery->paginate($perPage)->withQueryString();

        return Inertia::render('GantiJadwalPiket', [
            'periodeAktif'  => $periodeAktif,
            'jadwalAsisten' => $jadwalAsisten,
            'hariTersedia'  => $hariTersedia,
            'labInfo'       => $labInfo,
            'permintaan'    => $permintaan,
            'allPeriode'    => $allPeriode,
            'filters'       => [
                'periode_piket_id'   => $filterPeriodeId,
                'perPage'            => $perPage,
                'kepengurusan_lab_id' => $kepLabId,
            ],
            'showForm' => false,
        ]);
    }


    public function store(Request $request)
    {
        $validated = $request->validate([
            'jadwal_piket_id' => 'required|exists:jadwal_piket,id',
            'hari_baru' => 'required|in:senin,selasa,rabu,kamis,jumat',
            'alasan' => 'required|string|min:10|max:500'
        ]);

        $user = Auth::user();
        $jadwalPiket = JadwalPiket::with('kepengurusanUser')->findOrFail($validated['jadwal_piket_id']);

        if ($jadwalPiket->kepengurusanUser->user_id !== $user->id) {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses untuk mengubah jadwal ini.');
        }

        $periodeAktif = PeriodePiket::where('isactive', true)
            ->where('kepengurusan_lab_id', $jadwalPiket->kepengurusan_lab_id)
            ->first();

        if (!$periodeAktif) {
            return redirect()->back()->with('error', 'Tidak ada periode piket aktif saat ini.');
        }

        $hariTersedia = $this->getHariTersedia($jadwalPiket->kepengurusan_lab_id, $periodeAktif->id);
        if (!in_array($validated['hari_baru'], $hariTersedia)) {
            return redirect()->back()->with('error', 'Hari yang dipilih tidak tersedia.');
        }

        $existingRequest = GantiJadwalPiket::where('jadwal_piket_id', $validated['jadwal_piket_id'])
            ->where('status', 'pending')
            ->first();

        if ($existingRequest) {
            return redirect()->back()->with('error', 'Anda sudah memiliki permintaan ganti jadwal yang sedang menunggu persetujuan.');
        }

        GantiJadwalPiket::create([
            'jadwal_piket_id'      => $validated['jadwal_piket_id'],
            'periode_piket_id'     => $periodeAktif->id,
            'kepengurusan_user_id' => $jadwalPiket->kepengurusan_user_id,
            'hari_lama'            => $jadwalPiket->hari,
            'hari_baru'            => $validated['hari_baru'],
            'alasan'               => $validated['alasan'],
            'status'               => 'pending'
        ]);

        Log::info('Ganti jadwal piket request created', [
            'user_id' => $user->id,
            'jadwal_piket_id' => $validated['jadwal_piket_id'],
            'hari_lama' => $jadwalPiket->hari,
            'hari_baru' => $validated['hari_baru']
        ]);

        return redirect()->back()->with('success', 'Permintaan ganti jadwal berhasil dikirim. Menunggu persetujuan admin.');
    }


    public function dashboardAdmin(Request $request)
    {
        $user = Auth::user();

        $userLab = $user->getCurrentLab();

        $kepengurusanLabId = null;
        $labInfo = null;

        if (isset($userLab['all_access'])) {

            $kepengurusanLabId = $request->input('kepengurusan_lab_id')
                ?? session('active_kepengurusan_lab_id');

            if ($kepengurusanLabId) {
                $kepengurusanLab = \App\Models\KepengurusanLab::with('laboratorium')
                    ->find($kepengurusanLabId);
                $labInfo = $kepengurusanLab?->laboratorium;
            }
        } elseif (isset($userLab['kepengurusan_lab_id']) && $userLab['kepengurusan_lab_id']) {

            $kepengurusanLabId = $userLab['kepengurusan_lab_id'];
            $labInfo = $userLab['laboratorium'] ?? null;
        } elseif (isset($userLab['laboratorium'])) {

            $labInfo = $userLab['laboratorium'];
            $labId = is_object($labInfo) ? $labInfo->id : ($labInfo['id'] ?? null);
            if ($labId) {
                $kepLab = \App\Models\KepengurusanLab::where('laboratorium_id', $labId)
                    ->where('is_active', true)
                    ->first();
                $kepengurusanLabId = $kepLab?->id;
            }

            if (!$kepengurusanLabId) {
                $kepengurusanLabId = session('active_kepengurusan_lab_id');
            }
        } else {
            return redirect()->back()->with('error', 'Anda tidak memiliki akses ke laboratorium manapun.');
        }

        $permintaanQuery = GantiJadwalPiket::with(['kepengurusanUser.user', 'jadwalPiket', 'periodePiket', 'approvedBy'])
            ->orderBy('created_at', 'desc');

        if (!$kepengurusanLabId) {
            return Inertia::render('KelolaGantiJadwal', [
                'permintaan' => [],
                'labInfo'    => $labInfo,
                'message'    => 'Pilih kepengurusan aktif terlebih dahulu untuk melihat permintaan ganti jadwal.',
            ]);
        }

        $permintaanQuery->whereHas('jadwalPiket', function ($query) use ($kepengurusanLabId) {
            $query->where('kepengurusan_lab_id', $kepengurusanLabId);
        });

        $periodeAktifLab = PeriodePiket::where('kepengurusan_lab_id', $kepengurusanLabId)
            ->where('isactive', true)
            ->first();

        $permintaan = $permintaanQuery->get()->map(function ($item) use ($periodeAktifLab) {
            $item->periode_nama = $item->periodePiket?->nama
                ?? $periodeAktifLab?->nama
                ?? '-';
            return $item;
        });

        return Inertia::render('KelolaGantiJadwal', [
            'permintaan' => $permintaan,
            'labInfo'    => $labInfo,
        ]);
    }


    public function approveReject(Request $request, $id)
    {
        Log::info('approveReject called', [
            'id' => $id,
            'request_data' => $request->all(),
            'user_id' => Auth::id(),
            'user_name' => Auth::user()->name
        ]);

        try {
            $validated = $request->validate([
                'action' => 'required|in:approve,reject',
                'catatan_admin' => 'nullable|string|max:500'
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($request->header('X-Inertia')) {
                throw $e;
            }
            return response()->json([
                'success' => false,
                'message' => 'Data tidak valid.',
                'errors' => $e->errors()
            ], 422);
        }

        try {
            $permintaan = GantiJadwalPiket::findOrFail($id);

            Log::info('Found permintaan', [
                'permintaan_id' => $permintaan->id,
                'status' => $permintaan->status,
                'user_id' => $permintaan->kepengurusanUser?->user_id,
            ]);

            if ($permintaan->status !== 'pending') {
                if ($request->header('X-Inertia')) {
                    return back()->withErrors(['message' => 'Permintaan ini sudah diproses sebelumnya.']);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Permintaan ini sudah diproses sebelumnya.'
                ], 400);
            }

            $userLab = Auth::user()->getCurrentLab();
            $adminKepLabId = $userLab['kepengurusan_lab_id'] ?? null;

            if (!$adminKepLabId && isset($userLab['laboratorium'])) {
                $labId = is_object($userLab['laboratorium']) ? $userLab['laboratorium']->id : ($userLab['laboratorium']['id'] ?? null);
                if ($labId) {
                    $kepLab = \App\Models\KepengurusanLab::where('laboratorium_id', $labId)
                        ->where('is_active', true)
                        ->first();
                    $adminKepLabId = $kepLab?->id;
                }
            }

            $hasAllAccess = isset($userLab['all_access']) && $userLab['all_access'];
            $requestKepLabId = $permintaan->jadwalPiket?->kepengurusan_lab_id
                ?? $permintaan->periodePiket?->kepengurusan_lab_id;

            if (!$hasAllAccess && (!$adminKepLabId || !$requestKepLabId || $requestKepLabId !== $adminKepLabId)) {
                if ($request->header('X-Inertia')) {
                    return back()->withErrors(['message' => 'Anda tidak memiliki akses untuk memproses permintaan ini.']);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses untuk memproses permintaan ini.'
                ], 403);
            }

            $permintaan->update([
                'status' => $validated['action'] === 'approve' ? 'approved' : 'rejected',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'catatan_admin' => $validated['catatan_admin'] ?? null
            ]);

            Log::info('Ganti jadwal piket request processed', [
                'request_id'           => $id,
                'action'               => $validated['action'],
                'approved_by'          => Auth::id(),
                'kepengurusan_user_id' => $permintaan->kepengurusan_user_id,
            ]);

            $message = $validated['action'] === 'approve'
                ? 'Permintaan ganti jadwal berhasil disetujui.'
                : 'Permintaan ganti jadwal ditolak.';

            if ($request->header('X-Inertia')) {
                return back()->with('success', $message);
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'action' => $validated['action']
            ]);
        } catch (\Exception $e) {
            Log::error('Error in approveReject: ' . $e->getMessage());
            if ($request->header('X-Inertia')) {
                return back()->withErrors(['message' => 'Terjadi kesalahan saat memproses permintaan. Silakan coba lagi.']);
            }
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memproses permintaan: ' . $e->getMessage()
            ], 500);
        }
    }


    private function getHariTersedia($kepengurusanLabId, $periodeId, $userId = null)
    {
        $hariSeminggu = ['senin', 'selasa', 'rabu', 'kamis', 'jumat'];
        $hariTersedia = [];

        $kepengurusanUserId = null;
        if ($userId) {
            $ku = KepengurusanUser::where('user_id', $userId)
                ->where('kepengurusan_lab_id', $kepengurusanLabId)
                ->first();
            $kepengurusanUserId = $ku?->id;
        }

        $existingSchedules = JadwalPiket::where('kepengurusan_lab_id', $kepengurusanLabId)
            ->get()
            ->groupBy('hari');

        $userOriginalSchedules = [];
        if ($kepengurusanUserId) {
            $userOriginalSchedules = JadwalPiket::where('kepengurusan_user_id', $kepengurusanUserId)
                ->where('kepengurusan_lab_id', $kepengurusanLabId)
                ->pluck('hari')
                ->toArray();
        }

        $userApprovedOverrides = [];
        if ($kepengurusanUserId) {
            $userApprovedOverrides = GantiJadwalPiket::where('periode_piket_id', $periodeId)
                ->where('kepengurusan_user_id', $kepengurusanUserId)
                ->where('status', 'approved')
                ->pluck('hari_baru')
                ->toArray();
        }

        Log::info('getHariTersedia method', [
            'kepengurusan_lab_id' => $kepengurusanLabId,
            'periode_id' => $periodeId,
            'user_id' => $userId,
            'existing_schedules' => $existingSchedules->keys()->toArray(),
            'user_original_schedules' => $userOriginalSchedules,
            'user_approved_overrides' => $userApprovedOverrides
        ]);

        foreach ($hariSeminggu as $hari) {

            if (in_array($hari, $userOriginalSchedules)) {
                Log::info("Day $hari skipped - user's original schedule", ['hari' => $hari]);
                continue;
            }

            if (in_array($hari, $userApprovedOverrides)) {
                Log::info("Day $hari skipped - user already has approved override to this day", ['hari' => $hari]);
                continue;
            }

            $hariTersedia[] = $hari;

            Log::info("Day $hari included", ['hari' => $hari]);
        }

        if (empty($hariTersedia)) {
            $hariTersedia = ['selasa', 'rabu'];
            Log::info('Using fallback hari tersedia', ['hariTersedia' => $hariTersedia]);
        }

        Log::info('Final hariTersedia result', [
            'hariTersedia' => $hariTersedia,
            'count' => count($hariTersedia)
        ]);

        return $hariTersedia;
    }
}
