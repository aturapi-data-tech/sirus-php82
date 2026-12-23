<?php

namespace App\Services\SatuSehat\Kirim;

use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use App\Services\SatuSehat\HasilKirim;

/**
 * SATU langkah kirim SATUSEHAT (= satu kartu di modal SATUSEHAT), mis. `encounter`, `condition`.
 *
 * Kelas langkah HANYA berisi aturan resource-nya:
 *   data apa yang dibaca  →  payload apa yang dikirim  →  key apa yang disimpan.
 * Yang bukan urusan langkah (kunci kirim, baca JSON kunjungan, simpan key, catat status, toast,
 * antrean, tampilan kartu) sudah diurus MesinKirim, SumberData per jalur, dan kartu umum.
 *
 * Menambah langkah baru = buat satu kelas turunan ini + daftarkan di DaftarLangkahKirim.
 */
abstract class LangkahKirim
{
    // Token, HTTP, log, konversi UTC. Kelas turunan boleh menambah trait resource (EncounterTrait, …)
    // sebagai penyusun payload.
    use SatuSehatTrait;

    /** Nama langkah: kunci di DaftarLangkahKirim, kolom LANGKAH tabel status, event kartu. */
    abstract public function nama(): string;

    /** Judul & keterangan singkat di kartu. */
    abstract public function judul(): string;

    abstract public function keterangan(): string;

    /**
     * Key node `satusehat` yang BOLEH ditulis langkah ini. KonteksKirim menolak key lain —
     * satu langkah tak bisa menimpa id milik langkah lain.
     *
     * @return list<string>
     */
    abstract public function keyMilik(): array;

    /**
     * Kirim. Data tak lengkap → lempar \DomainException (jadi "gagal data", tidak diulang antrean).
     * Galat HTTP / SATUSEHAT dibiarkan terlempar (jadi "gagal sementara", diulang antrean).
     */
    abstract public function kirim(KonteksKirim $konteks): HasilKirim;

    /**
     * Isi yang AKAN dikirim, untuk panel pratinjau kartu.
     *
     * @return list<array{label: string, nilai: string, ket?: string}>
     */
    abstract public function pratinjau(KonteksKirim $konteks): array;

    /** Kalimat panel pratinjau saat tak ada yang akan dikirim — sebut sebabnya (data EMR mana yang kosong). */
    public function teksPratinjauKosong(): string
    {
        return 'Belum ada data yang akan dikirim — lihat pesan saat menekan Kirim.';
    }

    /** Keadaan kartu: sudah terkirim?, tulisan tombol, catatan di bawah judul. */
    abstract public function keadaan(KonteksKirim $konteks): KeadaanKartu;

    /** true selama periksaPerubahan(): makeRequest() menolak SEMUA panggilan HTTP (SatuSehatTrait). */
    protected bool $modePeriksaPerubahan = false;

    /**
     * true bila kiriman ini dari petugas (tombol Kirim, Kirim Semua, Monitoring) — diisi MesinKirim::jalankan().
     * Dipakai samakanItemTanpaSidik(): item yang terkirim SEBELUM ada sidik tidak bisa dipastikan sama dengan EMR.
     */
    protected bool $kirimManualAktif = false;

    /** Hitungan item terkirim tanpa sidik selama periksaPerubahan() → catatan abu-abu kartu ("tekan Kirim untuk menyamakan"). */
    protected int $jumlahItemTanpaSidik = 0;

    public function tandaiKirimManual(bool $kirimManual): void
    {
        $this->kirimManualAktif = $kirimManual;
    }

    /**
     * Item terkirim tanpa sidik (dikirim sebelum fitur sidik, 2026-12-23): isinya di SATUSEHAT tak diketahui.
     *  - kiriman manual → true: PUT isi EMR sekarang ke id lama SEKALI (aman, id tetap), lalu sidiknya dicatat;
     *  - antrean otomatis / periksa kartu → false: dibiarkan tanpa sidik (TIDAK dicatat sebagai patokan, supaya
     *    kiriman manual kelak masih bisa menyamakannya — kasus triase UGD diubah sesudah terkirim).
     */
    protected function samakanItemTanpaSidik(): bool
    {
        if ($this->modePeriksaPerubahan) {
            $this->jumlahItemTanpaSidik++;
        }

        return $this->kirimManualAktif && !$this->modePeriksaPerubahan;
    }

    /**
     * Langkah ber-sidik yang kirim()-nya hanya MEMBACA sampai titik kirim per item (kirimPerItem / loop sidik
     * sendiri) → boleh diperiksa dengan menjalankan kirim() dalam mode periksa. Bawaan false.
     */
    protected function bisaPeriksaPerubahan(): bool
    {
        return false;
    }

    /**
     * Isi EMR berubah sesudah terkirim? Dihitung TANPA mengirim & tanpa menyimpan: kirim() dijalankan dengan
     * konteks yang tak boleh menulis key apa pun, makeRequest() terkunci, dan berhenti di titik kirim lewat
     * PemeriksaanPerubahan. Apa pun yang lain (data kurang, galat) → null = tak bisa dipastikan.
     *
     * @return array{jumlah: int, teks: string}|null
     */
    public function periksaPerubahan(KonteksKirim $konteks): ?array
    {
        if (!$this->bisaPeriksaPerubahan()) {
            return null;
        }
        $konteksBacaSaja = new KonteksKirim($konteks->noKunjungan, $konteks->dataKunjungan, $konteks->sumberData, []);
        $this->modePeriksaPerubahan = true;
        $this->jumlahItemTanpaSidik = 0;
        try {
            $this->kirim($konteksBacaSaja);

            return $this->jumlahItemTanpaSidik > 0 ? ['jumlah' => 0, 'teks' => '', 'tanpaSidik' => $this->jumlahItemTanpaSidik] : null;
        } catch (PemeriksaanPerubahan $pemeriksaan) {
            $bagianPesanList = array_filter([
                $pemeriksaan->jumlahBerubah > 0 ? "{$pemeriksaan->jumlahBerubah} berubah" : '',
                $pemeriksaan->jumlahBaru > 0 ? "{$pemeriksaan->jumlahBaru} baru" : '',
            ]);

            return ['jumlah' => $pemeriksaan->jumlahBaru + $pemeriksaan->jumlahBerubah, 'teks' => 'Perlu kirim update: ' . implode(', ', $bagianPesanList), 'tanpaSidik' => $this->jumlahItemTanpaSidik];
        } catch (\Throwable) {
            return null;
        } finally {
            $this->modePeriksaPerubahan = false;
            $this->idPerbaruiSatuSehat = null;
        }
    }

    /** Dipanggil langkah ber-sidik dengan loop sendiri: hitungan selesai → hentikan kirim() di sini. */
    protected function laporPemeriksaan(int $jumlahBaru, int $jumlahBerubah): never
    {
        throw new PemeriksaanPerubahan($jumlahBaru, $jumlahBerubah);
    }

    /**
     * Nama kunci kirim. Dua langkah yang mengubah resource SAMA memakai kunci yang sama
     * (encounter & encounter-selesai sama-sama mengubah Encounter).
     */
    public function namaKunci(): string
    {
        return $this->nama();
    }

    /** Dipanggil MesinKirim sebelum kirim(): kredensial dari config (Pengaturan Integrasi). */
    public function siapkan(): void
    {
        $this->initializeSatuSehat();
    }

    /**
     * PETA PER ITEM — kirim hanya item yang kuncinya BELUM ada di peta (kunci item → id SATUSEHAT).
     *
     *  - Item yang sudah terkirim dilewati → kirim ulang MELANJUTKAN sisa, tidak menggandakan, dan item
     *    yang ditambahkan belakangan ikut terkirim.
     *  - Galat di tengah: peta yang sudah terisi DISIMPAN dulu, lalu galat diteruskan ke MesinKirim
     *    (gagal sementara → antrean mencoba lagi mulai dari item yang tersisa).
     *  - Kunci item WAJIB stabil antar-kiriman (mis. kode LOINC, productId, tanggal penilaian) — jangan
     *    nomor urut yang bisa bergeser.
     *
     *  - SIDIK (bila $sidikTerkirimPerKunci diberikan, bukan null): tiap item disidik (hash isinya). Item yang sudah
     *    terkirim tapi isinya berubah → PUT ke id lama lewat perbaruiLewat(). Item terkirim yang belum
     *    punya sidik (dikirim sebelum fitur ini): kiriman manual PUT isi sekarang, otomatis dibiarkan. Item yang hilang
     *    dari EMR dibiarkan di SATUSEHAT (keputusan user 2026-12-19).
     *
     * @param  array<string, string>  $petaIdSatuSehat        peta yang sudah tersimpan
     * @param  array<string, mixed>   $itemPerKunci  semua item yang seharusnya terkirim
     * @param  callable(mixed, string): string  $kirimSatu   kirim satu item → id ('' = SATUSEHAT tak mengembalikan id)
     * @param  callable(array<string, string>, array<string, string>): void  $simpanPeta  tulis peta id (+ sidik) ke JSON
     * @param  array<string, string>|null  $sidikTerkirimPerKunci  sidik tersimpan; null = tanpa fitur perbarui
     * @return array{petaId: array<string, string>, sidikPerKunci: array<string, string>, jumlahBaru: int, jumlahDiperbarui: int, tanpaIdList: list<string>}
     */
    protected function kirimPerItem(array $petaIdSatuSehat, array $itemPerKunci, callable $kirimSatu, callable $simpanPeta, ?array $sidikTerkirimPerKunci = null): array
    {
        $pakaiSidik = $sidikTerkirimPerKunci !== null;
        $sidikPerKunci = (array) $sidikTerkirimPerKunci;
        if ($this->modePeriksaPerubahan) {
            // periksaPerubahan(): hitung saja, jangan kirim/simpan. Item lama tanpa sidik = patokan, tak dihitung.
            $jumlahBaruPeriksa = 0;
            $jumlahBerubahPeriksa = 0;
            foreach ($itemPerKunci as $kunciItem => $itemKirim) {
                $kunciItem = (string) $kunciItem;
                if (!isset($petaIdSatuSehat[$kunciItem])) {
                    $jumlahBaruPeriksa++;
                } elseif ($pakaiSidik && isset($sidikPerKunci[$kunciItem]) && $sidikPerKunci[$kunciItem] !== $this->sidik($itemKirim)) {
                    $jumlahBerubahPeriksa++;
                } elseif ($pakaiSidik && !isset($sidikPerKunci[$kunciItem])) {
                    $this->jumlahItemTanpaSidik++;
                }
            }
            $this->laporPemeriksaan($jumlahBaruPeriksa, $jumlahBerubahPeriksa);   // selalu berhenti di sini (0/0 = tak berubah)
        }
        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $tanpaIdList = [];
        try {
            foreach ($itemPerKunci as $kunciItem => $itemKirim) {
                $kunciItem = (string) $kunciItem;
                $sidikItem = $pakaiSidik ? $this->sidik($itemKirim) : '';
                if (isset($petaIdSatuSehat[$kunciItem])) {
                    if (!$pakaiSidik || ($sidikPerKunci[$kunciItem] ?? '') === $sidikItem) {
                        continue;
                    }
                    if (!isset($sidikPerKunci[$kunciItem]) && !$this->samakanItemTanpaSidik()) {
                        continue;   // item lama tanpa sidik: hanya kiriman manual yang menyamakannya (PUT)
                    }
                    $this->perbaruiLewat($petaIdSatuSehat[$kunciItem], fn() => $kirimSatu($itemKirim, $kunciItem));
                    $sidikPerKunci[$kunciItem] = $sidikItem;
                    $jumlahDiperbarui++;
                    continue;
                }
                $idSatuSehat = $kirimSatu($itemKirim, $kunciItem);
                if ($idSatuSehat === '') {
                    $tanpaIdList[] = $kunciItem;
                    continue;
                }
                $petaIdSatuSehat[$kunciItem] = $idSatuSehat;
                if ($pakaiSidik) {
                    $sidikPerKunci[$kunciItem] = $sidikItem;
                }
                $jumlahBaru++;
            }
        } catch (\Throwable $exception) {
            // Dibungkus try sendiri supaya kegagalan menyimpan tidak menutupi galat aslinya.
            try {
                $simpanPeta($petaIdSatuSehat, $sidikPerKunci);
            } catch (\Throwable) {
            }
            throw $exception;
        }
        $simpanPeta($petaIdSatuSehat, $sidikPerKunci);

        return ['petaId' => $petaIdSatuSehat, 'sidikPerKunci' => $sidikPerKunci, 'jumlahBaru' => $jumlahBaru,
            'jumlahDiperbarui' => $jumlahDiperbarui, 'tanpaIdList' => $tanpaIdList];
    }

    /**
     * Jalankan $kirimResource dengan pengait perbarui terpasang: POST pertama di dalamnya menjadi PUT ke $idSatuSehat
     * (SatuSehatTrait::makeRequest). Pengait selalu dilepas lagi, juga bila $kirimResource gagal sebelum mengirim.
     */
    protected function perbaruiLewat(string $idSatuSehat, callable $kirimResource): mixed
    {
        $this->idPerbaruiSatuSehat = $idSatuSehat;
        try {
            return $kirimResource();
        } finally {
            $this->idPerbaruiSatuSehat = null;
        }
    }

    /** Sidik isi item: hash dari isinya dengan kunci array diurutkan, supaya urutan field tak dianggap perubahan. */
    protected function sidik(mixed $itemKirim): string
    {
        $urutkan = function (mixed $nilaiSidik) use (&$urutkan): mixed {
            if (!is_array($nilaiSidik)) {
                return $nilaiSidik;
            }
            if (!array_is_list($nilaiSidik)) {
                ksort($nilaiSidik);
            }

            return array_map($urutkan, $nilaiSidik);
        };

        return sha1(json_encode($urutkan($itemKirim), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Pola sidik untuk langkah SATU resource per kunjungan (keluhan utama, alergi, rencana tindak lanjut, …):
     *   id belum ada            → POST, simpan id + sidik;
     *   id ada, isi berubah     → PUT ke id yang sama (perbaruiLewat), simpan sidik baru;
     *   id ada, isi sama        → tidak dikirim.
     * Terkirim sebelum sidik ada → kiriman manual: PUT isi sekarang (samakanItemTanpaSidik); otomatis: dibiarkan.
     * Mode periksa perubahan (kartu kuning): hanya melapor lewat PemeriksaanPerubahan — tanpa HTTP, tanpa simpan.
     *
     * @param  callable(array): array  $kirimResource  fn($payloadResource) => $this->createXxx($payloadResource)
     * @param  callable(string, string): void  $simpanIdDanSidik  fn($idResource, $sidikResource) — tulis id & sidik ke node satusehat
     * @return 'baru'|'diperbarui'|'sama'
     */
    protected function kirimSatuResourceBerSidik(string $idResourceTerkirim, mixed $sidikResourceTerkirim, array $payloadResource, callable $kirimResource, callable $simpanIdDanSidik): string
    {
        $sidikPayloadSekarang = $this->sidik($payloadResource);
        if ($idResourceTerkirim !== '' && $sidikResourceTerkirim === $sidikPayloadSekarang) {
            return 'sama';
        }
        if ($idResourceTerkirim !== '' && blank($sidikResourceTerkirim) && !$this->samakanItemTanpaSidik()) {
            return 'sama';
        }
        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($idResourceTerkirim === '' ? 1 : 0, $idResourceTerkirim === '' ? 0 : 1);
        }
        if ($idResourceTerkirim !== '') {
            $this->perbaruiLewat($idResourceTerkirim, fn() => $kirimResource($payloadResource));
            $simpanIdDanSidik($idResourceTerkirim, $sidikPayloadSekarang);

            return 'diperbarui';
        }
        $responsKirimResource = $kirimResource($payloadResource);
        $idResourceBaru = (string) ($responsKirimResource['id'] ?? '') ?: throw new \RuntimeException('respons tanpa id.');
        $simpanIdDanSidik($idResourceBaru, $sidikPayloadSekarang);

        return 'baru';
    }

    /** Hasil kirimSatuResourceBerSidik() → pesan kartu yang seragam. */
    protected function hasilKirimSatuResource(string $statusKirimResource, string $namaDataEmr): HasilKirim
    {
        return match ($statusKirimResource) {
            'baru' => HasilKirim::sukses("{$namaDataEmr} berhasil dikirim."),
            'diperbarui' => HasilKirim::sukses("{$namaDataEmr} diperbarui di SATUSEHAT (data EMR berubah)."),
            default => HasilKirim::sudahTerkirim("{$namaDataEmr} sudah terkirim, tidak ada perubahan."),
        };
    }

    /** Hasil kirimPerItem() → pesan kartu yang seragam ("Alergi berhasil dikirim (1 alergen baru, 1 diperbarui, 3 total)."). */
    protected function hasilKirimBanyakItem(array $hasilKirimBanyakItem, string $namaDataEmr, string $satuanItem = 'item'): HasilKirim
    {
        if ($hasilKirimBanyakItem['tanpaIdList'] !== []) {
            return HasilKirim::gagalSementara("{$namaDataEmr}: SATUSEHAT tidak mengembalikan id untuk " . implode(', ', $hasilKirimBanyakItem['tanpaIdList']) . '.');
        }
        if ($hasilKirimBanyakItem['jumlahBaru'] + $hasilKirimBanyakItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sudahTerkirim("{$namaDataEmr} sudah terkirim, tidak ada perubahan.");
        }

        return HasilKirim::sukses("{$namaDataEmr} berhasil dikirim (" . $this->ringkasPerItem($hasilKirimBanyakItem, $satuanItem) . ').');
    }

    /** Ringkasan hasil per item untuk pesan: "2 baru, 1 diperbarui, 5 total". */
    protected function ringkasPerItem(array $hasilPerItem, string $satuan = 'item'): string
    {
        $bagianRingkasanList = [];
        if ($hasilPerItem['jumlahBaru'] > 0) {
            $bagianRingkasanList[] = "{$hasilPerItem['jumlahBaru']} {$satuan} baru";
        }
        if (($hasilPerItem['jumlahDiperbarui'] ?? 0) > 0) {
            $bagianRingkasanList[] = "{$hasilPerItem['jumlahDiperbarui']} diperbarui";
        }
        $bagianRingkasanList[] = count($hasilPerItem['petaId']) . ' total';

        return implode(', ', $bagianRingkasanList);
    }

    /**
     * Kunci unik untuk item yang bisa muncul lebih dari sekali (mis. obat sama diresepkan dua kali):
     * kemunculan pertama = kunci apa adanya, berikutnya diberi akhiran #2, #3, …
     *
     * @param  array<string, int>  $jumlahPerKunci  penghitung, diteruskan antar-panggilan
     */
    protected function kunciUnik(string $kunciDasar, array &$jumlahPerKunci): string
    {
        $jumlahPerKunci[$kunciDasar] = ($jumlahPerKunci[$kunciDasar] ?? 0) + 1;

        return $jumlahPerKunci[$kunciDasar] === 1 ? $kunciDasar : "{$kunciDasar}#{$jumlahPerKunci[$kunciDasar]}";
    }

    /** Nama item yang ditolak SATUSEHAT pada galat terakhir ("Ceftriaxone (20/12 08:00)"), '' bila galatnya bukan dari kiriman. */
    public function namaItemDitolak(): string
    {
        return $this->payloadGagalSatuSehat !== null ? NamaItemPayload::dari($this->payloadGagalSatuSehat) : '';
    }

    public function ringkasGalat(\Throwable $exception): string
    {
        return $this->ringkasErrorSatuSehat($exception);
    }
}
