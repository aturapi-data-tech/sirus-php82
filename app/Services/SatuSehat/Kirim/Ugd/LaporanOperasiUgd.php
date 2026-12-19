<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 7. Dokumen → Composition (Laporan Operasi, LOINC 11504-8 Surgical operation note)
// │ Jalur       : UGD
// │ Arah data   : modul dokumen UGD (Pelayanan Bedah): laporanOperasiUGD[] (inti, kunci entri createdAt, final =
// │               TTD operator operatorTtd/operatorTtdCode) + laporanAnestesiUGD[] & instruksiPascaBedahUGD[] yang
// │               sudah TTD (ttd, dipasangkan menurut tanggal; kunjungan dengan satu laporan operasi → semuanya ke
// │               laporan itu). Isian ketiga node sama persis dengan versi RJ.
// │ Menunjuk ke : Patient · Encounter · Practitioner (author = operator yang TTD) · Organization (custodian) ·
// │               Condition (entry diagnosa pasca operasi) · AllergyIntolerance (entry alergi)
// │ Urutan kirim: sesudah condition & allergy (entry menunjuk ke keduanya); boleh sesudah Encounter finished
// │ Simpan key  : satusehat.laporanOperasiIdPerEntri · laporanOperasiSidikPerEntri · laporanOperasiDibatalkan
// │ Dipakai oleh: kartu umum (jalur UGD) · pemicu TTD operator / hapus entri di modul dokumen UGD
// │ Catatan     : padanan LaporanOperasiRj (bentuk payload sama, diterima staging). Identifier
// │               `UGD-{rjNo}-LAPOP-{createdAt angka}`. Author = IHS operator (IhsPetugas) → cadangan dokter UGD.
// │               Satu Composition per entri FINAL; dikoreksi sesudah Buka Kunci → PUT (sidik); entri dihapus →
// │               PUT status `entered-in-error`. OPSIONAL — tanpa entri final = dilewati.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\CompositionTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\IhsPetugas;

/** Laporan Operasi UGD → satu Composition per laporan yang sudah ditandatangani operator. */
class LaporanOperasiUgd extends LangkahKirim
{
    use CompositionTrait;

    private const LOINC = 'http://loinc.org';

    /** Section Laporan Operasi — urutan tampil. [kunci, LOINC, display LOINC, judul section]. */
    private const SECTION_LAPORAN_OPERASI = [
        ['diagnosaPraOperasi', '10219-4', 'Surgical operation note preoperative diagnosis Narrative', 'Diagnosa pra-operasi'],
        ['ringkasanOperasi', '10223-6', 'Surgical operation note surgical procedure Narrative', 'Ringkasan utama prosedur operasi'],
        ['narasiTeknis', '29554-3', 'Procedure Narrative', 'Narasi teknis detail prosedur'],
        ['anestesi', '59774-0', 'Procedure anesthesia Narrative', 'Anestesi'],
        ['komplikasi', '55109-3', 'Complications Document', 'Komplikasi'],
        ['kehilanganDarah', '59770-8', 'Procedure estimated blood loss Narrative', 'Estimasi kehilangan darah'],
        ['spesimen', '59773-2', 'Procedure specimens taken Narrative', 'Pengambilan spesimen'],
        ['implan', '59771-6', 'Procedure implants Narrative', 'Implan'],
        ['diagnosaPascaOperasi', '10218-6', 'Surgical operation note postoperative diagnosis Narrative', 'Diagnosa pasca operasi'],
        ['rencana', '18776-5', 'Plan of care note', 'Rencana perawatan / instruksi pasca operasi'],
        ['alergi', '48765-2', 'Allergies and adverse reactions Document', 'Alergi'],
    ];

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'laporan-operasi';
    }

    public function judul(): string
    {
        return 'Laporan Operasi';
    }

    public function keterangan(): string
    {
        return 'Laporan operasi (Composition 11504-8) + anestesi & instruksi pasca bedah, dari modul dokumen — opsional.';
    }

    /** Ber-sidik per entri; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['laporanOperasiIdPerEntri', 'laporanOperasiSidikPerEntri', 'laporanOperasiDibatalkan'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $petaIdLaporanOperasiPerEntri = (array) $konteks->satuSehat('laporanOperasiIdPerEntri', []);
        $petaLaporanOperasiDibatalkan = (array) $konteks->satuSehat('laporanOperasiDibatalkan', []);

        $entriHilangList = $this->entriTerkirimYangDihapus($dataKunjunganUgd, $petaIdLaporanOperasiPerEntri, $petaLaporanOperasiDibatalkan);
        $laporanOperasiFinalPerKunci = $this->entriFinalPerKunci($dataKunjunganUgd, 'laporanOperasiUGD', 'operatorTtd', 'createdAt');
        if ($laporanOperasiFinalPerKunci === [] && $entriHilangList === []) {
            return HasilKirim::dilewati('Belum ada Laporan Operasi yang ditandatangani operator — dilewati (opsional).');
        }
        if ($this->modePeriksaPerubahan && $entriHilangList !== []) {
            $this->laporPemeriksaan(0, count($entriHilangList));
        }

        $payloadCompositionPerKunci = [];
        if ($laporanOperasiFinalPerKunci !== []) {
            $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
            $ihsDokterUgd = $this->sumberDataUgd->ihsDokter($dataKunjunganUgd);
            foreach ($laporanOperasiFinalPerKunci as $kunciEntri => $entriLaporanOperasi) {
                $payloadCompositionPerKunci[$kunciEntri] = $this->payloadComposition($konteks, $encounterId, $ihsPasien, $ihsDokterUgd,
                    (string) $kunciEntri, $entriLaporanOperasi, count($laporanOperasiFinalPerKunci) === 1);
            }
        }

        $hasilPerItem = $this->kirimPerItem($petaIdLaporanOperasiPerEntri, $payloadCompositionPerKunci,
            fn(array $payloadComposition) => (string) ($this->makeRequest('post', '/Composition', $payloadComposition)['id'] ?? ''),
            fn(array $petaIdLaporanOperasiPerEntri, array $sidikPerKunci) => $konteks->simpan([
                'laporanOperasiIdPerEntri' => $petaIdLaporanOperasiPerEntri, 'laporanOperasiSidikPerEntri' => $sidikPerKunci]),
            (array) $konteks->satuSehat('laporanOperasiSidikPerEntri', []));

        $jumlahDibatalkan = 0;
        foreach ($entriHilangList as $kunciEntri) {
            $this->tandaiCompositionSalahEntri($petaIdLaporanOperasiPerEntri[$kunciEntri]);
            $petaLaporanOperasiDibatalkan[$kunciEntri] = now()->format('d/m/Y H:i:s');
            $konteks->simpan(['laporanOperasiDibatalkan' => $petaLaporanOperasiDibatalkan]);
            $jumlahDibatalkan++;
        }

        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] + $jumlahDibatalkan === 0) {
            if ($hasilPerItem['tanpaIdList'] !== []) {
                throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Composition (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
            }

            return HasilKirim::sudahTerkirim('Semua laporan operasi sudah terkirim.');
        }

        $pesanDibatalkan = "{$jumlahDibatalkan} laporan yang dihapus dibatalkan di SATUSEHAT (entered-in-error).";
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sukses($pesanDibatalkan);
        }
        $pesanHasilKirimLaporanOperasi = 'Laporan operasi terkirim (' . $this->ringkasPerItem($hasilPerItem, 'laporan') . ').';

        return HasilKirim::sukses($pesanHasilKirimLaporanOperasi . ($jumlahDibatalkan > 0 ? ' ' . $pesanDibatalkan : ''));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Laporan Operasi yang ditandatangani operator di modul dokumen (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $laporanOperasiFinalPerKunci = $this->entriFinalPerKunci($dataKunjunganUgd, 'laporanOperasiUGD', 'operatorTtd', 'createdAt');
        $pratinjauLaporanOperasiList = [];
        foreach ($laporanOperasiFinalPerKunci as $entriLaporanOperasi) {
            $teksPerSection = $this->teksPerSection($dataKunjunganUgd, $entriLaporanOperasi, count($laporanOperasiFinalPerKunci) === 1);
            $judulSectionTerisiList = collect(self::SECTION_LAPORAN_OPERASI)
                ->filter(fn($section) => ($teksPerSection[$section[0]] ?? '') !== '')
                ->map(fn($section) => $section[3])
                ->values()
                ->all();
            $pratinjauLaporanOperasiList[] = [
                'label' => 'Operasi ' . (string) ($entriLaporanOperasi['tanggalOperasi'] ?? ''),
                'nilai' => (string) ($entriLaporanOperasi['jenisTindakan'] ?? '') ?: '-',
                'ket' => count($judulSectionTerisiList) . ' bagian naratif: ' . implode(', ', $judulSectionTerisiList),
            ];
        }

        return $pratinjauLaporanOperasiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $petaIdLaporanOperasiPerEntri = (array) $konteks->satuSehat('laporanOperasiIdPerEntri', []);
        $petaLaporanOperasiDibatalkan = (array) $konteks->satuSehat('laporanOperasiDibatalkan', []);
        $jumlahFinal = count($this->entriFinalPerKunci($konteks->dataKunjungan, 'laporanOperasiUGD', 'operatorTtd', 'createdAt'));
        $jumlahTerkirim = count(array_diff_key($petaIdLaporanOperasiPerEntri, $petaLaporanOperasiDibatalkan));

        $catatanList = [];
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses');
        }
        if ($jumlahFinal > $jumlahTerkirim) {
            $catatanList[] = KeadaanKartu::catatan(($jumlahFinal - $jumlahTerkirim) . ' laporan ber-TTD belum terkirim', 'peringatan');
        }
        if ($petaLaporanOperasiDibatalkan !== []) {
            $catatanList[] = KeadaanKartu::catatan(count($petaLaporanOperasiDibatalkan) . ' dibatalkan', 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $petaIdLaporanOperasiPerEntri !== [] && $jumlahFinal <= $jumlahTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $petaIdLaporanOperasiPerEntri !== [] ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /**
     * Entri modul dokumen yang sudah final. Aturannya sama dengan entryIsFinal() modul: flag `finalized`,
     * entri lama tanpa flag = final bila kolom TTD-nya terisi.
     *
     * @return array<string, array> kunci entri → entri
     */
    private function entriFinalPerKunci(array $dataKunjunganUgd, string $nodeDokumen, string $kolomTtd, string $kolomKunci): array
    {
        $entriFinalPerKunci = [];
        foreach ((array) ($dataKunjunganUgd[$nodeDokumen] ?? []) as $entriDokumen) {
            if (!is_array($entriDokumen)) {
                continue;
            }
            $sudahFinal = array_key_exists('finalized', $entriDokumen) ? (bool) $entriDokumen['finalized'] : !empty($entriDokumen[$kolomTtd]);
            $kunciEntri = trim((string) ($entriDokumen[$kolomKunci] ?? ''));
            if ($sudahFinal && $kunciEntri !== '') {
                $entriFinalPerKunci[$kunciEntri] = $entriDokumen;
            }
        }

        return $entriFinalPerKunci;
    }

    /** Laporan yang sudah punya Composition tetapi entrinya TIDAK ADA LAGI (dihapus). Draft buka-kunci tetap ada. */
    private function entriTerkirimYangDihapus(array $dataKunjunganUgd, array $petaIdLaporanOperasiPerEntri, array $petaLaporanOperasiDibatalkan): array
    {
        $kunciEntriMasihAdaList = collect((array) ($dataKunjunganUgd['laporanOperasiUGD'] ?? []))
            ->map(fn($entriLaporanOperasi) => trim((string) ($entriLaporanOperasi['createdAt'] ?? '')))
            ->filter()
            ->all();

        return array_values(array_diff(array_keys($petaIdLaporanOperasiPerEntri), $kunciEntriMasihAdaList, array_keys($petaLaporanOperasiDibatalkan)));
    }

    /**
     * Payload Composition satu laporan. Payload utuh = item sidik: berubah bila isi laporan, anestesi, instruksi,
     * diagnosa/alergi yang ditautkan, atau penandatangannya berubah.
     */
    private function payloadComposition(KonteksKirim $konteks, string $encounterId, string $ihsPasien, string $ihsDokterUgd,
        string $kunciEntri, array $entriLaporanOperasi, bool $satuSatunyaLaporan): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        // Dari config, bukan $this->organizationId: kartu (bacaKartu → periksaPerubahan) tidak memanggil siapkan(),
        // jadi properti itu kosong di sana dan sidik payload akan selalu tampak berubah.
        $organizationId = (string) config('satusehat.organization_id');
        // Penyusun = operator yang menandatangani (IHS user) → cadangan dokter UGD kunjungan.
        $ihsOperator = IhsPetugas::dariKodeUser((string) ($entriLaporanOperasi['operatorTtdCode'] ?? '')) ?: $ihsDokterUgd;
        if ($ihsOperator === '') {
            throw new \DomainException('IHS operator kosong — isi NIK lalu Ambil IHS di User Control, atau lengkapi dr_uuid dokter UGD.');
        }

        $teksPerSection = $this->teksPerSection($dataKunjunganUgd, $entriLaporanOperasi, $satuSatunyaLaporan);
        $referensiPerSection = [
            'diagnosaPascaOperasi' => $this->referensi($konteks, 'Condition', ['conditionIds']),
            'alergi' => $this->referensi($konteks, 'AllergyIntolerance', ['allergyId', 'allergyIds']),
        ];

        $sectionList = [];
        foreach (self::SECTION_LAPORAN_OPERASI as [$kunciSection, $kodeLoinc, $displayLoinc, $judulSection]) {
            $teksSection = $teksPerSection[$kunciSection] ?? '';
            $referensiList = $referensiPerSection[$kunciSection] ?? [];
            if ($teksSection === '' && $referensiList === []) {
                continue;
            }
            $sectionList[] = array_filter([
                'title' => $judulSection,
                'code' => ['coding' => [['system' => self::LOINC, 'code' => $kodeLoinc, 'display' => $displayLoinc]]],
                'text' => $teksSection !== '' ? ['status' => 'additional', 'div' => $this->bungkusXhtml($teksSection)] : null,
                'entry' => $referensiList !== [] ? array_map(fn($referensi) => ['reference' => $referensi], $referensiList) : null,
            ], fn($nilaiSection) => $nilaiSection !== null);
        }

        return [
            'resourceType' => 'Composition',
            'identifier' => ['system' => 'http://sys-ids.kemkes.go.id/composition/' . $organizationId,
                'value' => 'UGD-' . $konteks->noKunjungan . '-LAPOP-' . preg_replace('/\D/', '', $kunciEntri)],
            'status' => 'final',
            'type' => ['coding' => [['system' => self::LOINC, 'code' => '11504-8', 'display' => 'Surgical operation note']]],
            'title' => 'Laporan Operasi',
            'subject' => array_filter(['reference' => "Patient/{$ihsPasien}", 'display' => (string) ($dataKunjunganUgd['regName'] ?? '')]),
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'date' => $this->waktuComposition($this->waktuSelesaiOperasi($entriLaporanOperasi)),
            'author' => [array_filter(['reference' => "Practitioner/{$ihsOperator}", 'display' => (string) ($entriLaporanOperasi['namaOperator'] ?? '')])],
            'custodian' => ['reference' => "Organization/{$organizationId}"],
            'section' => $sectionList,
        ];
    }

    /** Jam selesai operasi = tanggal operasi + jamSelesai (HH:MM) bila terbaca, selain itu tanggal operasi apa adanya. */
    private function waktuSelesaiOperasi(array $entriLaporanOperasi): string
    {
        $tanggalOperasi = $this->sumberDataUgd->tanggal((string) ($entriLaporanOperasi['tanggalOperasi'] ?? ''), 'Tanggal operasi');
        if (preg_match('/^(\d{1,2})[:.](\d{2})/', trim((string) ($entriLaporanOperasi['jamSelesai'] ?? '')), $jamSelesai)) {
            $waktuSelesai = $tanggalOperasi->copy()->setTime((int) $jamSelesai[1], (int) $jamSelesai[2]);
            // Operasi melewati tengah malam: jam selesai < jam tanggal operasi → hari berikutnya.
            if ($waktuSelesai->lt($tanggalOperasi->copy()->startOfMinute()) && $tanggalOperasi->format('H:i') !== '00:00') {
                $waktuSelesai->addDay();
            }

            return $waktuSelesai->toIso8601String();
        }

        return $tanggalOperasi->toIso8601String();
    }

    /** Referensi "Tipe/id" dari key satusehat milik langkah lain — hanya DIBACA. */
    private function referensi(KonteksKirim $konteks, string $tipeResource, array $keyIdSatuSehatList): array
    {
        $referensiList = [];
        foreach ($keyIdSatuSehatList as $keyIdSatuSehat) {
            foreach ((array) $konteks->satuSehat($keyIdSatuSehat, []) as $idSatuSehat) {
                if (is_string($idSatuSehat) && trim($idSatuSehat) !== '') {
                    $referensiList[] = $tipeResource . '/' . trim($idSatuSehat);
                }
            }
        }

        return array_values(array_unique($referensiList));
    }

    /**
     * Isi naratif tiap section dari laporan operasi + laporan anestesi & instruksi pasca bedah pasangannya.
     *
     * @return array<string, string> kunci section → teks ('' = tidak dikirim)
     */
    private function teksPerSection(array $dataKunjunganUgd, array $entriLaporanOperasi, bool $satuSatunyaLaporan): array
    {
        $isian = fn(array $entriDokumen, string $kolom) => trim(preg_replace('/[ \t]+/', ' ', (string) ($entriDokumen[$kolom] ?? '')) ?? '');
        $gabung = fn(array $bagianList) => implode('. ', array_filter(array_map('trim', $bagianList), fn($bagian) => $bagian !== ''));
        $berlabel = fn(string $label, string $nilai, string $satuan = '') => $nilai !== '' ? "{$label}: {$nilai}{$satuan}" : '';

        $tanggalOperasi = substr((string) ($entriLaporanOperasi['tanggalOperasi'] ?? ''), 0, 10);
        $pasangan = fn(string $nodeDokumen) => array_values(array_filter(
            $this->entriFinalPerKunci($dataKunjunganUgd, $nodeDokumen, 'ttd', 'createdAt'),
            fn($entriDokumen) => $satuSatunyaLaporan || substr((string) ($entriDokumen['tanggal'] ?? ''), 0, 10) === $tanggalOperasi,
        ));
        $laporanAnestesiList = $pasangan('laporanAnestesiUGD');
        $instruksiPascaBedahList = $pasangan('instruksiPascaBedahUGD');

        $jamOperasi = trim($isian($entriLaporanOperasi, 'jamMulai') . ' - ' . $isian($entriLaporanOperasi, 'jamSelesai'), ' -');
        $teksAnestesiList = [$gabung([
            $berlabel('Jenis anestesi', $isian($entriLaporanOperasi, 'jenisAnestesi')),
            $berlabel('Dokter anestesi', $isian($entriLaporanOperasi, 'namaAnestesi')),
            $berlabel('Asisten anestesi', $isian($entriLaporanOperasi, 'asistenAnestesi')),
        ])];
        foreach ($laporanAnestesiList as $laporanAnestesi) {
            $teksAnestesiList[] = $gabung([
                $berlabel('Teknik anestesi', $isian($laporanAnestesi, 'teknikAnestesi')),
                $berlabel('Teknik khusus', $isian($laporanAnestesi, 'teknikKhusus')),
                $berlabel('ASA', $isian($laporanAnestesi, 'asa')),
                $berlabel('Jalan nafas', $isian($laporanAnestesi, 'jalanNafas')),
                $berlabel('Lama anestesi', $isian($laporanAnestesi, 'lamaAnestesi')),
                $berlabel('Medikasi pra bedah', $isian($laporanAnestesi, 'medikasiPraBedah')),
                $berlabel('Penyulit selama pembedahan', $isian($laporanAnestesi, 'penyulitSelamaPembedahan')),
                $berlabel('Keadaan akhir pembedahan', $isian($laporanAnestesi, 'keadaanAkhirPembedahan')),
                $berlabel('Penyulit pasca bedah', $isian($laporanAnestesi, 'penyulitPascaBedah')),
            ]);
        }

        $teksInstruksiList = [$isian($entriLaporanOperasi, 'instruksiPascaBedah')];
        foreach ($instruksiPascaBedahList as $instruksiPascaBedah) {
            $tandaDipantau = array_keys(array_filter([
                'tensi' => !empty($instruksiPascaBedah['monitorTensi']),
                'nadi' => !empty($instruksiPascaBedah['monitorNadi']),
                'nafas' => !empty($instruksiPascaBedah['monitorNafas']),
            ]));
            $teksInstruksiList[] = $gabung([
                $berlabel('Bila kesakitan', $isian($instruksiPascaBedah, 'bilaKesakitan')),
                $berlabel('Bila mual/muntah', $isian($instruksiPascaBedah, 'bilaMualMuntah')),
                $berlabel('Antibiotik', $isian($instruksiPascaBedah, 'antibiotik')),
                $berlabel('Obat lain', $isian($instruksiPascaBedah, 'obatLain')),
                $berlabel('Minum', $isian($instruksiPascaBedah, 'minum')),
                $berlabel('Infus', $isian($instruksiPascaBedah, 'infus')),
                $tandaDipantau !== [] ? trim('Pantau ' . implode(', ', $tandaDipantau)
                    . ($isian($instruksiPascaBedah, 'monitorSetiap') !== '' ? ' setiap ' . $isian($instruksiPascaBedah, 'monitorSetiap') : '')
                    . ($isian($instruksiPascaBedah, 'monitorSelama') !== '' ? ' selama ' . $isian($instruksiPascaBedah, 'monitorSelama') : '')) : '',
                $berlabel('Lain-lain', $isian($instruksiPascaBedah, 'lainLain')),
            ]);
        }

        $perdarahanCc = $isian($entriLaporanOperasi, 'jumlahPerdarahanCc');
        $transfusiDiberikan = !empty($entriLaporanOperasi['transfusiDiberikan']);
        $implanDipasang = !empty($entriLaporanOperasi['implanDipasang']);
        $pemeriksaanPa = $isian($entriLaporanOperasi, 'pemeriksaanPa');

        return [
            'diagnosaPraOperasi' => $isian($entriLaporanOperasi, 'diagnosisPraOp'),
            'ringkasanOperasi' => $gabung([
                $isian($entriLaporanOperasi, 'jenisTindakan'),
                $berlabel('Golongan', $isian($entriLaporanOperasi, 'golonganOperasi')),
                $berlabel('Macam', $isian($entriLaporanOperasi, 'macamOperasi')),
                $berlabel('Urgensi', $isian($entriLaporanOperasi, 'urgensi')),
                $berlabel('Jam', $jamOperasi),
                $berlabel('Lama', $isian($entriLaporanOperasi, 'lamaOperasi')),
                $berlabel('Operator', $isian($entriLaporanOperasi, 'namaOperator')),
                $berlabel('Asisten', $isian($entriLaporanOperasi, 'asisten1')),
                $berlabel('Instrumentor', $isian($entriLaporanOperasi, 'instrumentor')),
                $berlabel('Posisi pasien', $isian($entriLaporanOperasi, 'posisiPasien')),
                $berlabel('Persiapan', $isian($entriLaporanOperasi, 'persiapanOperasi')),
            ]),
            'narasiTeknis' => $isian($entriLaporanOperasi, 'uraianLaporan'),
            'anestesi' => $gabung($teksAnestesiList),
            'komplikasi' => $isian($entriLaporanOperasi, 'komplikasi'),
            'kehilanganDarah' => $gabung([
                $berlabel('Perdarahan', $perdarahanCc, $perdarahanCc !== '' ? ' cc' : ''),
                $transfusiDiberikan ? trim('Transfusi ' . $isian($entriLaporanOperasi, 'transfusiCc') . ' cc ' . $isian($entriLaporanOperasi, 'transfusiJenis')) : '',
            ]),
            'spesimen' => $pemeriksaanPa === 'Ya'
                ? $gabung(['Dikirim pemeriksaan PA', $isian($entriLaporanOperasi, 'spesimenDetail')])
                : '',
            'implan' => $implanDipasang ? $gabung([
                $isian($entriLaporanOperasi, 'jenisImplan'),
                $berlabel('Merk/pabrikan', $isian($entriLaporanOperasi, 'merkPabrikan')),
                $berlabel('No. seri', $isian($entriLaporanOperasi, 'nomorSerial')),
                $berlabel('Ukuran', $isian($entriLaporanOperasi, 'ukuranImplan')),
                $berlabel('Lokasi', $isian($entriLaporanOperasi, 'lokasiPemasangan')),
                $berlabel('Sifat', $isian($entriLaporanOperasi, 'sifatImplan')),
            ]) : '',
            'diagnosaPascaOperasi' => $isian($entriLaporanOperasi, 'diagnosisPascaOp'),
            'rencana' => $gabung($teksInstruksiList),
            'alergi' => '',
        ];
    }

    /** Entri laporan dihapus di EMR → Composition ditandai entered-in-error (GET → status → PUT utuh). */
    private function tandaiCompositionSalahEntri(string $idComposition): void
    {
        $compositionTersimpan = $this->makeRequest('get', "/Composition/{$idComposition}");
        if (($compositionTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("Composition {$idComposition} tidak ditemukan di SATUSEHAT.");
        }
        unset($compositionTersimpan['meta']);
        $compositionTersimpan['status'] = 'entered-in-error';
        $this->makeRequest('put', "/Composition/{$idComposition}", $compositionTersimpan);
    }
}
