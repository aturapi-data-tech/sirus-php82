<?php

use Livewire\Attributes\Authorize;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\BPJS\AntrianTrait;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\TaskIdAntrean;
use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\MesinKirim;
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
     | 3. taskId99 sudah diterima BPJS → BPJS dilewati, SATUSEHAT tetap dilanjutkan (klik ulang)
     | 4. Set taskId99 timestamp jika belum ada
     | 5. Push ke BPJS jika poli spesialis — DI LUAR transaksi (API call)
     | 6. lockRJRow + patch hanya key taskIdPelayanan — ATOMIK
     | 7. Encounter SATUSEHAT terkirim → langsung dibatalkan (cancelled); gagal → klik lagi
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

            // 7. Set taskId99 jika belum ada
            if (empty($data['taskIdPelayanan']['taskId99'])) {
                $data['taskIdPelayanan']['taskId99'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
            }

            // 8. Push ke BPJS jika poli spesialis — DI LUAR transaksi (API call). Sudah diterima BPJS → tidak dikirim ulang,
            // tetapi SATUSEHAT di bawah tetap jalan: bisa jadi klik sebelumnya hanya gagal di SATUSEHAT.
            $statusBatalBpjs = $data['taskIdPelayanan']['taskId99Status'] ?? '';
            $sudahDiterimaBpjs = $statusBatalBpjs == 200 || $statusBatalBpjs == 208;
            $poliSpesialis = $this->isPoliSpesialis($data['poliId'] ?? '');
            // Sudah dijawab "antrean tidak terdaftar" → tidak ditanyakan lagi, kecuali antreannya belakangan berhasil didaftarkan.
            $antreanTerdaftar = in_array((string) ($data['taskIdPelayanan']['tambahPendaftaran'] ?? ''), ['200', '208'], true);
            $sudahTidakTerdaftar = $poliSpesialis && (string) $statusBatalBpjs !== '' && !$sudahDiterimaBpjs && !$antreanTerdaftar
                && StatusKirimSatuSehat::statusTerakhir('RJ', (string) $this->rjNo, StatusKirimSatuSehat::BATAL_ANTREAN_BPJS) === StatusKirimSatuSehat::BERHASIL;
            $perluLaporBpjs = !$sudahDiterimaBpjs && !$sudahTidakTerdaftar && $poliSpesialis;
            $hasilBatalBpjs = $sudahDiterimaBpjs ? HasilKirim::sudahTerkirim('Pembatalan antrean diterima BPJS.') : null;
            if ($perluLaporBpjs) {
                $waktuTimestamp = Carbon::createFromFormat('d/m/Y H:i:s', $data['taskIdPelayanan']['taskId99'], config('app.timezone'))->timestamp * 1000;

                $response = AntrianTrait::update_antrean($noBooking, 99, $waktuTimestamp, '')->getOriginalContent();
                $code = $response['metadata']['code'] ?? '';
                $message = $response['metadata']['message'] ?? '';
                $isSuccess = $code == 200 || $code == 208;

                $data['taskIdPelayanan']['taskId99Status'] = $code;
                $kodeBpjs = $code;

                // Kode booking tidak dikenal BPJS = antreannya memang tidak ada di sana: dianggap beres, diulang pun jawabannya sama.
                $antreanTidakTerdaftar = str_contains(mb_strtolower((string) $message), 'booking tidak ditemukan');
                // Tidak tersambung (batas waktu, internet / proxy putus): teks teknis cURL diganti kalimat untuk petugas.
                $bpjsTidakTerhubung = $code == 408 && str_contains((string) $message, 'cURL error');
                $hasilBatalBpjs = match (true) {
                    $isSuccess => HasilKirim::sukses('Pembatalan antrean diterima BPJS.'),
                    $antreanTidakTerdaftar => HasilKirim::sukses('Antrean tidak terdaftar di BPJS, tidak ada yang dibatalkan.'),
                    $bpjsTidakTerhubung => HasilKirim::gagalSementara('BPJS tidak bisa dihubungi. Klik Batal Layanan lagi.'),
                    default => HasilKirim::gagalSementara("Pembatalan antrean belum diterima BPJS (kode {$code}): {$message}"),
                };

                $this->dispatch('toast', type: $antreanTidakTerdaftar ? 'info' : ($isSuccess ? 'success' : 'error'), title: $antreanTidakTerdaftar ? 'Info' : ($isSuccess ? 'Berhasil' : 'Gagal'),
                    message: $antreanTidakTerdaftar || $bpjsTidakTerhubung ? $hasilBatalBpjs->pesan : "Batal Layanan BPJS: {$message}");
            }

            // 9. Simpan ke DB — lock + patch hanya key taskIdPelayanan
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

            // Balasan BPJS dicatat per kunjungan: menu Batal Layanan SATUSEHAT baru menganggap selesai bila BPJS dan SATUSEHAT beres.
            if ($poliSpesialis && $hasilBatalBpjs) {
                StatusKirimSatuSehat::catat('RJ', (string) $this->rjNo, StatusKirimSatuSehat::BATAL_ANTREAN_BPJS, $hasilBatalBpjs);
            }

            $perluBatalSatuSehat = !empty($data['satusehat']) || StatusKirimSatuSehat::encounterPernahDicoba('RJ', (string) $this->rjNo);
            if (!$perluLaporBpjs && !$perluBatalSatuSehat) {
                $this->dispatch('toast', type: $sudahTercatat ? 'info' : 'success', title: $sudahTercatat ? 'Info' : 'Berhasil', message: $sudahTercatat
                    ? "Batal Layanan sudah tercatat: {$data['taskIdPelayanan']['taskId99']}" : 'Batal Layanan RJ tercatat.');
            }

            // Belum pernah dikirim: dicatat supaya kunjungan ini pindah ke Sudah selesai di menu Batal Layanan SATUSEHAT.
            if (!$perluBatalSatuSehat) {
                StatusKirimSatuSehat::catat('RJ', (string) $this->rjNo, LangkahBatalLayanan::NAMA, HasilKirim::sukses('Belum pernah dikirim ke SATUSEHAT, tidak ada yang dibatalkan.'));
            }

            // SATUSEHAT: langsung, tanpa antrean, supaya petugas tahu hasilnya dan bisa mengulang (keputusan user 2026-12-30).
            // Waktu batal sudah tersimpan di atas, jadi gagal di sini cukup diklik lagi: yang sudah batal tidak dikirim ulang.
            // Masih ada layanan terkirim → Encounter ditunda, kunjungan masuk menu Batal Layanan SATUSEHAT.
            // Pernah dicoba tanpa id tersimpan → id dicari. Belum pernah dikirim = tidak ada yang dikirim.
            if ($perluBatalSatuSehat) {
                $hasilBatalEncounter = app(MesinKirim::class)->jalankan('RJ', 'encounter', (string) $this->rjNo, kirimManual: true);
                $gagalDibatalkan = !$hasilBatalEncounter->berhasil && !$hasilBatalEncounter->sedangDikirim;
                $this->dispatch('toast', type: $hasilBatalEncounter->tipe, title: 'SATUSEHAT', message: $gagalDibatalkan
                    ? "Belum berhasil dibatalkan di SATUSEHAT. Klik Batal Layanan lagi. ({$hasilBatalEncounter->pesan})"
                    : $hasilBatalEncounter->pesan);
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
