<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * PEMETAAN KAMAR — mencocokkan master kamar SIRUS (rsmst_rooms) dengan data kamar di sistem luar, DUA ARAH:
 * kamar kita yang belum ada di sana, dan kamar di sana yang di kita sudah nonaktif / tidak dikenal.
 * Dipakai modal Kelola Kamar (master-kamar/registrasi-aplicares-sirs), tab Aplicares, SIRS, SATUSEHAT.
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
 *   ['kunci' => string, 'nama' => string, 'aktif' => bool, 'jumlah' => ?int, 'kode' => string]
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
        foreach ($online as $i => $o) {
            if ($o['kunci'] !== '') {
                $indeks[$o['kunci']] = $i;
            }
            if (($o['cadangan'] ?? '') !== '') {
                $cadangan[$o['cadangan']] = $i;
            }
        }

        // Satu kode di sana bisa dipakai BANYAK kamar (SIRS: id_t_tt per kelompok tipe TT). Jumlah bed
        // dibandingkan per kode: total bed semua kamar aktif yang memakai kode itu.
        $grup = [];
        foreach ($lokal as $r) {
            $k = trim((string) ($r->kunci_lokal ?? ''));
            if ($k !== '' && trim((string) $r->active_status) === '1') {
                $grup[$k]['bed'] = ($grup[$k]['bed'] ?? 0) + (int) $r->jumlah_bed;
                $grup[$k]['kamar'] = ($grup[$k]['kamar'] ?? 0) + 1;
            }
        }

        $baris = [];
        $terpakai = [];
        foreach ($lokal as $r) {
            $aktif = trim((string) $r->active_status) === '1';
            $kunciLokal = trim((string) ($r->kunci_lokal ?? ''));
            $i = $kunciLokal !== '' ? ($indeks[$kunciLokal] ?? null) : null;
            if ($i === null && $sumber === 'satusehat') {
                $i = $cadangan[(string) $r->room_id] ?? null;   // Location ada, room_uuid belum diisi
            }
            $o = $i !== null ? $online[$i] : null;
            if ($i !== null) {
                $terpakai[$i] = true;
            }

            $status = match (true) {
                $o !== null && $aktif && $o['aktif'] => 'cocok',
                $o !== null && $aktif && !$o['aktif'] => 'nonaktifSana',
                $o !== null && !$aktif && $o['aktif'] => 'nonaktifKita',
                $o !== null => 'cocok',                                  // dua-duanya nonaktif — selaras
                $aktif && $kunciLokal !== '' && $sumber !== 'aplicares' => 'putus',
                $aktif => 'belum',
                default => null,                                         // nonaktif & tak ada di sana — abaikan
            };
            if ($status === null) {
                continue;
            }

            $baris[] = [
                'status' => $status,
                'roomId' => (string) $r->room_id,
                'kamar' => (string) $r->room_name,
                'bangsal' => (string) ($r->bangsal_name ?? '-'),
                'aktifKita' => $aktif,
                'bedKita' => (int) $r->jumlah_bed,
                'dipakai' => (int) $r->jumlah_pakai,
                'kodeSana' => $o['kode'] ?? ($kunciLokal !== '' ? $kunciLokal : ''),
                'namaSana' => $o['nama'] ?? '',
                'aktifSana' => $o['aktif'] ?? null,
                'jumlahSana' => $o['jumlah'] ?? null,
                'bedKitaGrup' => $grup[$kunciLokal]['bed'] ?? (int) $r->jumlah_bed,
                'catatan' => match (true) {
                    $o !== null && $sumber === 'satusehat' && $kunciLokal !== $o['kunci'] => 'UUID Location belum diisi di master kamar — cocok lewat kode kamar',
                    ($grup[$kunciLokal]['kamar'] ?? 1) > 1 => 'Kode ini dipakai bersama ' . $grup[$kunciLokal]['kamar'] . ' kamar aktif (total bed ' . $grup[$kunciLokal]['bed'] . ')',
                    default => '',
                },
            ];
        }

        // Data di sana yang tak cocok dengan kamar mana pun.
        foreach ($online as $i => $o) {
            if (isset($terpakai[$i])) {
                continue;
            }
            $baris[] = [
                'status' => 'hanyaSana',
                'roomId' => '',
                'kamar' => '',
                'bangsal' => '',
                'aktifKita' => null,
                'bedKita' => null,
                'bedKitaGrup' => null,
                'dipakai' => null,
                'kodeSana' => $o['kode'],
                'namaSana' => $o['nama'],
                'aktifSana' => $o['aktif'],
                'jumlahSana' => $o['jumlah'],
                'catatan' => '',
            ];
        }

        $rekap = array_fill_keys(array_keys(self::STATUS), 0);
        foreach ($baris as $b) {
            $rekap[$b['status']]++;
        }

        // Yang butuh tindakan di atas, yang cocok di bawah.
        $urutan = array_flip(['nonaktifKita', 'hanyaSana', 'putus', 'nonaktifSana', 'belum', 'cocok']);
        usort($baris, fn ($a, $b) => $urutan[$a['status']] <=> $urutan[$b['status']]);

        return ['baris' => $baris, 'rekap' => $rekap];
    }
}
