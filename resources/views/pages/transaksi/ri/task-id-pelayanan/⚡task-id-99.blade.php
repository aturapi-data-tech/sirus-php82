<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
use App\Services\SatuSehat\StatusKirimSatuSehat;

/**
 * KOMPONEN AKSI Batal kunjungan RI (TaskId99) — padanan task-id-99 UGD.
 *
 * Konsep sama dengan RJ/UGD (keputusan user 2026-12-20): Task 99 = patokan batal kunjungan untuk SATUSEHAT;
 * Batal di kasir RI hanya administrasi (bisa dikembalikan F → I). RI tidak lapor ke Antrean BPJS, jadi
 * Task 99 RI hanya stempel waktu di akar JSON (`taskIdPelayanan.taskId99`) — tanpa panggilan BPJS.
 *
 * Di-mount SEKALI sebagai sibling di daftar-ri; tombol Batal tiap baris memicu via
 * $dispatch('task-id-batal-proses-ri', { riHdrNo }).
 */
new class extends Component {
    use EmrRITrait;

    public ?int $riHdrNo = null;

    #[On('task-id-batal-proses-ri')]
    #[Authorize('ri.daftar.batalTaskId99')]
    public function proses(int $riHdrNo): void
    {
        $this->riHdrNo = $riHdrNo;
        $this->prosesTaskId99Ri();
    }

    /* ===============================
     | PROSES TASK ID 99 RI (Batal Kunjungan)
     |
     | 1. Guard riHdrNo + data kosong
     | 2. Guard: transaksi harus sudah Batal (ri_status 'F') di kasir
     | 3. Set taskId99 bila belum ada (stempel tak pernah ditimpa)
     | 4. lockRIRow + patch hanya key taskIdPelayanan + log — ATOMIK
     | 5. Encounter SATUSEHAT terkirim → langsung dibatalkan (cancelled); gagal → klik lagi
    =============================== */
    #[Authorize('ri.daftar.batalTaskId99')]
    public function prosesTaskId99Ri(): void
    {
        if (empty($this->riHdrNo)) {
            $this->dispatch('toast', type: 'warning', message: 'Nomor RI tidak boleh kosong', title: 'Peringatan');
            return;
        }

        try {
            $dataRi = $this->findDataRI($this->riHdrNo);
            if (empty($dataRi)) {
                $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan', title: 'Error');
                return;
            }

            // Syarat: transaksinya sudah Batal ('F') di kasir. Pasien yang sempat dilayani tetap boleh, karena layanannya
            // memang sudah dibatalkan. Bukan checkRIStatus: itu juga benar untuk transaksi yang selesai / pulang.
            if (($dataRi['riStatus'] ?? '') !== 'F') {
                $this->dispatch('toast', type: 'error', message: 'Transaksi belum berstatus Batal. Batalkan dulu di kasir (Administrasi RI).', title: 'Gagal');
                return;
            }

            $sudahTercatat = TaskIdAntrean::waktuTask99($dataRi) !== '';
            $perluBatalSatuSehat = false;
            DB::transaction(function () use (&$perluBatalSatuSehat) {
                $this->lockRIRow($this->riHdrNo);

                // Baca ulang sesudah lock — patch hanya key taskIdPelayanan.
                $dataRiTerkini = $this->findDataRI($this->riHdrNo) ?? [];
                if (empty($dataRiTerkini)) {
                    throw new \RuntimeException('Data RI tidak ditemukan saat akan disimpan.');
                }
                $dataRiTerkini['taskIdPelayanan'] ??= [];
                if (TaskIdAntrean::waktuTask99($dataRiTerkini) === '') {
                    $dataRiTerkini['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
                }
                $this->updateJsonRI($this->riHdrNo, $dataRiTerkini);

                // Log WAJIB sesudah updateJsonRI — appendAdminLogRI membaca lalu menulis ulang JSON yang sama.
                $this->appendAdminLogRI($this->riHdrNo, TaskIdAntrean::keterangan(99, $dataRiTerkini['taskIdPelayanan']['taskId99'], null, 'Batal kunjungan RI'));
                $perluBatalSatuSehat = !empty($dataRiTerkini['satusehat']) || StatusKirimSatuSehat::encounterPernahDicoba('RI', (string) $this->riHdrNo);
            });

            if (!$sudahTercatat) {
                $this->dispatch('toast', type: 'success', message: 'Batal Layanan RI tercatat.', title: 'Berhasil');
            } elseif (!$perluBatalSatuSehat) {
                $this->dispatch('toast', type: 'info', message: "Batal Layanan sudah tercatat: {$dataRi['taskIdPelayanan']['taskId99']}", title: 'Info');
            }

            // Belum pernah dikirim: dicatat supaya kunjungan ini pindah ke Sudah selesai di menu Batal Layanan SATUSEHAT.
            if (!$perluBatalSatuSehat) {
                StatusKirimSatuSehat::catat('RI', (string) $this->riHdrNo, LangkahBatalLayanan::NAMA, HasilKirim::sukses('Belum pernah dikirim ke SATUSEHAT, tidak ada yang dibatalkan.'));
            }

            // SATUSEHAT: langsung, tanpa antrean, supaya petugas tahu hasilnya dan bisa mengulang (keputusan user 2026-12-30).
            // Waktu batal sudah tersimpan di atas, jadi gagal di sini cukup diklik lagi: yang sudah batal tidak dikirim ulang.
            // Masih ada layanan terkirim → Encounter ditunda, kunjungan masuk menu Batal Layanan SATUSEHAT.
            // Pernah dicoba tanpa id tersimpan → id dicari. Belum pernah dikirim = tidak ada yang dikirim.
            if ($perluBatalSatuSehat) {
                $hasilBatalEncounter = app(MesinKirim::class)->jalankan('RI', 'encounter', (string) $this->riHdrNo, kirimManual: true);
                $gagalDibatalkan = !$hasilBatalEncounter->berhasil && !$hasilBatalEncounter->sedangDikirim;
                $this->dispatch('toast', type: $hasilBatalEncounter->tipe, title: 'SATUSEHAT', message: $gagalDibatalkan
                    ? "Belum berhasil dibatalkan di SATUSEHAT. Klik Batal Layanan lagi. ({$hasilBatalEncounter->pesan})"
                    : $hasilBatalEncounter->pesan);
            }

            $this->dispatch('refresh-after-ri.saved');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage(), title: 'Error');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Terjadi kesalahan: ' . $e->getMessage(), title: 'Error');
        }
    }
};
?>

{{-- Dialog konfirmasi + indikator proses global. Pemicunya item paling bawah menu titik-3 daftar-ri
     (khusus Admin) → $dispatch('task-id-batal-konfirmasi-ri') → "Ya, batalkan" memanggil proses(). --}}
<div wire:key="task-id-99-ri-host">
    <x-konfirmasi-batal-task99 event="task-id-batal-konfirmasi-ri" method="proses" />
    <div wire:loading wire:target="proses, prosesTaskId99Ri"
        class="fixed bottom-4 right-4 z-50 flex items-center gap-2 px-4 py-2.5 text-sm font-medium
               text-white bg-rose-600 rounded-xl shadow-lg dark:bg-rose-500">
        <x-loading />
        Membatalkan kunjungan…
    </div>
</div>
