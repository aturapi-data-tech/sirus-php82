<?php

namespace App\Http\Traits\Txn\Rj;

use Carbon\Carbon;
use Livewire\Attributes\Authorize;
use App\Http\Traits\BPJS\ApotekTrait;

/**
 * Sisi BPJS modal Apotek Online RJ (pages/transaksi/rj/apotek-online-rj): daftarkan resep,
 * kirim obat, tarik daftar obat, hapus obat/resep di BPJS. Layar & isian tetap di komponen.
 *
 * Komponen pemakai WAJIB punya properti: $formApotek, $infoKunjungan, $langkahKirim,
 * $daftarObatBpjs, $pesanHasilBpjs, $hasilBpjsGagal, $isFormLocked — dan method abstrak di bawah.
 * Jebakan payload BPJS (huruf besar/kecil, JNSROBT, NORESEP 5 digit): skill apotek-online.
 */
trait ApotekOnlineKlaimRJTrait
{
    use ApotekTrait;

    /** Batas hari resep terhadap tanggal SEP menurut BPJS (checklist UAT butir 9.9). */
    private const BATAS_HARI_RESEP = 15;

    /** Simpan node apotekOnline ke JSON kunjungan (dipunyai komponen). */
    abstract private function simpanApotekOnlineKeJson(string $logAksi, bool $sudahDiBpjs = false): bool;

    /** Buang jumlah permintaan racikan yang grupnya sudah tak punya obat (dipunyai komponen). */
    abstract private function buangPermintaanRacikanTanpaObat(): void;

    /** Baca SEP + simpan resep → No. SJP apotek, langsung disimpan ke JSON. */
    private function daftarkanResepKeBpjs(): bool
    {
        $tglKunjungan = Carbon::parse($this->infoKunjungan['rjDate'] ?: now());

        $balasanSep = $this->apotek_sep($this->infoKunjungan['noSep'])->getData(true);
        if ((string) ($balasanSep['metadata']['code'] ?? '') !== '200') {
            return $this->laporkanGagalKirim('Baca SEP gagal — ' . $this->pesanBalasanBpjs($balasanSep));
        }
        $poliResep = (string) ($balasanSep['response']['poli'] ?? '');
        // SEP asal & kode dokter dari BALASAN BPJS — bentuk yang mereka akui sendiri.
        $sepAsal = (string) ($balasanSep['response']['noSep'] ?? '') ?: $this->infoKunjungan['noSep'];
        $kodeDokter = (string) ($balasanSep['response']['kodedokter'] ?? '');
        $this->langkahKirim[] = ['ok' => true, 'teks' => 'SEP terbaca. Poli resep: ' . ($poliResep ?: '(kosong)')];

        $selisihHari = self::selisihHariResepDariSep((string) ($balasanSep['response']['tglsep'] ?? ''), $tglKunjungan);
        if ($selisihHari !== null && $selisihHari > self::BATAS_HARI_RESEP) {
            return $this->laporkanGagalKirim('Resep melewati batas ' . self::BATAS_HARI_RESEP . ' hari dari tanggal SEP ('
                . ($balasanSep['response']['tglsep'] ?? '?') . ' → ' . $tglKunjungan->format('Y-m-d') . ", selisih {$selisihHari} hari).");
        }

        $balasanResep = $this->apotek_resep_insert([
            'TGLSJP' => $tglKunjungan->format('Y-m-d H:i:s'),
            'REFASALSJP' => $sepAsal,
            'POLIRSP' => $poliResep,
            'KDJNSOBAT' => $this->formApotek['kdJnsObat'],
            'NORESEP' => $this->formApotek['noResep'],
            'IDUSERSJP' => (string) (auth()->user()->myuser_code ?? 'SIMRS'),
            'TGLRSP' => $tglKunjungan->format('Y-m-d 00:00:00'),
            'TGLPELRSP' => now()->format('Y-m-d 00:00:00'),
            'KdDokter' => $kodeDokter,
            'iterasi' => $this->formApotek['iterasi'],
        ])->getData(true);
        if ((string) ($balasanResep['metadata']['code'] ?? '') !== '200') {
            return $this->laporkanGagalKirim('Simpan resep ditolak — ' . $this->pesanBalasanBpjs($balasanResep));
        }
        $noSjp = (string) ($balasanResep['response']['noApotik'] ?? '');
        if ($noSjp === '') {
            $this->formApotek['resResep'] = $balasanResep['response'] ?? null;
            $this->simpanApotekOnlineKeJson('Apotek Online — resep sukses tanpa No. SJP');
            return $this->laporkanGagalKirim('BPJS menjawab sukses tapi No. SJP tidak terbaca. Cek di web Apotek Online sebelum mengirim ulang.');
        }

        // No. SJP LANGSUNG disimpan — resep di BPJS sudah tercipta, tak boleh yatim.
        $this->formApotek['noSjp'] = $noSjp;
        $this->formApotek['status'] = 'sebagian';
        $this->langkahKirim[] = ['ok' => true, 'teks' => 'Resep terdaftar. No. SJP apotek: ' . $noSjp];
        return $this->simpanApotekOnlineKeJson('Apotek Online — resep terdaftar, SJP ' . $noSjp, true);
    }

    private function kirimObatKeBpjs(array $obat): array
    {
        $payloadObat = [
            'NOSJP' => $this->formApotek['noSjp'], 'NORESEP' => $this->formApotek['noResep'],
            'KDOBT' => $obat['kodeDpho'], 'NMOBAT' => $obat['nama'],
            'SIGNA1OBT' => (int) $obat['signa1'], 'SIGNA2OBT' => (int) $obat['signa2'],
            'JMLOBT' => (int) $obat['jml'], 'JHO' => (int) $obat['jho'],
            'CatKhsObt' => $obat['catatan'],
        ];
        if ($obat['jenis'] === 'racikan') {
            // JNSROBT = perekat racikan; PERMINTAAN milik GRUP, bukan per bahan.
            $payloadObat['JNSROBT'] = $obat['noRacikan'];
            $payloadObat['PERMINTAAN'] = max(1, (int) ($this->formApotek['permintaanRacikan'][$obat['noRacikan']] ?? 1));
            return $this->apotek_obat_racikan_insert($payloadObat)->getData(true);
        }
        return $this->apotek_obat_nonracikan_insert($payloadObat)->getData(true);
    }

    private function laporkanGagalKirim(string $pesan): bool
    {
        $this->langkahKirim[] = ['ok' => false, 'teks' => $pesan];
        $this->dispatch('toast', type: 'error', message: $pesan . ' Data sudah tersimpan, klik Kirim lagi setelah diperbaiki.', duration: 8000);
        return false;
    }

    private function pesanBalasanBpjs(array $balasan): string
    {
        $kodeBalasan = (string) ($balasan['metadata']['code'] ?? '');
        if ($kodeBalasan === '408') {
            return 'BPJS tidak bisa dihubungi (koneksi timeout).';
        }
        return '(' . ($kodeBalasan ?: '-') . ') ' . ($balasan['metadata']['message'] ?? 'tanpa keterangan');
    }

    /* ═══════════════════════════════════════
     | KOREKSI DI SISI BPJS
    ═══════════════════════════════════════ */
    /** Tarik daftar obat yang tersimpan di BPJS untuk SJP ini (pembanding). */
    public function tarikDaftarObatDiBpjs(): void
    {
        if ($this->formApotek['noSjp'] === '') {
            return;
        }
        $balasan = $this->apotek_pelayanan_daftar($this->formApotek['noSjp'])->getData(true);
        $this->catatHasilBpjs($balasan, 'Daftar obat di BPJS');
        $this->daftarObatBpjs = $this->hasilBpjsGagal ? [] : self::daftarBarisDariBalasan($balasan['response'] ?? []);
    }

    /** Hapus SATU obat yang sudah terkirim — di BPJS dulu, sukses baru dari daftar. */
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function hapusObatDiBpjs(string $node, int $indeks): void
    {
        $obat = $this->formApotek[$node][$indeks] ?? null;
        if ($this->isFormLocked || !$obat || !$obat['terkirim'] || $this->formApotek['noSjp'] === '') {
            return;
        }
        $balasan = $this->apotek_pelayanan_hapus([
            'nosepapotek' => $this->formApotek['noSjp'],
            'noresep' => $this->formApotek['noResep'],
            'kodeobat' => $obat['kodeDpho'],
            'tipeobat' => $obat['jenis'] === 'racikan' ? 'R' : 'N',
        ])->getData(true);

        if (!$this->catatHasilBpjs($balasan, 'Hapus obat ' . $obat['nama'])) {
            $this->dispatch('toast', type: 'error', message: $this->pesanHasilBpjs);
            return;
        }
        unset($this->formApotek[$node][$indeks]);
        $this->formApotek[$node] = array_values($this->formApotek[$node]);
        $this->buangPermintaanRacikanTanpaObat();
        $this->simpanApotekOnlineKeJson('Apotek Online — hapus obat ' . $obat['nama'] . ' di BPJS (SJP ' . $this->formApotek['noSjp'] . ')', true);
        $this->dispatch('toast', type: 'success', message: "{$obat['nama']} dihapus di BPJS.");
    }

    /** Hapus SELURUH resep di BPJS → kembali draf, bisa dikirim ulang. */
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function hapusResepDiBpjs(): void
    {
        $noSjp = $this->formApotek['noSjp'] ?? '';
        if ($this->isFormLocked || $noSjp === '') {
            return;
        }
        // Ejaan field HURUF KECIL — berbeda dari simpan resep (NORESEP/REFASALSJP).
        $balasan = $this->apotek_resep_hapus([
            'nosjp' => $noSjp,
            'refasalsjp' => (string) ($this->infoKunjungan['noSep'] ?? ''),
            'noresep' => $this->formApotek['noResep'],
        ])->getData(true);

        if (!$this->catatHasilBpjs($balasan, 'Hapus resep')) {
            $this->dispatch('toast', type: 'error', message: $this->pesanHasilBpjs);
            return;
        }
        $this->formApotek['noSjp'] = '';
        $this->formApotek['status'] = 'draft';
        foreach (['obat', 'obatRacikan'] as $node) {
            foreach ($this->formApotek[$node] as $indeks => $obat) {
                $this->formApotek[$node][$indeks]['terkirim'] = false;
            }
        }
        unset($this->formApotek['kirimAt'], $this->formApotek['kirimOleh'], $this->formApotek['jmlObatTerkirim']);
        $this->daftarObatBpjs = [];
        $this->simpanApotekOnlineKeJson("Apotek Online — hapus resep SJP {$noSjp} di BPJS", true);
        $this->dispatch('toast', type: 'success', message: "Resep SJP {$noSjp} dihapus di BPJS. Data kembali jadi draf.");
    }

    private function catatHasilBpjs(array $balasan, string $namaAksi): bool
    {
        $this->hasilBpjsGagal = (string) ($balasan['metadata']['code'] ?? '') !== '200';
        $this->pesanHasilBpjs = $namaAksi . ($this->hasilBpjsGagal ? ' ditolak — ' . $this->pesanBalasanBpjs($balasan) : ' berhasil.');
        return !$this->hasilBpjsGagal;
    }

    /** Ratakan balasan jadi daftar baris — bentuknya tak seragam antar endpoint. */
    private static function daftarBarisDariBalasan(mixed $isiResponse): array
    {
        if (!is_array($isiResponse) || $isiResponse === []) {
            return [];
        }
        if (array_is_list($isiResponse)) {
            return array_values(array_filter($isiResponse, 'is_array'));
        }
        foreach ($isiResponse as $isiBalasan) {
            if (is_array($isiBalasan) && array_is_list($isiBalasan) && $isiBalasan !== [] && is_array($isiBalasan[0])) {
                return $isiBalasan;
            }
        }
        return [$isiResponse];
    }

    /**
     * Selisih hari resep terhadap tanggal SEP; null bila tanggal SEP tak terbaca (biar BPJS menilai).
     * Dihitung dari timestamp mentah, bukan diffInDays(): tanda Carbon 3 terbalik (memory carbon3-diff-signed).
     */
    private static function selisihHariResepDariSep(string $tglSep, Carbon $tglResep): ?int
    {
        $tglSep = trim($tglSep);
        if ($tglSep === '') {
            return null;
        }
        try {
            $awalHariSep = Carbon::parse($tglSep)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
        return intdiv($tglResep->copy()->startOfDay()->getTimestamp() - $awalHariSep->getTimestamp(), 86400);
    }
}
