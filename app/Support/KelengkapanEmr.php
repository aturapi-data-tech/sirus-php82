<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Aturan bersama kelengkapan EMR RJ/UGD/RI (EmrCompleteness*Trait) — murni, tanpa query DB.
 *
 * Perubahan 2026-10-28 (keputusan user):
 *   - Koding SNOMED TIDAK lagi masuk % EMR: kode diisi coder di layar Coding SATUSEHAT sesudah
 *     pelayanan, jadi bukan beban pengisi EMR. Ditampilkan terpisah lewat kodingSatuSehat().
 *     Pengecualian: di RJ, kode SNOMED KELUHAN UTAMA dihitung sebagai butir Anamnesa
 *     (EmrCompletenessRJTrait). UGD/RI tidak.
 *   - Kondisi Saat Pulang (wajib SATUSEHAT) dihitung di Perencanaan hanya untuk kunjungan
 *     mulai 28/10/2026 (RI: pasien PULANG mulai tanggal itu) — angka lama tidak bergeser.
 *   - Kolom tambahan opsional (keluhan penyerta, riwayat keluarga, riwayat pengobatan, status
 *     psikologis, prognosis) TAMPIL di daftar periksa dengan tanda 'opsional' => true, TIDAK dihitung.
 */
final class KelengkapanEmr
{
    public const MULAI_KONDISI_PULANG = '28/10/2026';

    /** Tanggal 'd/m/Y[ H:i:s]' ≥ MULAI_KONDISI_PULANG → kondisi pulang ikut dinilai. Kosong/tak terbaca = tidak. */
    public static function wajibKondisiPulang(?string $tanggal): bool
    {
        $teks = substr(trim((string) $tanggal), 0, 10);
        if ($teks === '') {
            return false;
        }
        try {
            return Carbon::createFromFormat('d/m/Y', $teks)->startOfDay()
                ->gte(Carbon::createFromFormat('d/m/Y', self::MULAI_KONDISI_PULANG)->startOfDay());
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Penilaian (nyeri / risiko jatuh / …) dianggap ada bila DAFTAR entrinya tak kosong. Format lama =
     * satu objek template (daftar pilihan / skala berlabel, mis. "skalaMorseTab" + skor 0) — bukan
     * penilaian sungguhan, tak dihitung; sama dengan kartu SATUSEHAT yang juga mengabaikannya.
     */
    public static function adaEntriPenilaian(mixed $node): bool
    {
        return is_array($node) && $node !== [] && array_is_list($node);
    }

    /** Status psikologis terisi: ada toggle dicentang (termasuk "tidak ada kelainan") atau keterangan lain. */
    public static function statusPsikologisTerisi(array $statusPsikologis): bool
    {
        return \App\Support\Terminologi\C04ObservationStatusPsikologis::aktif($statusPsikologis) !== []
            || filled($statusPsikologis['sebutstatusPsikologis'] ?? null);
    }

    /** Alergi ter-coding: "tidak ada" (716186003 di snomedCode) ATAU daftar alergen ber-kode (layar Coding). */
    public static function alergiTerkode(array $alergi): bool
    {
        if (filled($alergi['snomedCode'] ?? null)) {
            return true;
        }
        foreach ((array) ($alergi['alergenList'] ?? []) as $alergen) {
            if (filled($alergen['kode'] ?? $alergen['snomedCode'] ?? $alergen['kfaCode'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indikator kesiapan Coding SATUSEHAT RJ/UGD (terpisah dari % EMR; di RJ kode keluhan utama
     * juga ikut % lewat Anamnesa): Keluhan Utama & Alergi yang
     * teksnya terisi — sudah dikode atau belum. Field kosong tidak dinilai (urusan EMR).
     *
     * @return array{persen: int|null, items: array<int, array{label: string, value: string, code: string, displayId: string, terkode: bool}>}
     */
    public static function kodingSatuSehat(array $anamnesa): array
    {
        $keluhan = (array) ($anamnesa['keluhanUtama'] ?? []);
        $alergi = (array) ($anamnesa['alergi'] ?? []);
        $kodeAlergen = collect((array) ($alergi['alergenList'] ?? []))
            ->map(fn($alergen) => (string) ($alergen['kode'] ?? $alergen['snomedCode'] ?? $alergen['kfaCode'] ?? ''))
            ->filter()->implode(', ');

        $items = [
            [
                'label' => 'Keluhan Utama',
                'value' => (string) ($keluhan['keluhanUtama'] ?? ''),
                'code' => (string) ($keluhan['snomedCode'] ?? ''),
                'displayId' => (string) ($keluhan['snomedDisplayId'] ?? ''),
                'terkode' => filled($keluhan['snomedCode'] ?? null),
            ],
            [
                'label' => 'Alergi',
                'value' => (string) ($alergi['alergi'] ?? ''),
                'code' => (string) (($alergi['snomedCode'] ?? '') ?: $kodeAlergen),
                'displayId' => (string) ($alergi['snomedDisplayId'] ?? ''),
                'terkode' => self::alergiTerkode($alergi),
            ],
        ];

        $dinilai = array_filter($items, fn($item) => filled($item['value']));

        return [
            'persen' => $dinilai === [] ? null : (int) round(count(array_filter($dinilai, fn($item) => $item['terkode'])) / count($dinilai) * 100),
            'items' => $items,
        ];
    }

    /* ── Teks isi butir daftar periksa ('nilai') — dipakai collectChecklist RJ/UGD/RI ── */

    /** Teks isian siap tampil; kosong / "-" → null. */
    public static function teks(mixed $nilai): ?string
    {
        $teks = is_scalar($nilai) ? trim((string) $nilai) : '';

        return $teks === '' || $teks === '-' ? null : $teks;
    }

    /** Angka + satuan ("80 x/mnt"); kosong / 0 → null. */
    public static function teksSatuan(mixed $nilai, string $satuan): ?string
    {
        $teks = self::teks($nilai);

        return $teks === null || $teks === '0' ? null : $teks . ' ' . $satuan;
    }

    /** Gabung potongan teks yang terisi dengan pemisah; kosong semua → null. */
    public static function gabungTeks(array $potonganList, string $pemisah = ' · '): ?string
    {
        $terisiList = array_filter(array_map(fn($potongan) => self::teks($potongan), $potonganList));

        return $terisiList === [] ? null : implode($pemisah, $terisiList);
    }

    /** Ringkas entri penilaian terakhir: "2 entri · terakhir 09/07/2026 22:26 — Tidak — petugas". */
    public static function teksEntriPenilaian(mixed $entriList, string $kunci): ?string
    {
        if (!self::adaEntriPenilaian($entriList)) {
            return null;
        }
        $entriTerakhir = (array) end($entriList);
        $isiTerakhir = (array) ($entriTerakhir[$kunci] ?? []);

        return self::gabungTeks([
            count($entriList) . ' entri',
            filled($entriTerakhir['tglPenilaian'] ?? null) ? 'terakhir ' . $entriTerakhir['tglPenilaian'] : null,
            self::gabungTeks([$isiTerakhir[$kunci] ?? null, $isiTerakhir['kategoriResiko'] ?? null, $entriTerakhir['petugasPenilai'] ?? null], ' — '),
        ]);
    }

    /** Daftar diagnosa ICD-10 JSON → "A09 — Diare (Primary)" per baris; tak ada → ''. */
    public static function teksDiagnosaIcd10(array $diagnosaList): string
    {
        return collect($diagnosaList)
            ->filter(fn($diagnosa) => is_array($diagnosa))
            ->map(fn($diagnosa) => self::gabungTeks([$diagnosa['icdX'] ?? null, $diagnosa['diagDesc'] ?? null], ' — ')
                . (filled($diagnosa['kategoriDiagnosa'] ?? null) ? ' (' . $diagnosa['kategoriDiagnosa'] . ')' : ''))
            ->filter()
            ->implode("\n");
    }
}
