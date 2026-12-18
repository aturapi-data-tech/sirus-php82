<?php
// resources/views/pages/transaksi/rj/satu-sehat/kirim-encounter.blade.php
// SATUSEHAT · Peta 2. Encounter → Encounter (AMB; arrived → in-progress → finished)
//   Sumber  : rjDate, taskIdPelayanan.taskId4/5/7, passStatus·kunjunganId·postInap, perencanaan.tindakLanjut; IHS dari rsmst_pasiens/doctors/polis
//   Kirim   : bagian kirim: EncounterTrait::createNewEncounter + startRoomEncounter + B01EncounterNovelty → POST/PUT Encounter · bagian selesai: siapkanFinishEncounter + B02EncounterDischargeDisposition → PUT finished · disimpan di satusehat.encounterId/encounterInProgress/encounterFinished/kebaruan
//   Urutan  : kirim = PERTAMA; selesai (encounter-selesai) = sesudah kondisi-pulang & condition, sebelum resume-medis

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\IhsPasienSatuSehat;
use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Support\Terminologi\B02EncounterDischargeDisposition;
use App\Support\Terminologi\B01EncounterNovelty;

new class extends Component {
    // EmrUGDTrait HANYA untuk transferKeUgd() (baca Jam Datang UGD tujuan) — pola sama
    // transfer-rj-ke-ugd-actions yang memakai EmrRJTrait + EmrUGDTrait bersamaan.
    use EmrRJTrait, EmrUGDTrait, MasterPasienTrait, EncounterTrait;

    public ?string $rjNo = null;
    public ?string $encounterId = null;
    public bool $encounterInProgress = false;
    public bool $encounterFinished = false;

    /**
     * Kartu mana yang dirender: 'kirim' (langkah 1, paling atas) atau 'selesai'
     * (Selesaikan Encounter, dipasang paling bawah setelah semua resource dikirim).
     * Satu komponen dua kartu supaya logika Encounter tetap di satu berkas —
     * induk merender komponen ini dua kali dengan $bagian berbeda.
     */
    public string $bagian = 'kirim';

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Identitas kunjungan yang AKAN dikirim. Tanggal ditampilkan apa adanya dari
     * basis data — kalau kosong, di situlah Kirim akan berhenti, dan pratinjau ini
     * memperlihatkan sebabnya sebelum tombol ditekan.
     */
    /**
     * Cara keluar yang akan ikut saat Finish (dari Tindak Lanjut di Perencanaan).
     * null = belum diisi → kartu memperingatkan SEBELUM tombol ditekan.
     */
    #[Computed]
    public function caraKeluar(): ?string
    {
        if (empty($this->rjNo) || $this->bagian !== 'selesai') {
            return null;
        }

        return $this->caraKeluarRj((string) $this->rjNo, $this->findDataRJ($this->rjNo))['text'] ?? null;
    }

    /**
     * Tautan transfer kasir RJ → UGD (rstxn_ugdbiayaselamadirjs, ditulis transfer-rj-ke-ugd-actions).
     *
     * @return array{ugdRjNo: string, jamDatang: string}|null null = pasien tidak dipindah ke UGD
     */
    private function transferKeUgd(string $rjNo): ?array
    {
        $ugdRjNo = DB::table('rstxn_ugdbiayaselamadirjs')->where('rj_no', $rjNo)->value('rj_no_rsugd');
        if (blank($ugdRjNo)) {
            return null;
        }

        // Jam tiba di IGD = akhir layanan RJ. Kasir tak menyimpan jam transfer (rj_date UGD
        // disalin dari RJ), jadi dipakai Jam Datang di Pengkajian Perawat UGD tujuan.
        $dataUGD = $this->findDataUGD((string) $ugdRjNo);

        return [
            'ugdRjNo' => (string) $ugdRjNo,
            'jamDatang' => trim((string) ($dataUGD['anamnesa']['pengkajianPerawatan']['jamDatang'] ?? '')),
        ];
    }

    /** Cara keluar Encounter RJ — satu sumber untuk pratinjau kartu & finish. */
    private function caraKeluarRj(string $rjNo, array $dataRJ): ?array
    {
        $transfer = $this->transferKeUgd($rjNo);
        if ($transfer !== null) {
            return B02EncounterDischargeDisposition::pindahKeIgd($transfer['ugdRjNo']);
        }

        $tindakLanjut = $dataRJ['perencanaan']['tindakLanjut'] ?? [];

        return B02EncounterDischargeDisposition::rawatJalan(
            $tindakLanjut['tindakLanjut'] ?? null, $tindakLanjut['keteranganTindakLanjut'] ?? null
        );
    }

    /**
     * Jam pasien masuk ruang periksa = TaskId4 (mulai dilayani poli), dari JSON kunjungan.
     * Dulu in-progress memakai rjDate (jam daftar), sehingga waktu tunggu poli hilang di SATUSEHAT.
     */
    private function jamMasukRuang(array $dataRJ): string
    {
        return trim((string) ($dataRJ['taskIdPelayanan']['taskId4'] ?? ''));
    }

    /**
     * Kirim status in-progress. Jam = TaskId4, dijepit agar tidak mendahului jam daftar
     * (data waktu bisa tak rapi; SATUSEHAT menolak riwayat status yang mundur).
     */
    private function kirimMasukRuang(array &$satuSehat, string $jamMasukRuang, Carbon $rjDate, string $locationId): void
    {
        $mulaiIso = $this->waktuTerakhir($rjDate->toIso8601String(), $this->parseDate($jamMasukRuang)->toIso8601String());
        $this->startRoomEncounter($satuSehat['encounterId'], [
            'startDate' => $mulaiIso,
            'locationId' => $locationId,
        ]);
        $satuSehat['encounterInProgress'] = true;
    }

    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $data = $this->findDataRJ($this->rjNo);
        $tanggal = trim((string) ($data['rjDate'] ?? ''));
        $jamMasukRuang = $this->jamMasukRuang($data);

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($data['regName'] ?? '-'),
             'ket' => 'No. RM ' . ($data['regNo'] ?? '-')],
            ['label' => 'Dokter', 'nilai' => (string) ($data['drDesc'] ?? '-')],
            ['label' => 'Waktu mulai (period.start)',
             'nilai' => $tanggal ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggal ? 'status arrived (jam pendaftaran); dibekukan di SATUSEHAT begitu Encounter terbentuk' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Masuk ruang periksa (in-progress)',
             'nilai' => $jamMasukRuang ?: '(belum ada TaskId4)',
             'ket' => $jamMasukRuang ? 'TaskId4: mulai dilayani poli' : 'dikirim menyusul begitu pasien dipanggil poli'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'AMB (rawat jalan)'],
            ...B01EncounterNovelty::ringkas(B01EncounterNovelty::rawatJalan($data)),
        ];
    }


    public function mount(?string $rjNo = null, string $bagian = 'kirim'): void
    {
        $this->rjNo = $rjNo;
        $this->bagian = $bagian;
        $this->reloadState();
    }

    #[On('rj-satu-sehat.refresh')]
    public function onRefresh(string $rjNo): void
    {
        if ((string) $this->rjNo !== $rjNo) {
            return;
        }
        $this->reloadState();
    }

    private function reloadState(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $data = $this->findDataRJ($this->rjNo);
        if (empty($data)) {
            return;
        }
        $satuSehat = $data['satusehat'] ?? [];
        $this->encounterId = $satuSehat['encounterId'] ?? null;
        $this->encounterInProgress = !empty($satuSehat['encounterInProgress']);
        $this->encounterFinished = !empty($satuSehat['encounterFinished']);
    }

    public function kirimForCurrent(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $this->kirim($this->rjNo);
        $this->reloadState();
    }

    public function finishForCurrent(): void
    {
        if (empty($this->rjNo)) {
            return;
        }
        $this->finish($this->rjNo);
        $this->reloadState();
    }

    /**
     * Pembungkus untuk rantai "Kirim Semua": apa pun hasilnya — berhasil, ditolak
     * SATUSEHAT, atau berhenti di guard — langkah ini WAJIB memberi kabar, supaya
     * orkestrator bisa melanjutkan. Tanpa ini rantai menggantung diam-diam pada
     * langkah pertama yang gagal, dan petugas cuma melihat modal yang membeku.
     */
    #[On('ss-encounter-rj.kirim')]
    public function kirim(string $rjNo): void
    {
        $this->kirimInti($rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'encounter');
    }

    public function kirimInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            [$dataRJ, $pasien, $satuSehat] = $this->loadData($rjNo);

            // Ambil 3 IHS (patient/dokter/poli) dari DB — pola sama rujukan-kompetensi.
            $regNo = $dataRJ['regNo'] ?? '';
            $patientId = $regNo ? (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '') : '';

            // IHS kosong: coba cari/daftarkan dulu, dengan aturan pengaman yang sama dengan Master Pasien.
            $hasilIhs = null;
            if (empty($patientId) && $regNo) {
                $hasilIhs = (new IhsPasienSatuSehat())->pastikanDariMaster((string) $regNo);
                $patientId = (string) ($hasilIhs['ihs'] ?? '');
            }

            $drId = $dataRJ['drId'] ?? '';
            $practitionerId = $drId ? (string) (DB::table('rsmst_doctors')->where('dr_id', $drId)->value('dr_uuid') ?? '') : '';

            $poliId = $dataRJ['poliId'] ?? '';
            $locationId = $poliId ? (string) (DB::table('rsmst_polis')->where('poli_id', $poliId)->value('poli_uuid') ?? '') : '';

            if (empty($patientId)) {
                $this->dispatch('toast', type: 'error',
                    message: 'Patient IHS Number kosong. ' . ($hasilIhs['pesan'] ?? 'Daftarkan pasien ke SATUSEHAT dulu via Master Pasien.'));
                return;
            }
            if (empty($practitionerId)) {
                $this->dispatch('toast', type: 'error', message: 'Dokter IHS Number kosong.');
                return;
            }
            if (empty($locationId)) {
                $this->dispatch('toast', type: 'error', message: 'Poli IHS Number kosong.');
                return;
            }

            // Tanggal kunjungan kosong = parseDate() diam-diam memakai now(), sehingga
            // period.start terisi JAM PETUGAS MENEKAN TOMBOL, bukan jam kunjungan. Waktu
            // itu lalu DIBEKUKAN di SATUSEHAT begitu Encounter terbentuk dan tak bisa
            // dikoreksi belakangan. Akibatnya berantai: Finish memakai jam layanan
            // sesungguhnya (taskId7/taskId5) yang bisa lebih awal → melanggar constraint
            // start<=end, dan seluruh resource yang menempel ikut salah waktu.
            // Lebih baik ditolak di sini supaya tanggalnya dibetulkan lebih dulu.
            $tanggalKunjungan = trim((string) ($dataRJ['rjDate'] ?? ''));
            if ($tanggalKunjungan === '') {
                $this->dispatch('toast', type: 'error',
                    message: 'Tanggal kunjungan (rj_date) kosong — betulkan dulu di pendaftaran sebelum kirim Encounter.');
                return;
            }

            $rjDate = $this->parseDate($tanggalKunjungan);

            if (!empty($satuSehat['encounterId']) && !empty($satuSehat['encounterInProgress'])) {
                $this->dispatch('toast', type: 'info', message: 'Encounter sudah terkirim (datang + masuk ruang periksa).');
                return;
            }

            // Status pengunjung baru/lama dari JSON kunjungan (toggle Pasien Baru di pendaftaran).
            $kebaruan = B01EncounterNovelty::rawatJalan($dataRJ);

            if (empty($satuSehat['encounterId'])) {
                $respons = $this->createNewEncounter([
                    'encounterId' => 'RJ-' . $rjNo,
                    'patientId' => $patientId,
                    'patientName' => $pasien['regName'] ?? '',
                    'practitionerId' => $practitionerId,
                    'practitionerName' => $dataRJ['drDesc'] ?? '',
                    'locationId' => $locationId,
                    'class_code' => 'AMB',
                    'startDate' => $rjDate->toIso8601String(),
                    'kebaruan' => $kebaruan,
                ]);
                $satuSehat['encounterId'] = $respons['id'] ?? null;
                $satuSehat['kebaruan'] = $kebaruan;
                // Simpan SEGERA: bila langkah in-progress di bawah gagal, id ini tetap tercatat
                // dan kirim ulang tidak membuat Encounter kedua.
                $this->saveResult($rjNo, $dataRJ, $satuSehat);
            }

            // in-progress hanya bila TaskId4 sudah tercatat — belum dipanggil poli = menyusul.
            $jamMasukRuang = $this->jamMasukRuang($dataRJ);
            if (!empty($satuSehat['encounterId']) && $jamMasukRuang === '') {
                $this->dispatch('toast', type: 'info',
                    message: 'Encounter terkirim (status datang): ' . $satuSehat['encounterId'] . '. Masuk ruang periksa menyusul setelah TaskId4 (pasien dipanggil poli) tercatat — tekan Kirim lagi.');
                $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
                return;
            }
            if (!empty($satuSehat['encounterId'])) {
                $this->kirimMasukRuang($satuSehat, $jamMasukRuang, $rjDate, $locationId);
            }

            $this->saveResult($rjNo, $dataRJ, $satuSehat);
            $this->dispatch('toast', type: 'success', message: 'Encounter berhasil dikirim: ' . ($satuSehat['encounterId'] ?? '-'));
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Encounter gagal: ' . $e->getMessage());
        }
    }

    /** Pembungkus rantai — lihat catatan di kirim(). */
    #[On('ss-encounter-rj.finish')]
    public function finish(string $rjNo): void
    {
        $this->finishInti($rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'encounter-selesai');
    }

    public function finishInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            [$dataRJ, , $satuSehat] = $this->loadData($rjNo);

            if (empty($satuSehat['encounterId'])) {
                $this->dispatch('toast', type: 'error', message: 'Encounter belum dibuat.');
                return;
            }
            if (!empty($satuSehat['encounterFinished'])) {
                $this->dispatch('toast', type: 'info', message: 'Encounter sudah finished.');
                return;
            }

            // Belum masuk ruang periksa (TaskId4 belum ada saat Kirim): lengkapi dulu sebelum finish.
            // TaskId4 tetap kosong → cadangan jam daftar (data, bukan jam sekarang), dengan peringatan.
            $catatanMasukRuang = '';
            if (empty($satuSehat['encounterInProgress'])) {
                $tanggalKunjungan = trim((string) ($dataRJ['rjDate'] ?? ''));
                $jamMasukRuang = $this->jamMasukRuang($dataRJ) ?: $tanggalKunjungan;
                if ($this->jamMasukRuang($dataRJ) === '') {
                    $catatanMasukRuang = ' Catatan: TaskId4 kosong, jam masuk ruang periksa = jam daftar.';
                }
                $poliId = $dataRJ['poliId'] ?? '';
                $locationId = $poliId ? (string) (DB::table('rsmst_polis')->where('poli_id', $poliId)->value('poli_uuid') ?? '') : '';
                $this->kirimMasukRuang($satuSehat, $jamMasukRuang, $this->parseDate($tanggalKunjungan), $locationId);
                $this->saveResult($rjNo, $dataRJ, $satuSehat);
            }

            // Waktu selesai = jam layanan berakhir, bukan now() (jam petugas mengklik):
            // task 7 (obat diserahkan), atau task 5 (keluar poli) bila tak ada obat.
            // Pasien yang ditransfer ke UGD sering tak punya task 5/7 → cadangan = jam tiba di IGD.
            $task = $dataRJ['taskIdPelayanan'] ?? [];
            $transfer = $this->transferKeUgd($rjNo);
            $waktuSelesai = trim((string) ($task['taskId7'] ?? '')) ?: trim((string) ($task['taskId5'] ?? ''))
                ?: (string) ($transfer['jamDatang'] ?? '');
            if ($waktuSelesai === '') {
                $this->dispatch('toast', type: 'error', message: $transfer !== null
                    ? "Pasien dipindah ke UGD #{$transfer['ugdRjNo']}, tapi Jam Datang di Pengkajian Perawat UGD belum diisi — Encounter RJ tidak di-finish (jam sekarang tidak relevan)."
                    : 'Jam selesai layanan (task 7 / task 5) belum tercatat — Encounter tidak di-finish (jam sekarang tidak relevan).');
                return;
            }
            $akhirIso = $this->parseDate($waktuSelesai)->toIso8601String();

            // Encounter.diagnosis wajib (RuleNumber 10457) dan harus merujuk Condition yang
            // sudah dikirim — tolak lebih dulu, jangan kirim lalu pasti ditolak server.
            $conditionIdList = $satuSehat['conditionIds'] ?? [];
            if (empty($conditionIdList)) {
                $this->dispatch('toast', type: 'error',
                    message: 'Kirim Diagnosa (Condition) dulu — SATUSEHAT mewajibkan Encounter.diagnosis saat finish.');
                return;
            }

            // statusHistory tiap entri wajib start+end (Rule 10122) — dirapikan di trait.
            $encounterTersimpan = $this->siapkanFinishEncounter(
                $this->getEncounter($satuSehat['encounterId']), $akhirIso, $conditionIdList,
                $satuSehat['chiefComplaintId'] ?? null
            );

            // Cara keluar (Playbook RJ bab 26–27): transfer ke UGD (data kasir) → "Dipindahkan ke IGD";
            // selain itu dari Tindak Lanjut di Perencanaan. Kosong/tak dikenal → field TIDAK diisi
            // (jangan menebak), tapi dilaporkan.
            $caraKeluar = $this->caraKeluarRj($rjNo, $dataRJ);
            if ($caraKeluar !== null) {
                $encounterTersimpan['hospitalization']['dischargeDisposition'] = $caraKeluar;
            }

            // Status pengunjung ikut dilengkapi — Encounter yang terbentuk sebelum extension
            // ini dipakai jadi ikut membawanya. Nilai yang sudah dikirim saat create dipakai lagi.
            $kebaruan = $satuSehat['kebaruan'] ?? B01EncounterNovelty::rawatJalan($dataRJ);
            $encounterTersimpan = $this->pasangKebaruan($encounterTersimpan, $kebaruan);
            $satuSehat['kebaruan'] = $kebaruan;

            $this->makeRequest('put', "Encounter/{$satuSehat['encounterId']}", $encounterTersimpan);

            $satuSehat['encounterFinished'] = true;

            $this->saveResult($rjNo, $dataRJ, $satuSehat);
            $caraKeluar !== null
                ? $this->dispatch('toast', type: $catatanMasukRuang === '' ? 'success' : 'warning', message: 'Encounter finished — cara keluar: ' . $caraKeluar['text'] . '.' . $catatanMasukRuang)
                : $this->dispatch('toast', type: 'warning', message: 'Encounter finished, tapi TANPA cara keluar: Tindak Lanjut di Perencanaan belum diisi.' . $catatanMasukRuang);
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Finish Encounter gagal: ' . $e->getMessage());
        }
    }

    private function loadData(string $rjNo): array
    {
        $dataRJ = $this->findDataRJ($rjNo);
        if (empty($dataRJ)) {
            throw new \RuntimeException('Data RJ tidak ditemukan.');
        }
        $pasienData = $this->findDataMasterPasien($dataRJ['regNo'] ?? '');
        $pasien = $pasienData['pasien'] ?? [];
        return [$dataRJ, $pasien, $dataRJ['satusehat'] ?? []];
    }

    private function saveResult(string $rjNo, array $dataRJ, array $satuSehat): void
    {
        DB::transaction(function () use ($rjNo, $satuSehat) {
            $this->lockRJRow($rjNo);
            $data = $this->findDataRJ($rjNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonRJ($rjNo, $data);
        });
    }

    private function getIHS(string $table, string $col, string $nilai): string
    {
        if (empty($nilai)) {
            return '';
        }
        $uuidCol = match ($table) {
            'rsmst_doctors' => 'dr_uuid',
            'rsmst_polis' => 'poli_uuid',
            'rsmst_pasiens' => 'patient_uuid',
            default => 'dr_uuid',
        };
        return (string) (DB::table($table)->where($col, $nilai)->value($uuidCol) ?? '');
    }

    private function parseDate(string $teksTanggal): Carbon
    {
        if (empty($teksTanggal)) {
            throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).');
        }
        try {
            return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal);
        } catch (\Throwable) {
            try {
                return Carbon::parse($teksTanggal);
            } catch (\Throwable) {
                throw new \RuntimeException("tanggal '{$teksTanggal}' tidak terbaca — betulkan datanya di EMR dulu (tidak diisi jam sekarang).");
            }
        }
    }
};
?>

<div class="space-y-3">
    @if ($bagian !== 'selesai')
    {{-- Step 1: Encounter --}}
    <div class="p-4 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div
                    class="flex items-center justify-center w-8 h-8 rounded-full {{ !empty($encounterId) ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
                    <span class="text-sm font-bold">1</span>
                </div>
                <div>
                    <div class="font-semibold text-ink dark:text-gray-100">Encounter</div>
                    <div class="text-xs text-muted dark:text-gray-400">Kunjungan pasien ke RS.</div>
                    @if (!empty($encounterId))
                        <div class="mt-1 font-mono text-xs text-success dark:text-success">
                            ID: {{ $encounterId }}
                        </div>
                        @if (!$encounterInProgress)
                            <div class="text-xs text-warning-deep dark:text-amber-200">Status datang terkirim — masuk ruang periksa menunggu TaskId4.</div>
                        @endif
                    @endif
                </div>
            </div>
            <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled"
                class="!bg-teal-600 hover:!bg-teal-700 {{ !empty($encounterId) && $encounterInProgress ? '!bg-emerald-600' : '' }}">
                <span wire:loading.remove wire:target="kirimForCurrent,kirim">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="!empty($encounterId) && $encounterInProgress" jenis="kirim" />
                        {{ empty($encounterId) ? 'Kirim' : ($encounterInProgress ? 'Terkirim' : 'Kirim Masuk Ruang') }}
                    </span>
                </span>
                <span wire:loading wire:target="kirimForCurrent,kirim"><x-loading />...</span>
            </x-primary-button>
        </div>

        <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka"
            :baris="$pratinjauTerbuka ? $this->pratinjau : []"
            kosong="Data kunjungan belum lengkap — lihat pesan saat menekan Kirim." />
    </div>
    @endif

    {{-- Selesaikan Encounter — kartu penutup, dirender oleh instance $bagian='selesai'
         yang dipasang paling bawah di modal (baru muncul setelah encounter ada). --}}
    @if ($bagian === 'selesai' && !empty($encounterId))
        <div class="flex items-center justify-between p-4 bg-canvas border-2 border-teal-300 shadow-sm rounded-xl dark:bg-gray-900 dark:border-teal-700">
            <div class="flex items-center gap-3">
                <div
                    class="flex items-center justify-center w-8 h-8 rounded-full {{ $encounterFinished ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-teal-100 text-teal-600 dark:bg-teal-900/30 dark:text-teal-400' }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                    </svg>
                </div>
                <div>
                    <div class="font-semibold text-ink dark:text-gray-100">Selesaikan Encounter</div>
                    <div class="text-xs text-muted dark:text-gray-400">Update status encounter menjadi finished.</div>
                    @if ($this->caraKeluar)
                        <div class="text-xs text-body dark:text-gray-300">Cara keluar: {{ $this->caraKeluar }}</div>
                    @else
                        <div class="text-xs text-warning-deep dark:text-amber-200">Cara keluar kosong — isi Tindak Lanjut di Perencanaan EMR dulu.</div>
                    @endif
                </div>
            </div>
            <x-primary-button type="button" wire:click="finishForCurrent" wire:loading.attr="disabled"
                class="{{ $encounterFinished ? '!bg-emerald-600' : '!bg-teal-600 hover:!bg-teal-700' }}">
                <span wire:loading.remove wire:target="finishForCurrent,finish">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="$encounterFinished" jenis="finish" />
                        {{ $encounterFinished ? 'Selesai' : 'Finish' }}
                    </span>
                </span>
                <span wire:loading wire:target="finishForCurrent,finish"><x-loading />...</span>
            </x-primary-button>
        </div>
    @endif
</div>
