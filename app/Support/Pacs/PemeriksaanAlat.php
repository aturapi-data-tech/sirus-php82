<?php

namespace App\Support\Pacs;

use Carbon\Carbon;
use App\Models\User;
use App\Support\OracleLob;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pemeriksaan beralat DICOM yang dikerjakan dan dibaca dokter poli sendiri (USG kandungan, echo, EKG, ...).
 *
 * Disimpan di JSON kunjungan, kunci `pemeriksaanAlat` (daftar entri); id SATUSEHAT-nya kelak di `satusehat.alatKirim`.
 * Nomornya (A1001, A1002, ...) dari sequence SEQ_ALAT_ACSN: unik se-RS, tidak dipakai ulang walau batal, dan menjadi
 * Accession Number yang diketik dokter di alat. Gambar dicari di Orthanc lewat nomor itu. DDL: docs/ddl-pemeriksaan-alat.sql.
 * Alat tanpa DICOM (Master Alat PACS, Cara Kirim = FTP): PDF-nya diambil dari server FTP dan dibungkus menjadi DICOM bernomor
 * sama (BerkasAlat, simpanPdf), sehingga selanjutnya sama dengan gambar dari alat DICOM.
 * Status entri dibaca dari isinya: gambar kosong = menunggu pemeriksaan; bacaan.ttd terisi = selesai & terkunci.
 */
class PemeriksaanAlat
{
    private const POLA_NOMOR = '/^A\d{4,}$/D';

    /**
     * Entri lama (sebelum dokter memilih alat dari Master Alat PACS) hanya menyimpan kunci `jenis`. Daftar ini semata untuk
     * membacanya kembali; jangan ditambah. Entri baru menyalin keterangan alatnya sendiri (salinanMaster).
     */
    private const JENIS_LAMA = [
        'usg-kandungan' => ['modalitas' => 'US', 'loinc' => ['code' => '11525-3', 'display' => 'US Pelvis Fetus for pregnancy']],
        'ekg' => ['modalitas' => 'ECG', 'loinc' => null],
    ];

    /** Kelompok modalitas yang ditahan dari SATUSEHAT sampai payload-nya diuji di staging: ImagingStudy tidak bisa dibatalkan. */
    private const MODALITAS_DITAHAN = ['ECG'];

    /**
     * Keterangan alat & pemeriksaan yang disalin ke entri saat nomor dibuat, supaya hasil lama tidak berubah bila masternya diganti.
     *
     * @return array{alatId: int, alatName: string, pemeriksaanId: int, pemeriksaan: string, modalitas: string, caraKirim: string, loinc: ?array{code: string, display: string}}
     */
    public static function salinanMaster(object $alat, object $pemeriksaan): array
    {
        return [
            'alatId' => (int) $alat->alat_id,
            'alatName' => trim((string) $alat->alat_name),
            'pemeriksaanId' => (int) $pemeriksaan->pemeriksaan_id,
            'pemeriksaan' => trim((string) $pemeriksaan->pemeriksaan_name),
            'modalitas' => trim((string) $alat->modalitas),
            'caraKirim' => AlatPacs::kirimFtp($alat) ? 'FTP' : 'DICOM',
            'loinc' => self::loincDariBaris($pemeriksaan),
        ];
    }

    /** @return array{code: string, display: string}|null */
    private static function loincDariBaris(object $pemeriksaan): ?array
    {
        return filled($pemeriksaan->loinc_code) ? ['code' => trim((string) $pemeriksaan->loinc_code), 'display' => trim((string) $pemeriksaan->loinc_display)] : null;
    }

    /** Baris master pemeriksaan milik entri; null = entri lama, sudah dihapus, atau tabel belum dipasang. */
    private static function pemeriksaanMaster(array $entri): ?object
    {
        return isset($entri['pemeriksaanId']) && AlatPacs::pemeriksaanSiap()
            ? DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', (int) $entri['pemeriksaanId'])->first()
            : null;
    }

    /** Kode DICOM entri; null = entri tidak dikenal. */
    public static function modalitas(array $entri): ?string
    {
        return ($entri['modalitas'] ?? null) ?: (self::JENIS_LAMA[(string) ($entri['jenis'] ?? '')]['modalitas'] ?? null);
    }

    /**
     * Kode pemeriksaan untuk SATUSEHAT, dari mapping LOINC saat ini (pola radiologi: boleh di-mapping sesudah diperiksa);
     * pemeriksaan yang sudah dihapus dari master memakai salinan di entri.
     *
     * @return array{code: string, display: string}|null
     */
    public static function loinc(array $entri): ?array
    {
        if (! isset($entri['modalitas'])) {
            return self::JENIS_LAMA[(string) ($entri['jenis'] ?? '')]['loinc'] ?? null;
        }
        $pemeriksaan = self::pemeriksaanMaster($entri);

        return $pemeriksaan ? self::loincDariBaris($pemeriksaan) : ($entri['loinc'] ?? null);
    }

    /** Isi awal Hasil Bacaan dari master pemeriksaan alat; entri lama: pemeriksaan pertama di alat bermodalitas sama. */
    public static function templateBacaan(array $entri): string
    {
        $pemeriksaan = self::pemeriksaanMaster($entri);
        if (! $pemeriksaan && ! isset($entri['pemeriksaanId'])) {
            $alat = AlatPacs::alatPemeriksaanList()->first(fn (object $alat) => AlatPacs::kelompok((string) $alat->modalitas) === AlatPacs::kelompok((string) self::modalitas($entri)));
            $pemeriksaan = $alat ? AlatPacs::pemeriksaanDariAlat((int) $alat->alat_id)->first() : null;
        }

        return (string) ($pemeriksaan->template_bacaan ?? '');
    }

    /**
     * Kenapa entri ini belum dikirim ke SATUSEHAT; null = dikirim. PDF dari alat FTP dan modalitas yang belum diuji ditahan,
     * pemeriksaan tanpa LOINC menunggu mapping. Entri tak dikenal = null, supaya langkah kirim melaporkannya sebagai galat.
     */
    public static function alasanDitahan(array $entri): ?string
    {
        $modalitas = self::modalitas($entri);

        return match (true) {
            ! empty($entri['gambar']['dariPdf']) => 'PDF dari alat FTP belum dikirim',
            $modalitas === null => null,
            in_array(AlatPacs::kelompok($modalitas), self::MODALITAS_DITAHAN, true) => "alat {$modalitas} belum dikirim",
            self::loinc($entri) === null => 'LOINC belum di-mapping di Master Alat PACS',
            default => null,
        };
    }

    public static function dikirimKeSatuSehat(array $entri): bool
    {
        return self::alasanDitahan($entri) === null;
    }

    public static function nomorAlat(?string $nomor): bool
    {
        return preg_match(self::POLA_NOMOR, trim((string) $nomor)) === 1;
    }

    /** Sequence sudah dipasang? Selama belum, kotaknya hanya menampilkan peringatan. */
    public static function siap(): bool
    {
        try {
            return (bool) DB::scalar("SELECT COUNT(*) FROM user_sequences WHERE sequence_name = 'SEQ_ALAT_ACSN'");
        } catch (Throwable) {
            return false;
        }
    }

    public static function nomorBaru(): string
    {
        return 'A'.DB::scalar('SELECT SEQ_ALAT_ACSN.NEXTVAL FROM dual');
    }

    /** Kunjungan per jalur: tabel, kolom nomor & JSON, kolom tanggal (dipakai riwayat & cetak lintas jalur). */
    public const KUNJUNGAN = [
        'RJ' => ['tabel' => 'rstxn_rjhdrs', 'kunci' => 'rj_no', 'json' => 'datadaftarpolirj_json', 'tanggal' => 'rj_date', 'label' => 'Rawat Jalan'],
        'UGD' => ['tabel' => 'rstxn_ugdhdrs', 'kunci' => 'rj_no', 'json' => 'datadaftarugd_json', 'tanggal' => 'rj_date', 'label' => 'UGD'],
        'RI' => ['tabel' => 'rstxn_rihdrs', 'kunci' => 'rihdr_no', 'json' => 'datadaftarri_json', 'tanggal' => 'entry_date', 'label' => 'Rawat Inap'],
    ];

    /**
     * Alat yang bisa dipilih dokter untuk satu kunjungan, langsung dari Master Alat PACS. Poli alat hanya menyaring pasien RJ.
     *
     * @return Collection<int, object> alat_id => alat
     */
    public static function pilihanUntuk(string $jalur, ?string $poliId = null, ?Collection $alatList = null): Collection
    {
        return ($alatList ?? AlatPacs::alatPemeriksaanList())
            ->filter(fn (object $alat) => $jalur !== 'RJ' || blank($alat->poli_id) || (string) $alat->poli_id === trim((string) $poliId))
            ->keyBy(fn (object $alat) => (int) $alat->alat_id);
    }

    /**
     * Petunjuk pengetikan nomor di alat. true = alat FTP: nomor diketik di ID Pasien supaya ikut di nama berkas PDF.
     * false = alat DICOM: nomor di Accession Number, No. RM di Patient ID. Entri lama tanpa caraKirim: lihat alat bermodalitas sama.
     */
    public static function lewatFtp(array $entri, ?Collection $alatList = null): bool
    {
        if (isset($entri['caraKirim'])) {
            return $entri['caraKirim'] === 'FTP';
        }
        $modalitas = AlatPacs::kelompok((string) self::modalitas($entri));
        $alatList = ($alatList ?? AlatPacs::alatPemeriksaanList())->filter(fn (object $alat) => AlatPacs::kelompok((string) $alat->modalitas) === $modalitas);

        return $alatList->isNotEmpty() && $alatList->every(fn (object $alat) => AlatPacs::kirimFtp($alat));
    }

    /**
     * Gambar untuk satu nomor, diambil dari Orthanc saat itu juga. Yang No. RM-nya beda didahulukan supaya ketahuan.
     *
     * dariPdf & alatRekam (nama alat pengirim PDF, bisa berbeda dari alat yang dipilih) hanya ada bila gambarnya PDF dari alat FTP.
     *
     * @return array{studyUid: string, jumlah: int, waktu: ?string, noRm: string, rmSama: bool, jumlahStudi: int, dariPdf?: bool, alatRekam?: string}|null
     */
    public static function cariGambar(string $nomor, string $noRm): ?array
    {
        app(StudiService::class)->sinkronNomor($nomor);
        $studiList = DB::table('rstxn_pacs_studis')->where('accession_no', $nomor)
            ->orderByDesc('studi_date')->get();
        if ($studiList->isEmpty()) {
            return null;
        }
        $rmSama = fn (object $studi) => trim((string) $studi->reg_no) === trim($noRm);
        $alatRekam = BerkasAlat::alatRekam($nomor);
        $studi = $studiList->first(fn (object $studi) => ! $rmSama($studi)) ?? $studiList->first();

        return [
            'studyUid' => (string) $studi->study_uid,
            'jumlah' => (int) $studiList->sum('jml_gambar'),
            'waktu' => $studi->studi_date ? Carbon::parse($studi->studi_date)->format('d/m/Y H:i:s') : null,
            'noRm' => trim((string) $studi->reg_no),
            'rmSama' => $rmSama($studi),
            'jumlahStudi' => $studiList->count(),
        ] + ($alatRekam !== null ? ['dariPdf' => true, 'alatRekam' => $alatRekam] : []);
    }

    /**
     * Simpan PDF hasil alat ke Orthanc sebagai studi DICOM dengan identitas pasien dari master dan nomor A… entri ini.
     *
     * UID studi diturunkan dari nomor, jadi rekam ulang masuk ke studi yang sama.
     *
     * @return string id instance Orthanc
     */
    public static function simpanPdf(array $entri, string $noRm, string $isiPdf, Carbon $waktuRekam): string
    {
        $pasien = DB::table('rsmst_pasiens')->where('reg_no', $noRm)->first(['reg_no', 'reg_name', 'sex', 'birth_date']);
        if (! $pasien) {
            throw new \RuntimeException("Pasien {$noRm} tidak ditemukan di master pasien.");
        }
        // '\\' '^' '=' punya arti khusus di DICOM; batas teks 64 karakter (pola WorklistAlat::teks).
        $teks = fn (?string $nilai): string => trim(mb_substr(Str::squish(str_replace(['\\', '^', '='], ' ', Str::ascii((string) $nilai))), 0, 64));

        return app(OrthancClient::class)->simpanPdf([
            'StudyInstanceUID' => WorklistAlat::studyUid((string) $entri['nomor']),
            'PatientID' => trim((string) $pasien->reg_no),
            'PatientName' => $teks($pasien->reg_name),
            'PatientBirthDate' => $pasien->birth_date ? Carbon::parse($pasien->birth_date)->format('Ymd') : '',
            'PatientSex' => ['L' => 'M', 'P' => 'F'][$pasien->sex] ?? '',
            'AccessionNumber' => (string) $entri['nomor'],
            'StudyDescription' => $teks($entri['pemeriksaan'] ?? 'Pemeriksaan Alat'),
            'SeriesDescription' => 'PDF dari alat',
            'ReferringPhysicianName' => $teks($entri['order']['drPengirim'] ?? ''),
            'Modality' => (string) self::modalitas($entri),
            'StudyDate' => $waktuRekam->format('Ymd'),
            'StudyTime' => $waktuRekam->format('His'),
        ], $isiPdf);
    }

    /** PDF hasil bacaan (sudah TTD-E) — dipakai EMR dan Hasil Penunjang. */
    public static function pdf(array $entri, string $regNo, string $dokterPengirim): \Barryvdh\DomPDF\PDF
    {
        $pasien = DB::table('rsmst_pasiens')->where('reg_no', $regNo)
            ->first(['reg_no', 'reg_name', 'sex', DB::raw("to_char(birth_date,'dd/mm/yyyy') as birth_date"), 'birth_place', 'address']);

        return Pdf::loadView('pages.components.rekam-medis.penunjang.pemeriksaan-alat.pemeriksaan-alat-print', [
            'pasien' => $pasien,
            'entri' => $entri,
            // Dokter pengirim & pembaca dari entri (pola dr_pengirim / dr_radiologi_id); entri lama → dokter kunjungan / penekan TTD-E.
            'dokterPengirim' => ($entri['order']['drPengirim'] ?? '') ?: $dokterPengirim,
            'namaDokterPembaca' => ($entri['bacaan']['drName'] ?? '') ?: ($entri['bacaan']['ttd']['nama'] ?? ''),
            'ttdDokter' => User::where('myuser_code', ($entri['bacaan']['drId'] ?? '') ?: ($entri['bacaan']['ttd']['kode'] ?? ''))->value('myuser_ttd_image'),
        ])->setPaper('A4', 'portrait');
    }

    /**
     * Riwayat pemeriksaan alat satu pasien dari semua kunjungan RJ, UGD, dan RI; terbaru dulu (yang batal tidak ikut).
     * Oracle 10g tak bisa membaca JSON, jadi kunjungan disaring dulu dengan DBMS_LOB.INSTR lalu CLOB-nya dibaca.
     *
     * @return list<array{jalur: string, noKunjungan: string, tanggal: string, unit: string, dokter: string, entri: array}>
     */
    public static function riwayatPasien(string $regNo): array
    {
        if (trim($regNo) === '') {
            return [];
        }
        $riwayat = [];
        foreach (self::KUNJUNGAN as $jalur => $kunjunganTabel) {
            $query = DB::table($kunjunganTabel['tabel'].' as kh')
                ->leftJoin('rsmst_doctors as dr', 'kh.dr_id', '=', 'dr.dr_id')
                ->where('kh.reg_no', $regNo)
                ->whereRaw("DBMS_LOB.INSTR(kh.{$kunjunganTabel['json']}, '\"pemeriksaanAlat\"') > 0");
            // Unit: poli untuk RJ/UGD, ruang untuk RI.
            $query = $jalur === 'RI'
                ? $query->leftJoin('rsmst_rooms as ru', 'kh.room_id', '=', 'ru.room_id')->addSelect('ru.room_name as unit')
                : $query->leftJoin('rsmst_polis as po', 'kh.poli_id', '=', 'po.poli_id')->addSelect('po.poli_desc as unit');
            $kunjunganList = $query->addSelect([
                "kh.{$kunjunganTabel['kunci']} as no_kunjungan",
                DB::raw("to_char(kh.{$kunjunganTabel['tanggal']},'dd/mm/yyyy hh24:mi') as tanggal"),
                DB::raw("to_char(kh.{$kunjunganTabel['tanggal']},'yyyymmddhh24miss') as urutan"),
                'dr.dr_name',
            ])->get();
            if ($kunjunganList->isEmpty()) {
                continue;
            }
            $jsonList = OracleLob::readMany($kunjunganTabel['tabel'], $kunjunganTabel['kunci'], $kunjunganList->pluck('no_kunjungan')->map(fn($noKunjungan) => (string) $noKunjungan)->all(), $kunjunganTabel['json']);
            foreach ($kunjunganList as $kunjungan) {
                $data = json_decode((string) ($jsonList[(string) $kunjungan->no_kunjungan] ?? ''), true) ?: [];
                foreach (array_reverse((array) ($data['pemeriksaanAlat'] ?? [])) as $entri) {
                    if (empty($entri['batal'])) {
                        $riwayat[] = [
                            'jalur' => $jalur,
                            'noKunjungan' => (string) $kunjungan->no_kunjungan,
                            'tanggal' => (string) $kunjungan->tanggal,
                            'urutan' => (string) $kunjungan->urutan,
                            'unit' => (string) $kunjungan->unit,
                            'dokter' => (string) $kunjungan->dr_name,
                            'entri' => $entri,
                        ];
                    }
                }
            }
        }
        // Terbaru dulu lintas jalur; di dalam satu kunjungan urutan entri (terbaru dulu) dipertahankan.
        usort($riwayat, fn($kiri, $kanan) => strcmp($kanan['urutan'], $kiri['urutan']));

        return $riwayat;
    }
}
