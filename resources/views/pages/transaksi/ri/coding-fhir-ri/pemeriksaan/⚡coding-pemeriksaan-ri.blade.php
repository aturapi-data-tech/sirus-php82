<?php
// resources/views/pages/transaksi/ri/coding-fhir-ri/pemeriksaan/coding-pemeriksaan-ri.blade.php
// Coding SATUSEHAT RI — kelompok O. Baca saja: pemeriksaan awal dari Pengkajian Awal Rawat Inap (tanda
// vital, BB/TB, kesadaran, GCS) + jumlah entri Observasi Lanjutan — tiap baris dengan KODE yang dikirim
// kirim-observation RI (peta sama: C01ObservationTandaVital, C03ObservationNyeriKesadaran::kesadaranRi & ::gcs).

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\Options\PengkajianAwalRiOptions;
use App\Support\Terminologi\C01ObservationTandaVital;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;
use App\Support\Terminologi\Z01TampilanCodingObservasi;

new class extends Component {
    use EmrRITrait;

    public ?string $riHdrNo = null;

    /** [['label', 'isi', 'kode'], ...] siap tampil. */
    public array $isianPemeriksaanList = [];

    /** Tabel hanya-baca data yang dikirim otomatis kartu SATUSEHAT RI (Z01TampilanCodingObservasi). */
    public array $observasiTandaVitalList = [];
    public array $pemberianObatList = [];
    public array $oksigenUrinList = [];

    public function mount(?string $riHdrNo = null): void
    {
        $this->riHdrNo = $riHdrNo;
        $dataRI = !empty($riHdrNo) ? ($this->findDataRI($riHdrNo) ?? []) : [];
        $fisik = $dataRI['pengkajianAwalPasienRawatInap']['bagian4PemeriksaanFisik'] ?? [];
        $tandaVital = (array) ($fisik['tandaVital'] ?? []);
        $angkaAtauKosong = fn($nilai) => in_array(trim((string) $nilai), ['', '0'], true) ? '' : trim((string) $nilai);

        $tekananDarah = C01ObservationTandaVital::TEKANAN_DARAH;
        $adaTekananDarah = filled($tandaVital['sistolik'] ?? null) && filled($tandaVital['distolik'] ?? null);
        $isianPemeriksaanList = [
            ['label' => 'Tekanan Darah',
             'isi' => $adaTekananDarah ? $tandaVital['sistolik'] . ' / ' . $tandaVital['distolik'] . ' mmHg' : '',
             'kode' => 'LOINC ' . $tekananDarah['panel']['code'] . ' (' . $tekananDarah['sistolik']['code'] . ' / ' . $tekananDarah['distolik']['code'] . ') · Blood pressure'
                 . ($adaTekananDarah ? '' : ' — kosong, tidak dikirim')],
        ];
        foreach ([...C01ObservationTandaVital::VITAL_TUNGGAL, ...C01ObservationTandaVital::ANTROPOMETRI] as $kunci => $peta) {
            $nilai = $angkaAtauKosong($tandaVital[$kunci] ?? '');
            $isianPemeriksaanList[] = [
                'label' => $peta['label'],
                'isi' => $nilai !== '' ? $nilai . ' ' . $peta['satuanTampil'] : '',
                'kode' => 'LOINC ' . $peta['loinc'] . ' · ' . $peta['display'] . ($nilai !== '' ? '' : ' — kosong, tidak dikirim'),
            ];
        }

        $kunciKesadaran = (string) ($fisik['pemeriksaanSistemOrgan']['neurologi']['tingkatKesadaran']['pilihan'] ?? '');
        $labelKesadaran = PengkajianAwalRiOptions::TINGKAT_KESADARAN[$kunciKesadaran] ?? $kunciKesadaran;
        $nilaiKesadaran = C03ObservationNyeriKesadaran::kesadaranRi($kunciKesadaran, $labelKesadaran)[0]['valueCodeableConcept'] ?? null;
        $isianPemeriksaanList[] = [
            'label' => 'Tingkat Kesadaran',
            'isi' => $labelKesadaran,
            'kode' => $nilaiKesadaran === null ? 'LOINC 67775-7 · Level of responsiveness — kosong, tidak dikirim'
                : 'LOINC 67775-7 · Level of responsiveness' . (isset($nilaiKesadaran['code']) ? ' · nilai SNOMED ' . $nilaiKesadaran['code'] . ' ' . $nilaiKesadaran['display'] : ' · nilai dikirim sebagai teks (tanpa kode)'),
        ];

        // GCS = teks bebas di Pengkajian Awal; yang tak terbaca ditampilkan apa adanya dan ditandai tidak dikirim.
        $teksGcsPengkajianAwal = trim((string) ($fisik['pemeriksaanSistemOrgan']['neurologi']['gcs'] ?? ''));
        $teksGcsDikirim = C03ObservationNyeriKesadaran::teksGcs(C03ObservationNyeriKesadaran::komponenGcsTeks($teksGcsPengkajianAwal));
        $isianPemeriksaanList[] = [
            'label' => 'GCS',
            'isi' => $teksGcsDikirim !== '' ? $teksGcsDikirim : $teksGcsPengkajianAwal,
            'kode' => 'LOINC 9269-2 (9267-6 / 9270-0 / 9268-4) · Glasgow coma score' . match (true) {
                $teksGcsPengkajianAwal === '' => ' — kosong, tidak dikirim',
                $teksGcsDikirim === '' => ' — tidak terbaca, tidak dikirim (tulis seperti E4V5M6)',
                default => '',
            },
        ];

        $this->isianPemeriksaanList = $isianPemeriksaanList;

        // Status terkirim dari catatan yang SAMA dengan kartu kirim: kartu Observation (tandaVitalLanjutanIds;
        // record lama = observationIds tanpa peta → semua terkirim) & kartu Observasi Lanjutan (sekali kirim).
        $satuSehat = $dataRI['satusehat'] ?? [];
        $tandaVitalTerkirim = (!isset($satuSehat['tandaVitalLanjutanIds']) && !empty($satuSehat['observationIds']))
            ? true : (array) ($satuSehat['tandaVitalLanjutanIds'] ?? []);
        $observasi = (array) ($dataRI['observasi'] ?? []);
        $this->observasiTandaVitalList = Z01TampilanCodingObservasi::barisTandaVital((array) ($observasi['observasiLanjutan']['tandaVital'] ?? []), $tandaVitalTerkirim);
        $this->pemberianObatList = Z01TampilanCodingObservasi::barisPemberianObat((array) ($observasi['obatDanCairan']['pemberianObatDanCairan'] ?? []), !empty($satuSehat['observasiLanjutanIds']));
        $this->oksigenUrinList = Z01TampilanCodingObservasi::barisOksigenDanUrin(
            (array) ($observasi['pemakaianOksigen']['pemakaianOksigenData'] ?? []),
            (array) ($observasi['pengeluaranCairan']['pengeluaranCairan'] ?? []),
            !empty($satuSehat['observasiLanjutanIds']),
        );
    }
};
?>
<div class="space-y-3">

<x-border-form title="Pemeriksaan Fisik (Pengkajian Awal)">
    <div class="space-y-2.5">
        @foreach ($isianPemeriksaanList as $isianPemeriksaan)
            <x-satu-sehat.baris-baca :label="$isianPemeriksaan['label']" :isi="$isianPemeriksaan['isi']" :kode="$isianPemeriksaan['kode']" />
        @endforeach
    </div>
</x-border-form>

    <x-satu-sehat.tabel-observasi judul="Observasi Lanjutan — tanda vital per waktu ukur" :baris="$observasiTandaVitalList"
        kosong="Belum ada entri Observasi Lanjutan" />
    <x-satu-sehat.tabel-observasi judul="Pemberian Obat & Cairan (MedicationAdministration)" :baris="$pemberianObatList"
        kosong="Belum ada pemberian obat / cairan" />
    <x-satu-sehat.tabel-observasi judul="Oksigen & Pengeluaran Urin" :baris="$oksigenUrinList"
        kosong="Belum ada pemakaian oksigen / pengeluaran cairan" />
</div>
