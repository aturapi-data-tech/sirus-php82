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
     * Pemeriksaan yang dikenal. jalur = jalur pelayanan yang boleh memilihnya (RJ/UGD/RI);
     * modalitas = kode DICOM alatnya. Muncul di EMR hanya bila ada alat aktif bermodalitas itu di Master Alat PACS, yang juga
     * mengatur poli RJ-nya (pilihanUntuk).
     * loinc = kode pemeriksaan untuk SATUSEHAT; templat = isi awal Hasil Bacaan (HTML) saat bacaan masih kosong.
     * satuSehat = false: jenis ini belum dikirim ke SATUSEHAT.
     * Bacaan sengaja teks bebas seperti bacaan radiologi, supaya jenis baru (echo, EKG, ...) cukup ditambah di sini.
     */
    public const JENIS = [
        'usg-kandungan' => [
            'nama' => 'USG Kandungan',
            'jalur' => ['RJ', 'UGD', 'RI'],
            'modalitas' => 'US',
            'satuSehat' => true,
            // Kode pemeriksaan untuk SATUSEHAT (ServiceRequest, Observation, DiagnosticReport).
            'loinc' => ['code' => '11525-3', 'display' => 'US Pelvis Fetus for pregnancy'],
            'templat' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody>'
                .'<tr><td style="width: 40%;">Letak kehamilan</td><td></td></tr>'
                .'<tr><td>Jumlah janin</td><td></td></tr>'
                .'<tr><td>Detak jantung janin (DJJ)</td><td>x/menit</td></tr>'
                .'<tr><td>Kantong kehamilan (GS)</td><td>mm</td></tr>'
                .'<tr><td>Panjang janin (CRL)</td><td>mm</td></tr>'
                .'<tr><td>BPD / HC / AC / FL</td><td>mm</td></tr>'
                .'<tr><td>Taksiran berat janin</td><td>gram</td></tr>'
                .'<tr><td>Usia kehamilan (USG)</td><td>minggu hari</td></tr>'
                .'<tr><td>Perkiraan lahir (HPL)</td><td></td></tr>'
                .'</tbody></table><p><strong>Kesan:</strong></p><p></p>',
        ],
        'ekg' => [
            'nama' => 'EKG',
            'jalur' => ['RJ', 'UGD', 'RI'],
            'modalitas' => 'ECG',
            // Ditahan sampai payload EKG (kategori & kode) dan PDF-nya diuji di staging: ImagingStudy tidak bisa dibatalkan.
            'satuSehat' => false,
            'loinc' => ['code' => '11524-6', 'display' => 'EKG study'],
            'templat' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody>'
                .'<tr><td style="width: 40%;">Irama</td><td></td></tr>'
                .'<tr><td>Frekuensi</td><td>x/menit</td></tr>'
                .'<tr><td>Aksis</td><td></td></tr>'
                .'<tr><td>Gelombang P</td><td></td></tr>'
                .'<tr><td>Interval PR</td><td>detik</td></tr>'
                .'<tr><td>Kompleks QRS</td><td>detik</td></tr>'
                .'<tr><td>Segmen ST</td><td></td></tr>'
                .'<tr><td>Gelombang T</td><td></td></tr>'
                .'<tr><td>QTc</td><td>milidetik</td></tr>'
                .'</tbody></table><p><strong>Kesan:</strong></p><p></p>',
        ],
    ];

    /**
     * Entri ini dikirim ke SATUSEHAT? PDF dari alat FTP ditahan (apa pun jenisnya) sampai diuji di staging: ImagingStudy tidak
     * bisa dibatalkan. Jenis tak dikenal = true, supaya langkah kirim melaporkannya sebagai galat, bukan melewatkannya.
     */
    public static function dikirimKeSatuSehat(array $entri): bool
    {
        return empty($entri['gambar']['dariPdf']) && (self::JENIS[(string) ($entri['jenis'] ?? '')]['satuSehat'] ?? true);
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
     * Pilihan pemeriksaan untuk satu kunjungan: jenis yang punya alat aktif di Master Alat PACS (alatUntuk).
     *
     * @return array<string, string> kunci => nama
     */
    public static function pilihanUntuk(string $jalur, ?string $poliId = null, ?Collection $alatList = null): array
    {
        $alatList ??= AlatPacs::pemeriksaanList();
        $pilihan = [];
        foreach (self::JENIS as $kunci => $jenis) {
            if (!in_array($jalur, $jenis['jalur'], true)) {
                continue;
            }
            if (self::alatUntuk($kunci, $jalur, $poliId, $alatList)->isNotEmpty()) {
                $pilihan[$kunci] = $jenis['nama'];
            }
        }

        return $pilihan;
    }

    /** Alat yang melayani jenis ini: modalitasnya sama; pasien RJ juga harus sepoli, kecuali alatnya untuk semua poli. */
    private static function alatUntuk(string $jenis, string $jalur, ?string $poliId, Collection $alatList): Collection
    {
        $modalitas = AlatPacs::kelompok((string) (self::JENIS[$jenis]['modalitas'] ?? ''));

        return $alatList->filter(fn (object $alat) => AlatPacs::kelompok((string) $alat->modalitas) === $modalitas
            && ($jalur !== 'RJ' || blank($alat->poli_id) || (string) $alat->poli_id === trim((string) $poliId)));
    }

    /**
     * Petunjuk pengetikan nomor di alat. true = semua alat jenis ini lewat FTP: nomor diketik di ID Pasien supaya ikut di nama
     * berkas PDF. false = ada alat DICOM (atau alatnya tidak ada lagi): nomor di Accession Number, No. RM di Patient ID.
     */
    public static function lewatFtp(?string $jenis, string $jalur, ?string $poliId = null, ?Collection $alatList = null): bool
    {
        $alatList = self::alatUntuk((string) $jenis, $jalur, $poliId, $alatList ?? AlatPacs::pemeriksaanList());

        return $alatList->isNotEmpty() && $alatList->every(fn (object $alat) => AlatPacs::kirimFtp($alat));
    }

    /**
     * Gambar untuk satu nomor, diambil dari Orthanc saat itu juga. Yang No. RM-nya beda didahulukan supaya ketahuan.
     *
     * dariPdf hanya ada bila gambarnya PDF dari alat FTP.
     *
     * @return array{studyUid: string, jumlah: int, waktu: ?string, noRm: string, rmSama: bool, jumlahStudi: int, dariPdf?: bool}|null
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
        $studi = $studiList->first(fn (object $studi) => ! $rmSama($studi)) ?? $studiList->first();

        return [
            'studyUid' => (string) $studi->study_uid,
            'jumlah' => (int) $studiList->sum('jml_gambar'),
            'waktu' => $studi->studi_date ? Carbon::parse($studi->studi_date)->format('d/m/Y H:i:s') : null,
            'noRm' => trim((string) $studi->reg_no),
            'rmSama' => $rmSama($studi),
            'jumlahStudi' => $studiList->count(),
        ] + (BerkasAlat::dariPdf($nomor) ? ['dariPdf' => true] : []);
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
        $jenis = self::JENIS[$entri['jenis']];
        // '\\' '^' '=' punya arti khusus di DICOM; batas teks 64 karakter (pola WorklistAlat::teks).
        $teks = fn (?string $nilai): string => trim(mb_substr(Str::squish(str_replace(['\\', '^', '='], ' ', Str::ascii((string) $nilai))), 0, 64));

        return app(OrthancClient::class)->simpanPdf([
            'StudyInstanceUID' => WorklistAlat::studyUid((string) $entri['nomor']),
            'PatientID' => trim((string) $pasien->reg_no),
            'PatientName' => $teks($pasien->reg_name),
            'PatientBirthDate' => $pasien->birth_date ? Carbon::parse($pasien->birth_date)->format('Ymd') : '',
            'PatientSex' => ['L' => 'M', 'P' => 'F'][$pasien->sex] ?? '',
            'AccessionNumber' => (string) $entri['nomor'],
            'StudyDescription' => $teks($jenis['nama']),
            'SeriesDescription' => 'PDF dari alat',
            'ReferringPhysicianName' => $teks($entri['order']['drPengirim'] ?? ''),
            'Modality' => $jenis['modalitas'],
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
