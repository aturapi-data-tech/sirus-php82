<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\BPJS\AntrianTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\AntreanSatuSehat;
use App\Services\SatuSehat\StatusKirimSatuSehat;

/**
 * KOMPONEN AKSI Batal antrian RJ (TaskId99) — berisi fungsi.
 *
 * Cetak-pattern: di-mount SEKALI sebagai sibling di daftar-rj. Tombol Batal tiap
 * baris ada di daftar-rj dan memicu komponen ini via
 * wire:click="$dispatch('task-id-batal-proses-rj', { rjNo })" (aksi Livewire).
 * Nol komponen Livewire per baris → batch pasca 'refresh-after-rj.saved' tak skala
 * jumlah baris. Logika prosesTaskId99 (guard taskId4/5, push BPJS 99, simpan
 * atomik) IDENTIK versi lama.
 */
new class extends Component {
    use EmrRJTrait, AntrianTrait;

    public ?int $rjNo = null;

    /* ===============================
     | ROUTER — dipicu tombol Batal baris via wire:click $dispatch
     =============================== */
    #[On('task-id-batal-proses-rj')]
    #[Authorize('rj.daftar.batalTaskId99')]
    public function proses(int $rjNo): void
    {
        $this->rjNo = $rjNo;
        $this->prosesTaskId99();
    }

    /* ===============================
     | PROSES TASK ID 99 (Batal Antrian)
     |
     | Alur:
     | 1. Guard rjNo + data kosong + noBooking
     | 2. Guard: transaksi harus sudah Batal (rj_status 'F') di kasir
     | 3. Guard: tidak bisa batal jika taskId99 sudah pernah dikirim sukses ke BPJS
     | 4. Set taskId99 timestamp jika belum ada
     | 5. Push ke BPJS jika poli spesialis — DI LUAR transaksi (API call)
     | 6. lockRJRow + patch hanya key taskIdPelayanan — ATOMIK
    =============================== */
    #[Authorize('rj.daftar.batalTaskId99')]
    public function prosesTaskId99(): void
    {
        // 1. Guard: rjNo belum di-set
        if (empty($this->rjNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Nomor RJ tidak boleh kosong', title: 'Peringatan');
            return;
        }

        try {
            // 2. Ambil data RJ — tanpa lock dulu, hanya untuk baca awal
            $data = $this->findDataRJ($this->rjNo);

            if (empty($data)) {
                $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan', title: 'Error');
                return;
            }

            // Syarat: transaksinya sudah Batal ('F') di kasir. Pasien yang sempat dilayani tetap boleh, karena layanannya
            // memang sudah dibatalkan. Bukan checkRJStatus: itu juga benar untuk transaksi yang selesai / pulang.
            if (($data['rjStatus'] ?? '') !== 'F') {
                $this->dispatch('toast', type: 'error', message: 'Transaksi belum berstatus Batal. Batalkan dulu di kasir (Administrasi RJ).', title: 'Gagal');
                return;
            }

            // 5. Validasi noBooking
            $noBooking = $data['noBooking'] ?? null;
            if (empty($noBooking)) {
                $this->dispatch('toast', type: 'error', message: 'No Booking tidak ditemukan', title: 'Error');
                return;
            }

            // 6. Inisialisasi taskIdPelayanan jika belum ada
            $data['taskIdPelayanan'] ??= [];

            // Penanda untuk log aktivitas. Pembatalan adalah aksi yang paling perlu
            // ditelusuri belakangan, jadi dicatat bahkan bila stempelnya sudah ada —
            // yang penting klik ini memang sampai menulis ke DB.
            $sudahTercatat = !empty($data['taskIdPelayanan']['taskId99']);
            $kodeBpjs = null;

            // 7. Notifikasi jika taskId99 sudah pernah tercatat
            if ($sudahTercatat) {
                $this->dispatch('toast', type: 'warning', message: "Batal Layanan sudah tercatat: {$data['taskIdPelayanan']['taskId99']}", title: 'Info');
            }

            // 8. Set taskId99 jika belum ada
            if (empty($data['taskIdPelayanan']['taskId99'])) {
                $data['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
            }

            // 9. Push ke BPJS jika poli spesialis — DI LUAR transaksi (API call)
            if ($this->isPoliSpesialis($data['poliId'] ?? '')) {
                $status = $data['taskIdPelayanan']['taskId99Status'] ?? '';

                // Berbeda dengan taskId lain: jika sudah sukses, HARD STOP — tidak boleh kirim ulang pembatalan
                if ($status == 200 || $status == 208) {
                    $this->dispatch('toast', type: 'error', message: 'Batal Layanan sudah pernah dikirim ke BPJS, tidak dapat dikirim ulang', title: 'Info');
                    return;
                }

                $waktuTimestamp = Carbon::createFromFormat('d/m/Y H:i:s', $data['taskIdPelayanan']['taskId99'], config('app.timezone'))->timestamp * 1000;

                $response = AntrianTrait::update_antrean($noBooking, 99, $waktuTimestamp, '')->getOriginalContent();
                $code = $response['metadata']['code'] ?? '';
                $message = $response['metadata']['message'] ?? '';
                $isSuccess = $code == 200 || $code == 208;

                $data['taskIdPelayanan']['taskId99Status'] = $code;
                $kodeBpjs = $code;

                $this->dispatch('toast', type: $isSuccess ? 'success' : 'error', message: "Batal Layanan BPJS: {$message}", title: $isSuccess ? 'Berhasil' : 'Gagal');
            }

            // 10. Simpan ke DB — lock + patch hanya key taskIdPelayanan
            DB::transaction(function () use ($data, $kodeBpjs) {
                $this->lockRJRow($this->rjNo);

                // Re-fetch setelah lock — patch hanya key taskIdPelayanan
                $existingData = $this->findDataRJ($this->rjNo) ?? [];

                if (empty($existingData)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan saat akan disimpan.');
                }

                $existingData['taskIdPelayanan'] = $data['taskIdPelayanan'];
                $this->updateJsonRJ($this->rjNo, $existingData);

                // Log aktivitas WAJIB di dalam transaksi setelah lockRJRow —
                // appendAdminLogRJ membaca lalu menulis ulang JSON yang sama.
                $this->appendAdminLogRJ(
                    $this->rjNo,
                    TaskIdAntrean::keterangan(99, $existingData['taskIdPelayanan']['taskId99'] ?? '-', $kodeBpjs),
                );
            });

            // SATUSEHAT: Encounter dibatalkan (cancelled) lewat antrean; masih ada layanan terkirim → ditunda dulu dan
            // kunjungan masuk menu Batal Layanan SATUSEHAT. Pernah dicoba tanpa id tersimpan → id dicari. Belum pernah dikirim =
            // tidak ada yang perlu dikirim. Antrean mati → kartu Encounter tampil kuning "Perlu dibatalkan".
            $perluBatalSatuSehat = !empty($data['satusehat']) || StatusKirimSatuSehat::encounterPernahDicoba('RJ', (string) $this->rjNo);
            if ($perluBatalSatuSehat && !AntreanSatuSehat::jadwalkanKirimRj((string) $this->rjNo, 'encounter')) {
                $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tak terjangkau — batalkan Encounter lewat kartu SATUSEHAT RJ.', title: 'SATUSEHAT');
            }

            $this->dispatch('refresh-after-rj.saved');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage(), title: 'Error');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Terjadi kesalahan: ' . $e->getMessage(), title: 'Error');
        }
    }

    /* ===============================
     | HELPERS
     =============================== */
    private function isPoliSpesialis($poliId): bool
    {
        return DB::table('rsmst_polis')->where('poli_id', $poliId)->where('spesialis_status', '1')->exists();
    }
};
?>

{{-- Dialog konfirmasi + indikator proses global. Pemicunya item paling bawah menu titik-3 daftar-rj
     (khusus Admin) → $dispatch('task-id-batal-konfirmasi-rj') → "Ya, batalkan" memanggil proses(). --}}
<div wire:key="task-id-99-rj-host">
    <x-konfirmasi-batal-task99 event="task-id-batal-konfirmasi-rj" method="proses" />
    <div wire:loading wire:target="proses, prosesTaskId99"
        class="fixed bottom-4 right-4 z-50 flex items-center gap-2 px-4 py-2.5 text-sm font-medium
               text-white bg-rose-600 rounded-xl shadow-lg dark:bg-rose-500">
        <x-loading />
        Membatalkan antrian…
    </div>
</div>
