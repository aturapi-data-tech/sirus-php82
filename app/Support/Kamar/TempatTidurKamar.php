<?php

namespace App\Support\Kamar;

use App\Support\CakupanLocationKamar;
use Illuminate\Support\Facades\DB;

/**
 * DATA TEMPAT TIDUR KAMAR untuk dikirim ke BPJS Aplicares & SIRS Kemenkes — SATU sumber untuk semua pengirim
 * (tab Aplicares & SIRS Master Kamar, Update TT RI harian, detail kamar), supaya isi yang dikirim tidak saling menimpa
 * dengan format berbeda.
 *
 * Model tiap sistem:
 *   Aplicares  per KAMAR       — kunci (kodekelas, koderuang = room_id).
 *   SIRS       per KAMAR       — satu baris per kamar, masing-masing id_t_tt sendiri (rsmst_rooms.sirs_id_t_tt);
 *                                satu id_tt boleh punya banyak baris (data SIRS RS per Des 2026: KRIS C 8 baris).
 *                                Baris SIRS dicocokkan ke kamar lewat petakanSirs() (id_t_tt + nama kamar).
 *
 * Kapasitas = jumlah bed (rsmst_beds); terpakai = pasien rawat inap berstatus 'I' di kamar itu, dipotong ke
 * kapasitas (anomali status pulang yang dibalik bisa membuat terpakai > bed).
 */
final class TempatTidurKamar
{
    /** id_tt → nama tipe tempat tidur SIRS (referensi resmi /Referensi/tempat_tidur). */
    public const LABEL_TIPE_SIRS = [
        '1' => 'VVIP/ Super VIP',
        '2' => 'VIP',
        '3' => 'Kelas I',
        '4' => 'Kelas II',
        '5' => 'Kelas III',
        '6' => 'ICU Tanpa Ventilator',
        '7' => 'HCU',
        '8' => 'ICCU/ICVCU Tanpa Ventilator',
        '9' => 'RICU Tanpa Ventilator',
        '10' => 'NICU Tanpa Ventilator',
        '11' => 'PICU Tanpa Ventilator',
        '12' => 'Isolasi',
        '14' => 'Perinatologi',
        '24' => 'ICU Tekanan Negatif dengan Ventilator',
        '25' => 'ICU Tekanan Negatif tanpa Ventilator',
        '26' => 'ICU Tanpa Tekanan Negatif Dengan Ventilator',
        '27' => 'ICU Tanpa Tekanan Negatif Tanpa Ventilator',
        '28' => 'Isolasi Tekanan Negatif',
        '29' => 'Isolasi Tanpa Tekanan Negatif',
        '30' => 'NICU Khusus Covid',
        '31' => 'PICU Khusus Covid',
        '32' => 'IGD Khusus Covid',
        '33' => 'VK (TT Observasi di R Bersalin) Khusus Covid',
        '34' => 'Isolasi Perinatologi Khusus Covid',
        '36' => 'VK (TT Observasi di R Bersalin) Non Covid',
        '37' => 'Intermediate Ward (IGD)',
        '38' => 'ICU Dengan Ventilator',
        '39' => 'NICU Dengan Ventilator',
        '40' => 'PICU Dengan Ventilator',
        '50' => 'RICU Dengan Ventilator',
        '51' => 'ICCU/ICVCU Dengan Ventilator',
        '52' => 'KRIS C',
        '53' => 'KRIS B',
        '54' => 'KRIS A',
    ];

    /**
     * kodekelas → nama kelas Aplicares BPJS (referensi /rest/ref/kelas; contoh nyata dev 2026-12-07:
     * NON, VVP, VIP, UTM, KL1, KL2 …). Hanya untuk tampilan — kode di luar daftar tetap tampil apa adanya.
     */
    public const LABEL_KELAS_APLICARES = [
        'NON' => 'Non Kelas',
        'VVP' => 'VVIP',
        'VIP' => 'VIP',
        'UTM' => 'Utama',
        'KL1' => 'Kelas I',
        'KL2' => 'Kelas II',
        'KL3' => 'Kelas III',
        'ICU' => 'ICU',
        'ICC' => 'ICCU',
        'NIC' => 'NICU',
        'PIC' => 'PICU',
        'HCU' => 'HCU',
        'IGD' => 'IGD',
        'UGD' => 'UGD',
        'SAL' => 'Ruang Bersalin',
        'ISO' => 'Ruang Isolasi',
    ];

    /**
     * Semua kamar (aktif & nonaktif) beserta bed, terpakai sekarang, dan pemakaian 90 hari.
     *
     * @return array<string, array<string, mixed>> room_id => kamar
     */
    public static function semuaKamar(): array
    {
        $rows = DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_class as c', 'c.class_id', '=', 'r.class_id')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->leftJoin(DB::raw('(SELECT room_id AS room_id_bed, COUNT(*) AS jumlah_bed FROM rsmst_beds GROUP BY room_id) bd'), 'bd.room_id_bed', '=', 'r.room_id')
            ->leftJoin(DB::raw("(SELECT room_id AS room_id_inap, COUNT(*) AS jumlah_inap FROM rstxn_rihdrs WHERE ri_status = 'I' GROUP BY room_id) inap"), 'inap.room_id_inap', '=', 'r.room_id')
            ->leftJoin(DB::raw('(' . CakupanLocationKamar::sqlPemakaian() . ') p'), 'p.room_id_pakai', '=', 'r.room_id')
            ->select('r.room_id', 'r.room_name', 'r.class_id', 'r.active_status', 'r.aplic_kodekelas', 'r.sirs_id_tt', 'r.sirs_id_t_tt',
                'c.class_desc', 'b.bangsal_name',
                DB::raw('NVL(bd.jumlah_bed, 0) AS jumlah_bed'), DB::raw('NVL(inap.jumlah_inap, 0) AS jumlah_inap'), DB::raw('NVL(p.jumlah_pakai, 0) AS jumlah_pakai'))
            ->orderBy('b.bangsal_name')->orderBy('r.room_name')
            ->get();

        $kamarList = [];
        foreach ($rows as $row) {
            $kapasitas = (int) $row->jumlah_bed;
            $terpakai = min($kapasitas, (int) $row->jumlah_inap);
            $kamarList[(string) $row->room_id] = [
                'roomId' => (string) $row->room_id,
                'namaKamar' => trim((string) $row->room_name),
                'namaBangsal' => trim((string) ($row->bangsal_name ?? '')),
                'namaKelas' => trim((string) ($row->class_desc ?? '')),
                'classId' => (string) ($row->class_id ?? ''),
                'aktif' => trim((string) $row->active_status) === '1',
                'kodeKelasAplicares' => trim((string) ($row->aplic_kodekelas ?? '')),
                'idTtSirs' => trim((string) ($row->sirs_id_tt ?? '')),
                'idTTtSirs' => trim((string) ($row->sirs_id_t_tt ?? '')),
                'kapasitas' => $kapasitas,
                'terpakai' => $terpakai,
                'terpakaiTercatat' => (int) $row->jumlah_inap,
                'tersedia' => max(0, $kapasitas - $terpakai),
                'dipakai90Hari' => (int) $row->jumlah_pakai,
            ];
        }

        return $kamarList;
    }

    /** Kode kelas Aplicares per class_id, diambil dari kamar lain sekelas — cadangan kamar yang kodenya belum diisi. */
    public static function petaKelasAplicares(): array
    {
        return DB::table('rsmst_rooms')
            ->whereRaw('TRIM(aplic_kodekelas) IS NOT NULL')   // Oracle: '' = NULL
            ->selectRaw('class_id, MIN(aplic_kodekelas) AS kode')
            ->groupBy('class_id')->pluck('kode', 'class_id')->map(fn ($kode) => trim((string) $kode))->all();
    }

    /** SIRS menolak payload berisi apostrof ASCII → ganti apostrof tipografis (tampak sama). */
    public static function teksAman(string $teks, int $panjangMaks = 100): string
    {
        return mb_substr(trim(str_replace("'", "\u{2019}", $teks)), 0, $panjangMaks);
    }

    /** Nama ruang yang dikirim ke Aplicares & SIRS: "BANGSAL - KAMAR - KELAS". */
    public static function namaRuang(array $kamar): string
    {
        return self::teksAman(implode(' - ', array_filter([$kamar['namaBangsal'], $kamar['namaKamar'], $kamar['namaKelas']], fn ($bagian) => $bagian !== '')));
    }

    public static function payloadAplicares(array $kamar, string $kodeKelas): array
    {
        return [
            'kodekelas' => $kodeKelas,
            'koderuang' => $kamar['roomId'],
            'namaruang' => self::namaRuang($kamar),
            'kapasitas' => $kamar['kapasitas'],
            'tersedia' => $kamar['tersedia'],
            'tersediapria' => 0,
            'tersediawanita' => 0,
            'tersediapriawanita' => $kamar['tersedia'],
        ];
    }

    /** Satu baris SIRS milik satu kamar. */
    public static function payloadSirs(array $kamar): array
    {
        return [
            'ruang' => self::namaRuang($kamar),
            'jumlah_ruang' => 1,
            'jumlah' => $kamar['kapasitas'],
            'terpakai' => $kamar['terpakai'],
            'terpakai_suspek' => 0,
            'terpakai_konfirmasi' => 0,
            'antrian' => 0,
            'prepare' => 0,
            'prepare_plan' => 0,
            'covid' => 0,
        ];
    }

    /**
     * Cocokkan baris SIRS (GET Fasyankes) ke kamar master. Baris tanpa id_t_tt (daftar tipe yang belum dipakai RS)
     * diabaikan. Satu baris hanya untuk satu kamar, urutan prioritas:
     *   1. id_t_tt tersimpan di kamar DAN nama kamar ada di nama ruang SIRS;
     *   2. nama bangsal DAN nama kamar ada di nama ruang SIRS (segmen di antara " - ");
     *   3. nama kamar saja;
     *   4. id_t_tt tersimpan di kamar, dan id_t_tt itu tidak dipakai bersama kamar lain (sisa model lama per tipe).
     * Di tiap aturan kamar aktif didahulukan (nama kamar nonaktif bisa kembar dengan yang aktif).
     *
     * @param array<string, array> $kamarList hasil semuaKamar()
     * @return array{perKamar: array<string, array>, sisa: array<int, array>} baris: idTTt, idTt, tipe, ruang, jumlah, jumlahRuang, terpakai|null
     */
    public static function petakanSirs(array $kamarList, array $online): array
    {
        $rows = [];
        foreach ($online as $tempatTidurSirs) {
            $idTTt = trim((string) ($tempatTidurSirs['id_t_tt'] ?? ''));
            if ($idTTt === '') {
                continue;
            }
            $rows[$idTTt] = [
                'idTTt' => $idTTt,
                'idTt' => trim((string) ($tempatTidurSirs['id_tt'] ?? '')),
                'tipe' => (string) ($tempatTidurSirs['tt'] ?? ''),
                'ruang' => (string) ($tempatTidurSirs['ruang'] ?? ''),
                'jumlah' => (int) ($tempatTidurSirs['jumlah'] ?? 0),
                'jumlahRuang' => (int) ($tempatTidurSirs['jumlah_ruang'] ?? 0),
                'terpakai' => isset($tempatTidurSirs['terpakai']) && $tempatTidurSirs['terpakai'] !== '' ? (int) $tempatTidurSirs['terpakai'] : null,
            ];
        }

        $pemakaiIdTTt = array_count_values(array_filter(array_column($kamarList, 'idTTtSirs')));
        $segmen = fn (array $row) => array_map([self::class, 'normalNama'], explode(' - ', $row['ruang']));
        $namaCocok = fn (array $kamar, array $row) => in_array(self::normalNama($kamar['namaKamar']), $segmen($row), true);
        $bangsalCocok = fn (array $kamar, array $row) => $kamar['namaBangsal'] !== '' && in_array(self::normalNama($kamar['namaBangsal']), $segmen($row), true);
        $aturanList = [
            fn ($kamar, $row) => $row['idTTt'] === $kamar['idTTtSirs'] && $namaCocok($kamar, $row),
            fn ($kamar, $row) => $bangsalCocok($kamar, $row) && $namaCocok($kamar, $row),
            fn ($kamar, $row) => $namaCocok($kamar, $row),
            fn ($kamar, $row) => $row['idTTt'] === $kamar['idTTtSirs'] && ($pemakaiIdTTt[$kamar['idTTtSirs']] ?? 0) === 1,
        ];

        $urutanKamar = $kamarList;
        uasort($urutanKamar, fn ($kamarA, $kamarB) => $kamarB['aktif'] <=> $kamarA['aktif']);

        $perKamar = [];
        foreach ($aturanList as $aturan) {
            foreach ($urutanKamar as $roomId => $kamar) {
                if (isset($perKamar[$roomId])) {
                    continue;
                }
                foreach ($rows as $idTTt => $row) {
                    if ($aturan($kamar, $row)) {
                        $perKamar[$roomId] = $row;
                        unset($rows[$idTTt]);
                        break;
                    }
                }
            }
        }

        return ['perKamar' => $perKamar, 'sisa' => array_values($rows)];
    }

    /** Nama untuk dibandingkan: huruf besar, spasi rapat, ’ disamakan dengan ' (teksAman mengganti ' jadi ’). */
    public static function normalNama(string $nama): string
    {
        return preg_replace('/\s+/', ' ', mb_strtoupper(trim(str_replace("\u{2019}", "'", $nama))));
    }

    /**
     * Data SATU kamar dengan bentuk semuaKamar() — dipakai UpdateTtSirs / UpdateTtAplicares (job antrean), — tanpa hitungan pemakaian 90 hari (berat).
     *
     * @return array<string, mixed>|null
     */
    public static function satuKamar(string $roomId): ?array
    {
        $row = DB::table('rsmst_rooms as rm')
            ->leftJoin('rsmst_class as cl', 'cl.class_id', '=', 'rm.class_id')
            ->leftJoin('rsmst_bangsals as bg', 'bg.bangsal_id', '=', 'rm.bangsal_id')
            ->where('rm.room_id', $roomId)
            ->select('rm.room_id', 'rm.room_name', 'rm.class_id', 'rm.active_status', 'rm.aplic_kodekelas', 'rm.sirs_id_tt', 'rm.sirs_id_t_tt',
                'cl.class_desc', 'bg.bangsal_name',
                DB::raw('(SELECT COUNT(*) FROM rsmst_beds WHERE room_id = rm.room_id) AS jumlah_bed'),
                DB::raw("(SELECT COUNT(*) FROM rstxn_rihdrs WHERE room_id = rm.room_id AND ri_status = 'I') AS jumlah_inap"))
            ->first();
        if ($row === null) {
            return null;
        }
        $kapasitas = (int) $row->jumlah_bed;
        // Terpakai dijepit ke kapasitas: anomali (pasien pulang dibalikkan ke I) jangan sampai ke BPJS/SIRS.
        $terpakai = min($kapasitas, (int) $row->jumlah_inap);

        return [
            'roomId' => (string) $row->room_id,
            'namaKamar' => trim((string) $row->room_name),
            'namaBangsal' => trim((string) ($row->bangsal_name ?? '')),
            'namaKelas' => trim((string) ($row->class_desc ?? '')),
            'classId' => (string) ($row->class_id ?? ''),
            'aktif' => trim((string) $row->active_status) === '1',
            'kodeKelasAplicares' => trim((string) ($row->aplic_kodekelas ?? '')),
            'idTtSirs' => trim((string) ($row->sirs_id_tt ?? '')),
            'idTTtSirs' => trim((string) ($row->sirs_id_t_tt ?? '')),
            'kapasitas' => $kapasitas,
            'terpakai' => $terpakai,
            'terpakaiTercatat' => (int) $row->jumlah_inap,
            'tersedia' => max(0, $kapasitas - $terpakai),
        ];
    }
}
