<?php

namespace App\Support\Pacs;

use Carbon\Carbon;
use App\Models\User;
use App\Support\OracleLob;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pemeriksaan beralat DICOM yang dikerjakan dan dibaca dokter poli sendiri (USG kandungan, echo, EKG, ...).
 *
 * Disimpan di JSON kunjungan, kunci `pemeriksaanAlat` (daftar entri); id SATUSEHAT-nya kelak di `satusehat.alatKirim`.
 * Nomornya (A1001, A1002, ...) dari sequence SEQ_ALAT_ACSN: unik se-RS, tidak dipakai ulang walau batal, dan menjadi
 * Accession Number yang diketik dokter di alat. Gambar dicari di Orthanc lewat nomor itu. DDL: docs/ddl-pemeriksaan-alat.sql.
 * Status entri dibaca dari isinya: gambar kosong = menunggu pemeriksaan; bacaan.ttd terisi = selesai & terkunci.
 */
class PemeriksaanAlat
{
    private const POLA_NOMOR = '/^A\d{4,}$/D';

    /**
     * Pemeriksaan yang dikenal. jalur = jalur pelayanan yang boleh memilihnya (RJ/UGD/RI);
     * poli = poli_id RJ yang boleh memilihnya (UGD & RI tidak disaring poli); modalitas = kode DICOM alatnya.
     * loinc = kode pemeriksaan untuk SATUSEHAT; templat = isi awal Hasil Bacaan (HTML) saat bacaan masih kosong.
     * Bacaan sengaja teks bebas seperti bacaan radiologi, supaya jenis baru (echo, EKG, ...) cukup ditambah di sini.
     */
    public const JENIS = [
        'usg-kandungan' => [
            'nama' => 'USG Kandungan',
            'jalur' => ['RJ', 'UGD', 'RI'],
            'poli' => ['6'],
            'modalitas' => 'US',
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
    ];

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
     * Pilihan pemeriksaan untuk satu kunjungan: RJ disaring poli, UGD & RI semua jenis yang jalurnya cocok.
     *
     * @return array<string, string> kunci => nama
     */
    public static function pilihanUntuk(string $jalur, ?string $poliId = null): array
    {
        $pilihan = [];
        foreach (self::JENIS as $kunci => $jenis) {
            if (!in_array($jalur, $jenis['jalur'], true)) {
                continue;
            }
            if ($jalur === 'RJ' && !in_array(trim((string) $poliId), $jenis['poli'], true)) {
                continue;
            }
            $pilihan[$kunci] = $jenis['nama'];
        }

        return $pilihan;
    }

    /**
     * Gambar untuk satu nomor, diambil dari Orthanc saat itu juga. Yang No. RM-nya beda didahulukan supaya ketahuan.
     *
     * @return array{studyUid: string, jumlah: int, waktu: ?string, noRm: string, rmSama: bool, jumlahStudi: int}|null
     */
    public static function cariGambar(string $nomor, string $noRm): ?array
    {
        app(StudiService::class)->sinkronNomor($nomor);
        $studiList = DB::table('rstxn_pacs_studis')->where('accession_no', $nomor)->orderByDesc('studi_date')->get();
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
        ];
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
