<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\AntreanSatuSehat;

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
     | 2. Guard: dokter sudah visit (padanan "dokter sudah memeriksa" UGD = pasien sudah dilayani)
     | 3. Set taskId99 bila belum ada (stempel tak pernah ditimpa)
     | 4. lockRIRow + patch hanya key taskIdPelayanan + log — ATOMIK
     | 5. Encounter SATUSEHAT terkirim → antrean (dibatalkan / cancelled)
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

            $visitDokterPertama = DB::table('rstxn_rivisits')->where('rihdr_no', $this->riHdrNo)->min('visit_date');
            if ($visitDokterPertama) {
                $this->dispatch('toast', type: 'error', message: 'Tidak dapat membatalkan kunjungan karena dokter sudah visit (' . Carbon::parse($visitDokterPertama)->format('d/m/Y H:i') . ')', title: 'Gagal');
                return;
            }

            $sudahTercatat = TaskIdAntrean::waktuTask99($dataRi) !== '';
            if ($sudahTercatat) {
                $this->dispatch('toast', type: 'warning', message: "TaskId99 sudah tercatat: {$dataRi['taskIdPelayanan']['taskId99']}", title: 'Info');
            }

            $encounterSatuSehatAda = false;
            DB::transaction(function () use (&$encounterSatuSehatAda) {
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
                $encounterSatuSehatAda = !empty($dataRiTerkini['satusehat']['encounterId']);
            });

            if (!$sudahTercatat) {
                $this->dispatch('toast', type: 'success', message: 'Kunjungan RI dibatalkan (Task 99).', title: 'Berhasil');
            }

            // SATUSEHAT: Encounter yang sudah terkirim ikut dibatalkan (cancelled) lewat antrean; belum terkirim =
            // tidak ada yang dikirim. Antrean mati → kartu Encounter tampil kuning "Perlu dibatalkan".
            if ($encounterSatuSehatAda && !AntreanSatuSehat::jadwalkanKirimRi((string) $this->riHdrNo, 'encounter')) {
                $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tak terjangkau — batalkan Encounter lewat kartu SATUSEHAT RI.', title: 'SATUSEHAT');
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
