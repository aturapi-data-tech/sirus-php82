<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;

/**
 * KOMPONEN AKSI Batal kunjungan UGD (TaskId99) — padanan task-id-99 RJ.
 *
 * Konsep sama dengan RJ (keputusan user 2026-12-20): Task 99 = patokan batal kunjungan untuk SATUSEHAT;
 * Batal Transaksi di kasir UGD hanya administrasi (bisa dikembalikan F → A). Bedanya: UGD tidak lapor
 * ke Antrean BPJS, jadi Task 99 UGD hanya stempel waktu — tanpa panggilan BPJS.
 *
 * Di-mount SEKALI sebagai sibling di daftar-ugd; tombol Batal tiap baris memicu via
 * $dispatch('task-id-batal-proses-ugd', { rjNo }).
 */
new class extends Component {
    use EmrUGDTrait;

    public ?int $rjNo = null;

    #[On('task-id-batal-proses-ugd')]
    #[Authorize('ugd.daftar.batalTaskId99')]
    public function proses(int $rjNo): void
    {
        $this->rjNo = $rjNo;
        $this->prosesTaskId99Ugd();
    }

    /* ===============================
     | PROSES TASK ID 99 UGD (Batal Kunjungan)
     |
     | 1. Guard rjNo + data kosong
     | 2. Guard: transaksi harus sudah Batal (rj_status 'F') di kasir
     | 3. Set taskId99 bila belum ada (stempel tak pernah ditimpa)
     | 4. lockUGDRow + patch hanya key taskIdPelayanan + log — ATOMIK
     | 5. Encounter SATUSEHAT terkirim → langsung dibatalkan (cancelled); gagal → klik lagi
    =============================== */
    #[Authorize('ugd.daftar.batalTaskId99')]
    public function prosesTaskId99Ugd(): void
    {
        if (empty($this->rjNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Nomor UGD tidak boleh kosong', title: 'Peringatan');
            return;
        }

        try {
            $dataUgd = $this->findDataUGD($this->rjNo);
            if (empty($dataUgd)) {
                $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan', title: 'Error');
                return;
            }

            // Syarat: transaksinya sudah Batal ('F') di kasir. Pasien yang sempat dilayani tetap boleh, karena layanannya
            // memang sudah dibatalkan. Bukan checkUGDStatus: itu juga benar untuk transaksi yang selesai / pulang.
            if (($dataUgd['rjStatus'] ?? '') !== 'F') {
                $this->dispatch('toast', type: 'error', message: 'Transaksi belum berstatus Batal. Batalkan dulu di kasir (Administrasi UGD).', title: 'Gagal');
                return;
            }

            $sudahTercatat = TaskIdAntrean::waktuTask99($dataUgd) !== '';
            $perluBatalSatuSehat = false;
            DB::transaction(function () use (&$perluBatalSatuSehat) {
                $this->lockUGDRow($this->rjNo);

                // Baca ulang sesudah lock — patch hanya key taskIdPelayanan.
                $dataUgdTerkini = $this->findDataUGD($this->rjNo) ?? [];
                if (empty($dataUgdTerkini)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan saat akan disimpan.');
                }
                $dataUgdTerkini['taskIdPelayanan'] ??= [];
                if (TaskIdAntrean::waktuTask99($dataUgdTerkini) === '') {
                    $dataUgdTerkini['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
                }
                $this->updateJsonUGD($this->rjNo, $dataUgdTerkini);

                // Log WAJIB sesudah lockUGDRow — appendAdminLogUGD membaca lalu menulis ulang JSON yang sama.
                $this->appendAdminLogUGD($this->rjNo, TaskIdAntrean::keterangan(99, $dataUgdTerkini['taskIdPelayanan']['taskId99'], null, 'Batal kunjungan UGD'));
                $perluBatalSatuSehat = !empty($dataUgdTerkini['satusehat']) || StatusKirimSatuSehat::encounterPernahDicoba('UGD', (string) $this->rjNo);
            });

            if (!$sudahTercatat) {
                $this->dispatch('toast', type: 'success', message: 'Batal Layanan UGD tercatat.', title: 'Berhasil');
            } elseif (!$perluBatalSatuSehat) {
                $this->dispatch('toast', type: 'info', message: "Batal Layanan sudah tercatat: {$dataUgd['taskIdPelayanan']['taskId99']}", title: 'Info');
            }

            // Belum pernah dikirim: dicatat supaya kunjungan ini pindah ke Sudah selesai di menu Batal Layanan SATUSEHAT.
            if (!$perluBatalSatuSehat) {
                StatusKirimSatuSehat::catat('UGD', (string) $this->rjNo, LangkahBatalLayanan::NAMA, HasilKirim::sukses('Belum pernah dikirim ke SATUSEHAT, tidak ada yang dibatalkan.'));
            }

            // SATUSEHAT: langsung, tanpa antrean, supaya petugas tahu hasilnya dan bisa mengulang (keputusan user 2026-12-30).
            // Waktu batal sudah tersimpan di atas, jadi gagal di sini cukup diklik lagi: yang sudah batal tidak dikirim ulang.
            // Masih ada layanan terkirim → Encounter ditunda, kunjungan masuk menu Batal Layanan SATUSEHAT.
            // Pernah dicoba tanpa id tersimpan → id dicari. Belum pernah dikirim = tidak ada yang dikirim.
            if ($perluBatalSatuSehat) {
                $hasilBatalEncounter = app(MesinKirim::class)->jalankan('UGD', 'encounter', (string) $this->rjNo, kirimManual: true);
                $gagalDibatalkan = !$hasilBatalEncounter->berhasil && !$hasilBatalEncounter->sedangDikirim;
                $this->dispatch('toast', type: $hasilBatalEncounter->tipe, title: 'SATUSEHAT', message: $gagalDibatalkan
                    ? "Belum berhasil dibatalkan di SATUSEHAT. Klik Batal Layanan lagi. ({$hasilBatalEncounter->pesan})"
                    : $hasilBatalEncounter->pesan);
            }

            $this->dispatch('refresh-after-ugd.saved');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage(), title: 'Error');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Terjadi kesalahan: ' . $e->getMessage(), title: 'Error');
        }
    }
};
?>

{{-- Dialog konfirmasi + indikator proses global. Pemicunya item paling bawah menu titik-3 daftar-ugd
     (khusus Admin) → $dispatch('task-id-batal-konfirmasi-ugd') → "Ya, batalkan" memanggil proses(). --}}
<div wire:key="task-id-99-ugd-host">
    <x-konfirmasi-batal-task99 event="task-id-batal-konfirmasi-ugd" method="proses" />
    <div wire:loading wire:target="proses, prosesTaskId99Ugd"
        class="fixed bottom-4 right-4 z-50 flex items-center gap-2 px-4 py-2.5 text-sm font-medium
               text-white bg-rose-600 rounded-xl shadow-lg dark:bg-rose-500">
        <x-loading />
        Membatalkan kunjungan…
    </div>
</div>
