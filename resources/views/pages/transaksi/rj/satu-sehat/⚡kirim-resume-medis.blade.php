<?php
// resources/views/pages/transaksi/rj/satu-sehat/kirim-resume-medis.blade.php
// SATUSEHAT · Peta 7. Dokumen → Composition (Resume Medis)
//   Sumber  : id resource terkirim di node satusehat + anamnesa/diagnosis/procedure untuk narasi
//   Kirim   : CompositionTrait::createComposition + G01CompositionResumeMedis → POST Composition · disimpan di satusehat.compositionId
//   Urutan  : PALING AKHIR, sesudah encounter-selesai (finished)
// Step 13 (penutup): Kirim Resume Medis (Composition) — playbook Bab 28, docs §9.4.
//
// Composition adalah INDEKS: isinya referensi resource yang sudah dikirim kartu-kartu
// di atasnya, bukan data baru. Karena itu kartu ini tidak membaca EMR untuk klinisnya —
// semua ID diambil dari node satusehat kunjungan ini. Yang dibaca dari EMR hanya narasi
// "Perjalanan Kunjungan Pasien" (satu-satunya section naratif).
//
// Prasyarat keras: Encounter sudah di-finish. Playbook menempatkan resume medis SETELAH
// kunjungan selesai, dan kartu ini memang dipasang di bawah kartu "Selesaikan Encounter".
//
// Section yang tidak punya sumber TIDAK dikirim (bukan entry kosong — ditolak validator),
// dan jumlahnya dilaporkan di kartu + toast supaya tidak hilang diam-diam.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Computed;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\SATUSEHAT\CompositionTrait;
use App\Support\Terminologi\G01CompositionResumeMedis;

new class extends Component {
    use EmrRJTrait, CompositionTrait;

    public ?string $rjNo = null;

    /** Mode pratinjau saja (layar Coding SATUSEHAT): tombol Kirim disembunyikan, kirim ditolak. */
    public bool $hanyaPratinjau = false;
    public bool $encounterFinished = false;
    public int $count = 0;

    /** Pratinjau dihitung hanya saat dibuka — jangan bebani muat halaman belasan kartu. */
    public bool $pratinjauTerbuka = false;

    public function togglePratinjau(): void
    {
        $this->pratinjauTerbuka = !$this->pratinjauTerbuka;
    }

    /**
     * Bagian Composition yang AKAN terisi, memakai petaEntri() yang SAMA dengan
     * kirim(). Resume Medis tidak mengambil data EMR sendiri — ia merangkum
     * resource yang SUDAH terkirim, jadi yang ditampilkan di sini adalah jumlah
     * rujukan per bagian, bukan isi klinisnya.
     */
    #[Computed]
    public function pratinjau(): array
    {
        if (empty($this->rjNo)) {
            return [];
        }

        $satuSehat = $this->findDataRJ($this->rjNo)['satusehat'] ?? [];
        $baris = [];
        foreach ($this->petaEntri($satuSehat) as $bagian => $rujukan) {
            $jumlah = count($rujukan);
            $baris[] = [
                'label' => $bagian,
                'nilai' => $jumlah > 0 ? $jumlah . ' resource' : '(belum ada — bagian dikosongkan)',
                'ket' => $jumlah > 0 ? implode(', ', array_slice($rujukan, 0, 3)) . ($jumlah > 3 ? ' …' : '') : '',
            ];
        }

        return $baris;
    }

    public int $sectionTerisi = 0;
    public int $sectionTotal = 0;

    public function mount(?string $rjNo = null, bool $hanyaPratinjau = false): void
    {
        $this->hanyaPratinjau = $hanyaPratinjau;
        $this->pratinjauTerbuka = $hanyaPratinjau;
        $this->rjNo = $rjNo;
        $this->sectionTotal = count(G01CompositionResumeMedis::daftarKunci());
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
        $dataRJ = $this->findDataRJ($this->rjNo);
        if (empty($dataRJ)) {
            return;
        }

        $satuSehat = $dataRJ['satusehat'] ?? [];
        $this->encounterFinished = !empty($satuSehat['encounterFinished']);
        $this->count = !empty($satuSehat['compositionId']) ? 1 : 0;

        $entri = $this->petaEntri($satuSehat);
        $this->sectionTerisi = $this->sectionTotal
            - count($this->sectionCompositionKosong($entri, $this->susunNarasi($dataRJ)));
    }

    public function kirimForCurrent(): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        if (empty($this->rjNo)) {
            return;
        }
        $this->kirim($this->rjNo);
        $this->reloadState();
    }

    /**
     * Pembungkus untuk rantai "Kirim Semua": apa pun hasilnya — berhasil, ditolak
     * SATUSEHAT, atau berhenti di guard — langkah ini WAJIB memberi kabar, supaya
     * orkestrator bisa melanjutkan. Tanpa ini rantai menggantung diam-diam pada
     * langkah pertama yang gagal, dan petugas cuma melihat modal yang membeku.
     */
    #[On('ss-resume-medis-rj.kirim')]
    public function kirim(string $rjNo): void
    {
        if ($this->hanyaPratinjau) {
            return;
        }
        $this->kirimInti($rjNo);
        $this->dispatch('rj-satu-sehat.langkah-selesai', langkah: 'resume-medis');
    }

    public function kirimInti(string $rjNo): void
    {
        try {
            $this->initializeSatuSehat();
            $dataRJ = $this->findDataRJ($rjNo);
            if (empty($dataRJ)) { $this->dispatch('toast', type: 'error', message: 'Data RJ tidak ditemukan.'); return; }

            $satuSehat = $dataRJ['satusehat'] ?? [];
            if (empty($satuSehat['encounterId'])) { $this->dispatch('toast', type: 'error', message: 'Kirim Encounter terlebih dahulu.'); return; }
            if (empty($satuSehat['encounterFinished'])) { $this->dispatch('toast', type: 'error', message: 'Selesaikan Encounter dulu — resume medis dikirim setelah kunjungan selesai.'); return; }
            if (!empty($satuSehat['compositionId'])) { $this->dispatch('toast', type: 'info', message: 'Resume medis sudah pernah dikirim.'); return; }

            $patientId = $this->getPatientIHS($dataRJ['regNo'] ?? '');
            if (empty($patientId)) { $this->dispatch('toast', type: 'error', message: 'Patient IHS Number kosong.'); return; }

            $authorId = (string) (DB::table('rsmst_doctors')->where('dr_id', $dataRJ['drId'] ?? '')->value('dr_uuid') ?? '');
            if (empty($authorId)) { $this->dispatch('toast', type: 'error', message: 'IHS dokter (dr_uuid) kosong.'); return; }

            $entri = $this->petaEntri($satuSehat);
            $narasi = $this->susunNarasi($dataRJ);
            $kosong = $this->sectionCompositionKosong($entri, $narasi);
            if (count($kosong) >= $this->sectionTotal) {
                $this->dispatch('toast', type: 'error', message: 'Belum ada resource yang bisa diringkas — kirim data kunjungan lebih dulu.');
                return;
            }

            $respons = $this->createComposition([
                'identifier' => $rjNo,
                'patientId' => $patientId,
                'patientName' => (string) ($dataRJ['regName'] ?? ''),
                'encounterId' => $satuSehat['encounterId'],
                'authorId' => $authorId,
                'authorName' => (string) ($dataRJ['drDesc'] ?? ''),
                'date' => $this->parseDate($dataRJ['rjDate'] ?? '')->toIso8601String(),
                'entri' => $entri,
                'narasi' => $narasi,
            ]);

            if (empty($respons['id'])) { $this->dispatch('toast', type: 'error', message: 'Resume medis gagal: respons tanpa id.'); return; }

            $satuSehat['compositionId'] = $respons['id'];
            $this->saveResult($rjNo, $satuSehat);

            $terisi = $this->sectionTotal - count($kosong);
            $pesan = "Resume medis terkirim — {$terisi} dari {$this->sectionTotal} bagian terisi.";
            if ($kosong !== []) {
                $pesan .= ' Tidak terisi: ' . implode(', ', array_slice($kosong, 0, 4))
                    . (count($kosong) > 4 ? ', dan ' . (count($kosong) - 4) . ' lainnya.' : '.');
            }
            $this->dispatch('toast', type: 'success', message: $pesan);
            $this->dispatch('rj-satu-sehat.refresh', rjNo: $rjNo);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Resume medis gagal: ' . $e->getMessage());
        }
    }

    /**
     * Node satusehat → slot section resume medis.
     *
     * Yang belum punya sumber di RJ sengaja tidak diisi: obat pulang, diet, edukasi.
     */
    private function petaEntri(array $satuSehat): array
    {
        $ref = fn(string $tipe, $nilai) => collect(is_array($nilai) ? $nilai : [$nilai])
            ->filter(fn($satu) => is_string($satu) && trim($satu) !== '')
            ->map(fn($satu) => $tipe . '/' . $satu)
            ->values()
            ->all();

        return [
            'keluhanUtama' => $ref('Condition', $satuSehat['chiefComplaintId'] ?? []),
            'keluhanPenyerta' => $ref('Condition', $satuSehat['keluhanPenyertaIds'] ?? []),
            'riwayatPenyakitSekarang' => $ref('Condition', $satuSehat['riwayatPenyakitSekarangIds'] ?? []),
            'riwayatPenyakitTerdahulu' => $ref('Condition', $satuSehat['riwayatPenyakitDahuluIds'] ?? []),
            'riwayatPenyakitKeluarga' => $ref('FamilyMemberHistory', $satuSehat['riwayatPenyakitKeluargaIds'] ?? []),
            'riwayatPengobatan' => $ref('MedicationStatement', $satuSehat['riwayatPengobatanIds'] ?? []),
            'riwayatAlergi' => array_merge($ref('AllergyIntolerance', $satuSehat['allergyId'] ?? []), $ref('AllergyIntolerance', $satuSehat['allergyIds'] ?? [])),
            'tandaVital' => $ref('Observation', $satuSehat['observationIds'] ?? []),
            'headToToe' => $ref('Observation', $satuSehat['headToToeIds'] ?? []),
            // Risiko jatuh & skrining gizi = asesmen fungsional berskala; playbook
            // mencontohkan status psikologis, tapi slot LOINC 47420-5 inilah rumahnya.
            'pemeriksaanFungsional' => array_merge(
                $ref('Observation', $satuSehat['penilaianObservationIds'] ?? []),
                $ref('Observation', $satuSehat['statusPsikologisIds'] ?? []), // bab 5: status psikologis
            ),
            'hasilLab' => array_merge(
                $ref('ServiceRequest', $satuSehat['labServiceRequestIds'] ?? []),
                $ref('Specimen', $satuSehat['labSpecimenIds'] ?? []),
                $ref('Observation', $satuSehat['labObservationIds'] ?? []),
                $ref('DiagnosticReport', $satuSehat['labDiagnosticReportIds'] ?? []),
            ),
            'hasilRadiologi' => array_merge(
                $ref('ServiceRequest', $satuSehat['radServiceRequestIds'] ?? []),
                $ref('DiagnosticReport', $satuSehat['radDiagnosticReportIds'] ?? []),
            ),
            // RJ tidak memisahkan diagnosis masuk & akhir. Diagnosa yang tercatat dipakai
            // sebagai diagnosis akhir — konsisten dengan Encounter.diagnosis use=DD saat finish.
            'diagnosisAkhir' => array_merge(
                $ref('Condition', $satuSehat['conditionIds'] ?? []),
                $ref('ClinicalImpression', $satuSehat['clinicalImpressionId'] ?? []),
            ),
            'tindakan' => $ref('Procedure', $satuSehat['procedureIds'] ?? []),
            'kondisiPulang' => $ref('Condition', $satuSehat['kondisiPulangId'] ?? []),
            'rencanaTindakLanjut' => $ref('ServiceRequest', $satuSehat['rencanaTindakLanjutId'] ?? []),
            'obatSaatKunjungan' => array_merge(
                $ref('MedicationRequest', $satuSehat['medicationRequestIds'] ?? []),
                $ref('MedicationDispense', $satuSehat['medicationDispenseIds'] ?? []),
            ),
        ];
    }

    /** Narasi section "Perjalanan Kunjungan Pasien" (satu-satunya yang naratif). */
    private function susunNarasi(array $dataRJ): string
    {
        $bagian = [];

        $keluhan = trim((string) ($dataRJ['anamnesa']['keluhanUtama']['keluhanUtama'] ?? ''));
        if ($keluhan !== '') {
            $bagian[] = 'Keluhan utama: ' . $keluhan . '.';
        }

        $keluhanPenyerta = trim((string) ($dataRJ['anamnesa']['keluhanPenyerta']['keluhanPenyerta'] ?? ''));
        if ($keluhanPenyerta !== '') {
            $bagian[] = 'Keluhan penyerta: ' . $keluhanPenyerta . '.';
        }

        $diagnosaList = [];
        foreach ($dataRJ['diagnosis'] ?? [] as $diagnosa) {
            $kode = trim((string) ($diagnosa['icdX'] ?? ($diagnosa['diagId'] ?? '')));
            $deskripsi = trim((string) ($diagnosa['diagDesc'] ?? ''));
            if ($kode !== '' || $deskripsi !== '') {
                $diagnosaList[] = trim("{$kode} - {$deskripsi}", ' -');
            }
        }
        if ($diagnosaList !== []) {
            $bagian[] = 'Diagnosis: ' . implode('; ', $diagnosaList) . '.';
        }

        $tindakanList = [];
        foreach ($dataRJ['procedure'] ?? [] as $tindakan) {
            $deskripsi = trim((string) ($tindakan['procedureDesc'] ?? ''));
            if ($deskripsi !== '') {
                $tindakanList[] = $deskripsi;
            }
        }
        if ($tindakanList !== []) {
            $bagian[] = 'Tindakan: ' . implode('; ', $tindakanList) . '.';
        }

        return implode(' ', $bagian);
    }

    private function getPatientIHS(string $regNo): string
    {
        if (empty($regNo)) return '';
        return (string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('patient_uuid') ?? '');
    }

    private function saveResult(string $rjNo, array $satuSehat): void
    {
        DB::transaction(function () use ($rjNo, $satuSehat) {
            $this->lockRJRow($rjNo);
            $data = $this->findDataRJ($rjNo);
            $data['satusehat'] = $satuSehat;
            $this->updateJsonRJ($rjNo, $data);
        });
    }

    private function parseDate(string $teksTanggal): Carbon
    {
        if (empty($teksTanggal)) throw new \RuntimeException('tanggal sumber kosong — lengkapi datanya di EMR dulu (tidak diisi jam sekarang).');
        try { return Carbon::createFromFormat('d/m/Y H:i:s', $teksTanggal); } catch (\Throwable) {
            try { return Carbon::parse($teksTanggal); } catch (\Throwable) { throw new \RuntimeException("tanggal '{$teksTanggal}' tidak terbaca — betulkan datanya di EMR dulu (tidak diisi jam sekarang)."); }
        }
    }
};
?>

<div class="{{ $hanyaPratinjau
    ? 'p-3 border border-brand-green/30 rounded-xl bg-brand-green/5 dark:bg-brand-green/10 dark:border-brand-green/50'
    : 'p-4 bg-canvas border-2 border-teal-300 shadow-sm rounded-xl dark:bg-gray-900 dark:border-teal-700' }}">
    <div class="flex items-center justify-between">
        <div class="flex items-center gap-3">
            @unless ($hanyaPratinjau)
            <div
                class="flex items-center justify-center w-8 h-8 rounded-full {{ $count > 0 ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-teal-100 text-teal-600 dark:bg-teal-900/30 dark:text-teal-400' }}">
                <span class="text-sm font-bold">15</span>
            </div>
            @endunless
            <div>
                <div class="{{ $hanyaPratinjau ? 'text-xs font-semibold tracking-wide uppercase text-brand-green dark:text-brand-lime' : 'font-semibold text-ink dark:text-gray-100' }}">Resume Medis</div>
                <div class="text-xs text-muted dark:text-gray-400">
                    Ringkasan kunjungan (Composition) — merangkum resource yang sudah terkirim.
                </div>
                <div class="mt-1 text-xs {{ $count > 0 ? 'text-success' : 'text-muted-soft' }}">
                    {{ $count > 0 ? 'terkirim · ' : '' }}{{ $sectionTerisi }} dari {{ $sectionTotal }} bagian terisi
                    @if (!$encounterFinished)
                        · <span class="text-warning-deep dark:text-amber-300">menunggu Encounter diselesaikan</span>
                    @endif
                </div>
            </div>
        </div>
        @unless ($hanyaPratinjau)
        <x-primary-button type="button" wire:click="kirimForCurrent" wire:loading.attr="disabled"
            :disabled="!$encounterFinished"
            class="{{ $count > 0 ? '!bg-emerald-600' : '!bg-teal-600 hover:!bg-teal-700' }}">
            <span wire:loading.remove wire:target="kirimForCurrent,kirim">
                    <span class="inline-flex items-center gap-1.5">
                        <x-satu-sehat.ikon-tombol :selesai="$count > 0" jenis="kirim" />
                        {{ $count > 0 ? 'Terkirim' : 'Kirim' }}
                    </span>
                </span>
            <span wire:loading wire:target="kirimForCurrent,kirim"><x-loading />...</span>
        </x-primary-button>
        @endunless
    </div>

    <x-satu-sehat.pratinjau :terbuka="$pratinjauTerbuka" :ringkas="$hanyaPratinjau"
        :baris="$pratinjauTerbuka ? $this->pratinjau : []"
        kosong="Belum ada resource terkirim untuk dirangkum — kirim langkah-langkah di atas dulu." />
</div>
