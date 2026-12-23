<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Bekal satu kali kirim: JSON kunjungan yang dibaca SESUDAH kunci didapat, node `satusehat`,
 * dan jalan simpan yang dibatasi key milik langkah.
 */
final class KonteksKirim
{
    private array $nodeSatuSehat;

    /**
     * @param list<string> $keyMilikLangkah
     * @param bool $kirimManual true = dikirim petugas lewat tombol (kartu Kirim / Kirim Semua / monitoring), bukan
     *                          antrean Redis. Aksi pembatalan (entered-in-error isian EMR yang dihapus/diganti) hanya
     *                          boleh di kirim manual — keputusan user 2026-12-23 (kasus administrasi).
     */
    public function __construct(
        public readonly string $noKunjungan,
        public readonly array $dataKunjungan,
        public readonly SumberDataKunjungan $sumberData,
        private readonly array $keyMilikLangkah,
        public readonly bool $kirimManual = false,
    ) {
        $this->nodeSatuSehat = $dataKunjungan['satusehat'] ?? [];
    }

    /** Nilai di node `satusehat` (sudah termasuk yang baru disimpan langkah ini). */
    public function satuSehat(string $keySatuSehat, mixed $bawaan = null): mixed
    {
        return $this->nodeSatuSehat[$keySatuSehat] ?? $bawaan;
    }

    /**
     * Simpan key milik langkah — boleh dipanggil berkali-kali (mis. id Encounter disimpan SEGERA
     * sebelum langkah berikutnya, supaya tidak hilang bila langkah berikut gagal).
     */
    public function simpan(array $nilaiPerKey): void
    {
        $keyAsing = array_diff(array_keys($nilaiPerKey), $this->keyMilikLangkah);
        if (!empty($keyAsing)) {
            throw new \LogicException('Langkah mencoba menulis key milik langkah lain: ' . implode(', ', $keyAsing));
        }
        $this->sumberData->simpanKeySatuSehat($this->noKunjungan, $nilaiPerKey);
        $this->nodeSatuSehat = array_merge($this->nodeSatuSehat, $nilaiPerKey);
    }
}
