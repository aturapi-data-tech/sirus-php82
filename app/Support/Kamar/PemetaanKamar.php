<?php

namespace App\Support\Kamar;

use App\Support\CakupanLocationKamar;
use Illuminate\Support\Facades\DB;

/**
 * PEMETAAN KAMAR — mencocokkan master kamar SIRUS (rsmst_rooms) dengan data kamar di sistem luar, DUA ARAH:
 * kamar kita yang belum ada di sana, dan kamar di sana yang di kita sudah nonaktif / tidak dikenal.
 * Dipakai tab Aplicares, SIRS, SATUSEHAT halaman Master Kamar (master-kamar/kelola-kamar, satu folder per tab).
 *
 * Kunci pencocokan (sama dengan cara masing-masing didaftarkan):
 *   aplicares  koderuang Aplicares   = rsmst_rooms.room_id
 *   sirs       id_t_tt SIRS          = rsmst_rooms.sirs_id_t_tt
 *   satusehat  Location.id           = rsmst_rooms.room_uuid   (cadangan: identifier location/{org} = room_id)
 *
 * "Dipakai" = masuk rawat 90 hari terakhir (CakupanLocationKamar::sqlPemakaian) — kamar nonaktif di master
 * yang masih dipakai tetap penting: kunjungannya tetap dilaporkan ke sistem luar.
 *
 * Murni hitung: tidak memanggil API, tidak menulis DB. Data online diberikan pemanggil dalam bentuk ringkas:
 *   ['kunci' => string, 'nama' => string, 'aktif' => bool, 'jumlah' => ?int, 'kode' => string, 'ekstra' => array]
 * ('ekstra' diteruskan apa adanya ke baris — mis. kodekelas Aplicares untuk tombol Hapus.)
 */
final class PemetaanKamar
{
    /** status => [label, varian badge x-badge] */
    public const STATUS = [
        'cocok' => ['Cocok', 'success'],
        'belum' => ['Belum terdaftar di sana', 'warning'],
        'putus' => ['Kode tersimpan tak ditemukan di sana', 'danger'],
        'nonaktifSana' => ['Nonaktif di sana, aktif di SIRUS', 'warning'],
        'nonaktifKita' => ['Nonaktif di SIRUS, masih ada di sana', 'danger'],
        'hanyaSana' => ['Hanya ada di sana', 'danger'],
    ];

    /**
     * @param 'aplicares'|'sirs'|'satusehat' $sumber
     * @param array<int, array{kunci: string, nama: string, aktif: bool, jumlah: ?int, kode: string, cadangan?: string}> $online
     * @return array{baris: array<int, array<string, mixed>>, rekap: array<string, int>}
     */
    public static function susun(string $sumber, array $online): array
    {
        $kolomKunci = match ($sumber) {
            'aplicares' => 'room_id',
            'sirs' => 'sirs_id_t_tt',
            'satusehat' => 'room_uuid',
        };

        $lokal = DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->leftJoin(DB::raw('(SELECT room_id AS room_id_bed, COUNT(*) AS jumlah_bed FROM rsmst_beds GROUP BY room_id) bd'), 'bd.room_id_bed', '=', 'r.room_id')
            ->leftJoin(DB::raw('(' . CakupanLocationKamar::sqlPemakaian() . ') p'), 'p.room_id_pakai', '=', 'r.room_id')
            ->select('r.room_id', 'r.room_name', 'r.active_status', 'b.bangsal_name', DB::raw("r.{$kolomKunci} AS kunci_lokal"),
                DB::raw('NVL(bd.jumlah_bed, 0) AS jumlah_bed'), DB::raw('NVL(p.jumlah_pakai, 0) AS jumlah_pakai'))
            ->orderBy('b.bangsal_name')->orderBy('r.room_name')
            ->get();

        // Indeks data online by kunci (+ kunci cadangan, mis. identifier room_id di Location).
        $indeks = $cadangan = [];
        foreach ($online as $posisiSana => $dataSana) {
            if ($dataSana['kunci'] !== '') {
                $indeks[$dataSana['kunci']] = $posisiSana;
            }
            if (($dataSana['cadangan'] ?? '') !== '') {
                $cadangan[$dataSana['cadangan']] = $posisiSana;
            }
        }

        // Satu kode di sana bisa dipakai BANYAK kamar (SIRS: id_t_tt per kelompok tipe TT). Jumlah bed
        // dibandingkan per kode: total bed semua kamar aktif yang memakai kode itu.
        $grup = [];
        foreach ($lokal as $row) {
            $kunci = trim((string) ($row->kunci_lokal ?? ''));
            if ($kunci !== '' && trim((string) $row->active_status) === '1') {
                $grup[$kunci]['bed'] = ($grup[$kunci]['bed'] ?? 0) + (int) $row->jumlah_bed;
                $grup[$kunci]['kamar'] = ($grup[$kunci]['kamar'] ?? 0) + 1;
            }
        }

        $rows = [];
        $terpakai = [];
        foreach ($lokal as $row) {
            $aktif = trim((string) $row->active_status) === '1';
            $kunciLokal = trim((string) ($row->kunci_lokal ?? ''));
            $posisiSana = $kunciLokal !== '' ? ($indeks[$kunciLokal] ?? null) : null;
            if ($posisiSana === null && $sumber === 'satusehat') {
                $posisiSana = $cadangan[(string) $row->room_id] ?? null;   // Location ada, room_uuid belum diisi
            }
            $dataSana = $posisiSana !== null ? $online[$posisiSana] : null;
            if ($posisiSana !== null) {
                $terpakai[$posisiSana] = true;
            }

            $status = match (true) {
                $dataSana !== null && $aktif && $dataSana['aktif'] => 'cocok',
                $dataSana !== null && $aktif && !$dataSana['aktif'] => 'nonaktifSana',
                $dataSana !== null && !$aktif && $dataSana['aktif'] => 'nonaktifKita',
                $dataSana !== null => 'cocok',                                  // dua-duanya nonaktif — selaras
                $aktif && $kunciLokal !== '' && $sumber !== 'aplicares' => 'putus',
                $aktif => 'belum',
                default => null,                                         // nonaktif & tak ada di sana — abaikan
            };
            if ($status === null) {
                continue;
            }

            $rows[] = [
                'status' => $status,
                'roomId' => (string) $row->room_id,
                'kamar' => (string) $row->room_name,
                'bangsal' => (string) ($row->bangsal_name ?? '-'),
                'aktifKita' => $aktif,
                'bedKita' => (int) $row->jumlah_bed,
                'dipakai' => (int) $row->jumlah_pakai,
                'kodeSana' => $dataSana['kode'] ?? ($kunciLokal !== '' ? $kunciLokal : ''),
                'namaSana' => $dataSana['nama'] ?? '',
                'aktifSana' => $dataSana['aktif'] ?? null,
                'jumlahSana' => $dataSana['jumlah'] ?? null,
                'kunciSana' => $dataSana['kunci'] ?? '',
                'ekstra' => $dataSana['ekstra'] ?? [],
                'kunciLokal' => $kunciLokal,
                'bedKitaGrup' => $grup[$kunciLokal]['bed'] ?? (int) $row->jumlah_bed,
                'catatan' => match (true) {
                    $dataSana !== null && $sumber === 'satusehat' && $kunciLokal !== $dataSana['kunci'] => 'UUID Location belum diisi di master kamar — cocok lewat kode kamar',
                    ($grup[$kunciLokal]['kamar'] ?? 1) > 1 => 'Kode ini dipakai bersama ' . $grup[$kunciLokal]['kamar'] . ' kamar aktif (total bed ' . $grup[$kunciLokal]['bed'] . ')',
                    default => '',
                },
            ];
        }

        // Data di sana yang tak cocok dengan kamar mana pun.
        foreach ($online as $posisiSana => $dataSana) {
            if (isset($terpakai[$posisiSana])) {
                continue;
            }
            $rows[] = [
                'status' => 'hanyaSana',
                'roomId' => '',
                'kamar' => '',
                'bangsal' => '',
                'aktifKita' => null,
                'bedKita' => null,
                'bedKitaGrup' => null,
                'dipakai' => null,
                'kodeSana' => $dataSana['kode'],
                'namaSana' => $dataSana['nama'],
                'aktifSana' => $dataSana['aktif'],
                'jumlahSana' => $dataSana['jumlah'],
                'kunciSana' => $dataSana['kunci'],
                'ekstra' => $dataSana['ekstra'] ?? [],
                'kunciLokal' => '',
                'catatan' => '',
            ];
        }

        $rekap = array_fill_keys(array_keys(self::STATUS), 0);
        foreach ($rows as $row) {
            $rekap[$row['status']]++;
        }

        // Yang butuh tindakan di atas, yang cocok di bawah.
        $urutan = array_flip(['nonaktifKita', 'hanyaSana', 'putus', 'nonaktifSana', 'belum', 'cocok']);
        usort($rows, fn ($rowA, $rowB) => $urutan[$rowA['status']] <=> $urutan[$rowB['status']]);

        return ['baris' => $rows, 'rekap' => $rekap];
    }
}
