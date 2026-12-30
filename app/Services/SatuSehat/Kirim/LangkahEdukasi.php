<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure (category SNOMED 409073007 Education) — playbook RJ bab 21
// │ Jalur       : RJ · UGD · RI (kelas turunan Rj\EdukasiRj, Ugd\EdukasiUgd, Ri\EdukasiRi)
// │ Arah data   : modul dokumen Edukasi Terintegrasi (RM-04.03) → node edukasiPasienTerintegrasi{RJ|UGD| (RI tanpa akhiran)}[]:
// │               id, finalized, form.tglEdukasi, form.tujuan.opsi (jenis edukasi), kebutuhan/materi/metode (note),
// │               form.pemberiInformasi.petugasCode, form.bersediaMenerimaInformasi
// │ Menunjuk ke : Patient · Encounter · Practitioner (petugas pemberi edukasi → cadangan dokter kunjungan)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.edukasiIds = ["{id entri}|{tujuan}" => id Procedure] · edukasiSidikPerItem ·
// │               edukasiDibatalkan = ["{id entri}|{tujuan}" => {idProcedure, waktuBatal}]
// │ Dipakai oleh: kartu umum · pemicu TTD petugas / hapus entri di modul dokumen · pemicu TTD Dokter
// │ Catatan     : SATU Procedure per TUJUAN (RI: satu per entri). Hanya entri terkunci; entri yang menolak menerima
// │               informasi tidak dikirim (edukasinya tidak diberikan). Isi berubah → PUT ke id lama. Tujuan dicabut /
// │               entri dihapus → entered-in-error, hanya lewat kirim MANUAL. Tujuan yang pernah dibatalkan lalu
// │               dipilih lagi → PUT ke id lamanya: POST isi yang sama bisa ditolak duplikat (20002).
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ProcedureTrait;
use App\Services\SatuSehat\BatalLayanan\LayananTerkirim;
use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use App\Support\Options\EdukasiTerintegrasiOptions;
use Carbon\Carbon;

/** Edukasi pasien: tiap tujuan di entri Edukasi Terintegrasi yang terkunci jadi satu Procedure kategori Education. Logika bersama RJ, UGD & RI. */
abstract class LangkahEdukasi extends LangkahKirim
{
    use ProcedureTrait;

    /**
     * Tujuan edukasi (key EdukasiTerintegrasiOptions::tujuan) → jenis edukasi SNOMED dari playbook RJ bab 21.
     * Tujuan di luar daftar ini belum punya kode yang pas di playbook → JENIS_UMUM.
     */
    private const JENIS_EDUKASI_PER_TUJUAN = [
        'penyakit' => ['code' => '84635008', 'display' => 'Disease process or condition education'],
        'obat' => ['code' => '967006', 'display' => 'Medication education'],
        'nutrisi' => ['code' => '61310001', 'display' => 'Nutrition education'],
    ];
    private const JENIS_UMUM = ['code' => '311401005', 'display' => 'Patient education'];
    private const KPTL_EDUKASI = ['system' => 'http://terminology.kemkes.go.id/CodeSystem/kptl', 'code' => '10913', 'display' => 'Edukasi Kesehatan Individu'];
    private const KATEGORI_EDUKASI = ['system' => 'http://snomed.info/sct', 'code' => '409073007', 'display' => 'Education'];

    /** Kunci tujuan untuk entri terkunci yang tidak mencentang tujuan apa pun: tetap satu Procedure umum. */
    protected const TANPA_TUJUAN = 'umum';

    /** Node JSON EMR tempat entri Edukasi Terintegrasi jalur ini disimpan. */
    abstract protected function nodeDokumen(): string;

    /**
     * Edukasi yang tercatat terkirim: id Procedure & sidik per kunci. Jalur dengan kunci lama menimpanya (RI).
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    protected function petaTerkirim(KonteksKirim $konteks): array
    {
        return [(array) $konteks->satuSehat('edukasiIds', []), (array) $konteks->satuSehat('edukasiSidikPerItem', [])];
    }

    abstract protected function ihsPasien(array $dataKunjungan): string;

    abstract protected function ihsDokter(array $dataKunjungan): string;

    abstract protected function tanggal(string $teksTanggal, string $namaData): Carbon;

    public function nama(): string
    {
        return 'edukasi';
    }

    public function judul(): string
    {
        return 'Edukasi Pasien';
    }

    public function keterangan(): string
    {
        return 'Formulir Edukasi Terintegrasi (Procedure), satu per tujuan edukasi — opsional.';
    }

    /** Ber-sidik lewat kirimPerItem; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['edukasiIds', 'edukasiSidikPerItem', 'edukasiDibatalkan'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $edukasiPerKunci = $this->edukasiPerKunci($dataKunjungan);
        $kunciPerluBatalList = $this->kunciPerluBatal($konteks);
        if ($edukasiPerKunci === [] && $kunciPerluBatalList === []) {
            return HasilKirim::dilewati('Belum ada Edukasi Terintegrasi yang dikunci (TTD petugas) — dilewati (opsional).');
        }
        if ($this->modePeriksaPerubahan && $kunciPerluBatalList !== []) {
            $this->laporPemeriksaan(0, count($kunciPerluBatalList));
        }

        [$procedurePerKunci, $jumlahTanpaTanggal] = $this->susunProcedure($dataKunjungan, $edukasiPerKunci, $encounterId);
        $adaProcedure = $procedurePerKunci !== [];
        // Pola laborat: antrean hanya mengirim edukasi BARU. Koreksi & pemulihan menunggu Kirim manual; sidik lama tidak
        // disentuh supaya kartu tetap kuning.
        $jumlahMenungguKoreksi = 0;
        if (!$konteks->kirimManual && !$this->modePeriksaPerubahan) {
            $procedureMenungguManual = $this->procedureMenungguManual($konteks, $procedurePerKunci);
            $jumlahMenungguKoreksi = count($procedureMenungguManual);
            $procedurePerKunci = array_diff_key($procedurePerKunci, $procedureMenungguManual);
        }
        $hasilPerItem = $this->kirimProcedure($konteks, $procedurePerKunci);

        $jumlahDibatalkan = 0;
        if ($konteks->kirimManual) {
            foreach ($kunciPerluBatalList as $kunciEdukasi) {
                $this->batalkanEdukasi($konteks, $kunciEdukasi);
                $jumlahDibatalkan++;
            }
        }
        $jumlahMenungguBatal = count($kunciPerluBatalList) - $jumlahDibatalkan;

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Procedure edukasi (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
        }

        $catatanList = array_filter([
            $jumlahDibatalkan > 0 ? "{$jumlahDibatalkan} edukasi yang dicabut/dihapus dibatalkan (entered-in-error)." : '',
            $jumlahMenungguBatal > 0 ? "{$jumlahMenungguBatal} edukasi yang dicabut/dihapus menunggu Kirim manual." : '',
            $jumlahMenungguKoreksi > 0 ? "{$jumlahMenungguKoreksi} edukasi yang berubah menunggu Kirim manual." : '',
            $jumlahTanpaTanggal > 0 ? "{$jumlahTanpaTanggal} edukasi dilewati — tanggal edukasi kosong/tak terbaca." : '',
        ]);
        $jumlahTerkirimSekarang = $hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'];
        if ($jumlahTerkirimSekarang > 0) {
            array_unshift($catatanList, 'Edukasi berhasil dikirim (' . $this->ringkasPerItem($hasilPerItem, 'edukasi') . ').');
        }
        if ($jumlahTanpaTanggal > 0 && !$adaProcedure && $jumlahDibatalkan === 0) {
            throw new \DomainException(implode(' ', $catatanList));
        }
        if ($jumlahTanpaTanggal > 0) {
            return HasilKirim::peringatan(implode(' ', $catatanList));
        }
        if ($jumlahTerkirimSekarang + $jumlahDibatalkan === 0 && $catatanList !== []) {
            return HasilKirim::sudahTerkirim('Tidak ada edukasi baru. ' . implode(' ', $catatanList));
        }

        return $catatanList === []
            ? HasilKirim::sudahTerkirim('Semua edukasi sudah terkirim, tidak ada perubahan.')
            : HasilKirim::sukses(implode(' ', $catatanList));
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Edukasi Terintegrasi yang dikunci di modul dokumen (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        [$petaIdEdukasi] = $this->petaTerkirim($konteks);
        $pratinjauEdukasiList = [];
        foreach ($this->edukasiPerKunci($konteks->dataKunjungan) as $kunciEdukasi => $edukasi) {
            $pratinjauEdukasiList[] = [
                'label' => trim($edukasi['waktu'] . ' · ' . $edukasi['namaTujuan'], ' ·'),
                'nilai' => 'SNOMED ' . $edukasi['jenis']['code'] . ' ' . $edukasi['jenis']['display'],
                'ket' => $edukasi['catatan'] . (isset($petaIdEdukasi[$kunciEdukasi]) ? ' — sudah terkirim' : ' — akan dikirim'),
            ];
        }

        return $pratinjauEdukasiList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        [$petaIdEdukasi] = $this->petaTerkirim($konteks);
        $jumlahTerkirim = count($petaIdEdukasi);
        $jumlahBelum = count(array_diff_key($this->edukasiPerKunci($konteks->dataKunjungan), $petaIdEdukasi));
        $jumlahPerluBatal = count($this->kunciPerluBatal($konteks));
        $jumlahDibatalkan = count((array) $konteks->satuSehat('edukasiDibatalkan', []));
        $tuntas = $jumlahTerkirim > 0 && $jumlahBelum === 0 && $jumlahPerluBatal === 0;

        $catatanList = [];
        if ($jumlahPerluBatal > 0) {
            $catatanList[] = KeadaanKartu::catatan("Perlu dibatalkan: {$jumlahPerluBatal} edukasi dicabut/dihapus di EMR — tekan Kirim.", 'peringatan');
        }
        if ($jumlahTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahTerkirim} edukasi terkirim", 'sukses');
        }
        if ($jumlahBelum > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahBelum} edukasi belum dikirim", 'peringatan');
        }
        if ($jumlahDibatalkan > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahDibatalkan} dibatalkan", 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
            // Sama dengan laborat: masih ada yang harus dicabut → kartu kuning, bukan "Belum dikirim".
            perluUpdate: $jumlahPerluBatal > 0,
            teksBadge: $jumlahPerluBatal > 0 ? 'Perlu dibatalkan' : 'Perlu update',
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /** Entri terkunci — aturan sama dengan entryIsFinal() di modul dokumen. */
    private function entriTerkunci(array $entriFormulir): bool
    {
        return array_key_exists('finalized', $entriFormulir)
            ? (bool) $entriFormulir['finalized']
            : !empty($entriFormulir['form']['ttd']['pasienKeluargaTTD']);
    }

    /** @return array<string, array> id entri → entri formulir (terkunci maupun draft) */
    protected function entriPerId(array $dataKunjungan): array
    {
        $entriPerId = [];
        foreach ((array) ($dataKunjungan[$this->nodeDokumen()] ?? []) as $entriFormulir) {
            $idEntri = is_array($entriFormulir) ? trim((string) ($entriFormulir['id'] ?? '')) : '';
            if ($idEntri !== '') {
                $entriPerId[$idEntri] = $entriFormulir;
            }
        }

        return $entriPerId;
    }

    /**
     * Edukasi yang seharusnya ada di SATUSEHAT, satu per tujuan. Kunci stabil: id entri + key tujuan.
     *
     * @return array<string, array{jenis: array{code: string, display: string}, namaTujuan: string, catatan: string, waktu: string, kodePetugas: string}>
     */
    private function edukasiPerKunci(array $dataKunjungan): array
    {
        $edukasiPerKunci = [];
        foreach ($this->entriPerId($dataKunjungan) as $idEntri => $entriFormulir) {
            $formEdukasi = (array) ($entriFormulir['form'] ?? []);
            $bersediaMenerimaInformasi = filter_var($formEdukasi['bersediaMenerimaInformasi'] ?? true, FILTER_VALIDATE_BOOLEAN);
            if (!$this->entriTerkunci($entriFormulir) || !$bersediaMenerimaInformasi) {
                continue;
            }
            foreach ($this->tujuanList($formEdukasi) as $tujuan) {
                $namaTujuan = $this->namaTujuan($tujuan, $formEdukasi);
                $edukasiPerKunci["{$idEntri}|{$tujuan}"] = [
                    'jenis' => self::JENIS_EDUKASI_PER_TUJUAN[$tujuan] ?? self::JENIS_UMUM,
                    'namaTujuan' => $namaTujuan,
                    'catatan' => $this->catatan($namaTujuan, $formEdukasi),
                    'waktu' => trim((string) ($formEdukasi['tglEdukasi'] ?? '')),
                    'kodePetugas' => trim((string) ($formEdukasi['pemberiInformasi']['petugasCode'] ?? '')),
                ];
            }
        }

        return $edukasiPerKunci;
    }

    /** @return non-empty-list<string> key tujuan yang dicentang; tidak ada = satu edukasi umum */
    protected function tujuanList(array $formEdukasi): array
    {
        $tujuanList = array_values(array_unique(array_filter(array_map('strval', (array) ($formEdukasi['tujuan']['opsi'] ?? [])))));

        return $tujuanList ?: [self::TANPA_TUJUAN];
    }

    private function namaTujuan(string $tujuan, array $formEdukasi): string
    {
        if ($tujuan === self::TANPA_TUJUAN) {
            return '';
        }
        $tujuanLainnya = $tujuan === 'lainnya' ? trim((string) ($formEdukasi['tujuan']['lainnya'] ?? '')) : '';

        return $tujuanLainnya ?: (EdukasiTerintegrasiOptions::tujuan()[$tujuan] ?? $tujuan);
    }

    /** Procedure.note: tujuan INI saja, lalu materi/kebutuhan/metode/pemberi yang berlaku untuk seluruh entri. */
    private function catatan(string $namaTujuan, array $formEdukasi): string
    {
        $gabungPilihan = fn(array $bagianForm, array $labelPerOpsi) => collect((array) ($bagianForm['opsi'] ?? []))
            ->reject(fn($opsi) => $opsi === 'lainnya' && filled($bagianForm['lainnya'] ?? null))
            ->map(fn($opsi) => $labelPerOpsi[$opsi] ?? (string) $opsi)
            ->push(in_array('lainnya', (array) ($bagianForm['opsi'] ?? []), true) ? trim((string) ($bagianForm['lainnya'] ?? '')) : '')
            ->filter()->implode(', ');

        return collect([
            'Tujuan' => $namaTujuan,
            'Materi' => trim((string) ($formEdukasi['materi']['topik'] ?? '')),
            'Kebutuhan' => $gabungPilihan((array) ($formEdukasi['kebutuhan'] ?? []), EdukasiTerintegrasiOptions::kebutuhan()),
            'Metode' => $gabungPilihan((array) ($formEdukasi['metodeMedia'] ?? []), EdukasiTerintegrasiOptions::metode()),
            'Pemberi edukasi' => trim((string) ($formEdukasi['pemberiInformasi']['petugasName'] ?? '')),
        ])->filter()->map(fn(string $isiCatatan, string $namaBagian) => "{$namaBagian}: {$isiCatatan}")->implode('. ');
    }

    // ───────────────────────────────────────── kirim ─────────────────────────────────────────

    /** @return array{0: array<string, array>, 1: int} isian createProcedure() per kunci, jumlah yang tanggalnya kosong */
    private function susunProcedure(array $dataKunjungan, array $edukasiPerKunci, string $encounterId): array
    {
        if ($edukasiPerKunci === []) {
            return [[], 0];
        }
        $ihsPasien = $this->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDokterKunjungan = $this->ihsDokter($dataKunjungan);

        $procedurePerKunci = [];
        $ihsPerKodePetugas = [];
        $jumlahTanpaTanggal = 0;
        foreach ($edukasiPerKunci as $kunciEdukasi => $edukasi) {
            try {
                $waktuEdukasi = $this->tanggal($edukasi['waktu'], 'Tanggal edukasi');
            } catch (\DomainException) {
                $jumlahTanpaTanggal++;
                continue;
            }
            $ihsPemberiEdukasi = ($ihsPerKodePetugas[$edukasi['kodePetugas']] ??= IhsPetugas::dariKodeUser($edukasi['kodePetugas'])) ?: $ihsDokterKunjungan;
            if ($ihsPemberiEdukasi === '') {
                throw new \DomainException('IHS petugas pemberi edukasi & dokter kunjungan kosong — isi IHS di User Control atau dr_uuid di Master Dokter.');
            }
            $procedurePerKunci[$kunciEdukasi] = [
                'patientId' => $ihsPasien,
                'encounterId' => $encounterId,
                'code' => $edukasi['jenis']['code'],
                'display' => $edukasi['jenis']['display'],
                'codingTambahan' => [self::KPTL_EDUKASI],
                'kategori' => self::KATEGORI_EDUKASI,
                'performedDateTime' => $waktuEdukasi->toIso8601String(),
                'performerId' => $ihsPemberiEdukasi,
                'note' => $edukasi['catatan'],
            ];
        }

        return [$procedurePerKunci, $jumlahTanpaTanggal];
    }

    /**
     * Edukasi yang mengubah Procedure yang SUDAH ada di SATUSEHAT: isinya berubah, atau pernah dibatalkan lalu dipilih lagi.
     *
     * @param  array<string, array> $procedurePerKunci
     * @return array<string, array>
     */
    private function procedureMenungguManual(KonteksKirim $konteks, array $procedurePerKunci): array
    {
        [$petaIdEdukasi, $sidikPerKunci] = $this->petaTerkirim($konteks);
        $edukasiDibatalkan = (array) $konteks->satuSehat('edukasiDibatalkan', []);

        return array_filter($procedurePerKunci, fn(array $procedure, string $kunciEdukasi) => isset($petaIdEdukasi[$kunciEdukasi])
            ? isset($sidikPerKunci[$kunciEdukasi]) && $sidikPerKunci[$kunciEdukasi] !== $this->sidik($procedure)
            : isset($edukasiDibatalkan[$kunciEdukasi]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * kirimPerItem + pemulihan: tujuan yang pernah dibatalkan lalu dipilih lagi masuk peta dengan id lamanya dan sidik
     * kosong, jadi dikirim sebagai PUT (status completed). Catatan batalnya baru dihapus sesudah PUT itu berhasil.
     */
    private function kirimProcedure(KonteksKirim $konteks, array $procedurePerKunci): array
    {
        $edukasiDibatalkan = (array) $konteks->satuSehat('edukasiDibatalkan', []);
        [$petaIdTerkirim, $sidikTerkirim] = $this->petaTerkirim($konteks);
        $edukasiDipulihkan = array_intersect_key($edukasiDibatalkan, $procedurePerKunci);
        $idDipulihkanPerKunci = array_filter(array_map(fn($catatanBatal) => (string) ($catatanBatal['idProcedure'] ?? ''), $edukasiDipulihkan));

        return $this->kirimPerItem(
            $petaIdTerkirim + $idDipulihkanPerKunci,
            $procedurePerKunci,
            fn(array $procedure) => (string) ($this->createProcedure($procedure)['id'] ?? ''),
            function (array $petaIdEdukasi, array $sidikPerKunci) use ($konteks, $edukasiDibatalkan): void {
                $kunciBelumPulihList = array_filter($sidikPerKunci, fn($sidikEdukasi) => $sidikEdukasi === '');
                $petaIdEdukasi = array_diff_key($petaIdEdukasi, $kunciBelumPulihList);
                $konteks->simpan([
                    'edukasiIds' => $petaIdEdukasi,
                    'edukasiSidikPerItem' => array_diff_key($sidikPerKunci, $kunciBelumPulihList),
                    'edukasiDibatalkan' => array_diff_key($edukasiDibatalkan, $petaIdEdukasi),
                ]);
            },
            $sidikTerkirim + array_map(fn() => '', $idDipulihkanPerKunci),
        );
    }

    // ───────────────────────────────────────── pembatalan ─────────────────────────────────────────

    /** Entri ini masih punya Procedure terkirim di catatan `satusehat`? Dipakai modul dokumen sesudah entri dihapus. */
    public static function entriPernahTerkirim(array $catatanSatuSehat, string $idEntri): bool
    {
        foreach (array_keys((array) ($catatanSatuSehat['edukasiIds'] ?? [])) as $kunciEdukasi) {
            // Kunci lama RI = id entri saja, tanpa "|{tujuan}".
            if (explode('|', (string) $kunciEdukasi, 2)[0] === $idEntri) {
                return true;
            }
        }

        return false;
    }

    /**
     * Terkirim, tetapi entrinya dihapus, tujuannya dicabut, atau pasien kini menolak edukasi. Entri yang sedang
     * dibuka kuncinya (draft) dibiarkan sampai dikunci lagi.
     *
     * @return list<string>
     */
    private function kunciPerluBatal(KonteksKirim $konteks): array
    {
        $entriPerId = $this->entriPerId($konteks->dataKunjungan);
        $edukasiPerKunci = $this->edukasiPerKunci($konteks->dataKunjungan);
        $kunciPerluBatalList = [];
        foreach (array_keys($this->petaTerkirim($konteks)[0]) as $kunciEdukasi) {
            $kunciEdukasi = (string) $kunciEdukasi;
            $entriFormulir = $entriPerId[strstr($kunciEdukasi, '|', true) ?: $kunciEdukasi] ?? null;
            $masihDraft = $entriFormulir !== null && !$this->entriTerkunci($entriFormulir);
            if (!isset($edukasiPerKunci[$kunciEdukasi]) && !$masihDraft) {
                $kunciPerluBatalList[] = $kunciEdukasi;
            }
        }

        return $kunciPerluBatalList;
    }

    /** GET → status entered-in-error → PUT, lalu dicatat segera supaya kegagalan berikutnya tidak mengulangnya. */
    private function batalkanEdukasi(KonteksKirim $konteks, string $kunciEdukasi): void
    {
        [$petaIdEdukasi, $sidikPerKunci] = $this->petaTerkirim($konteks);
        $edukasiDibatalkan = (array) $konteks->satuSehat('edukasiDibatalkan', []);
        $idProcedure = (string) $petaIdEdukasi[$kunciEdukasi];

        $procedureTersimpan = $this->makeRequest('get', "/Procedure/{$idProcedure}");
        if (($procedureTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("Procedure {$idProcedure} tidak ditemukan di SATUSEHAT.");
        }
        $payloadBatal = LayananTerkirim::payloadBatal($procedureTersimpan);
        if ($payloadBatal !== null) {
            $this->makeRequest('put', "/Procedure/{$idProcedure}", $payloadBatal);
        }

        unset($petaIdEdukasi[$kunciEdukasi], $sidikPerKunci[$kunciEdukasi]);
        // Waktu pencatatan pembatalan, bukan tanggal klinis.
        $edukasiDibatalkan[$kunciEdukasi] = ['idProcedure' => $idProcedure, 'waktuBatal' => now()->format('d/m/Y H:i:s')];
        $konteks->simpan(['edukasiIds' => $petaIdEdukasi, 'edukasiSidikPerItem' => $sidikPerKunci, 'edukasiDibatalkan' => $edukasiDibatalkan]);
    }
}
