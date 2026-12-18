<?php

namespace App\Http\Traits\Txn\Rj;

use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Authorize;
use App\Http\Traits\BPJS\ApotekTrait;
use App\Support\Casemix\KronisRj;
use App\Support\OracleLob;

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

    /** NORESEP BPJS maksimal 5 digit → nomor urut bulanan 00001–99999. */
    private const NO_RESEP_TERBESAR = 99999;

    /** Simpan node apotekOnline ke JSON kunjungan (dipunyai komponen). */
    abstract private function simpanApotekOnlineKeJson(string $logAksi, bool $sudahDiBpjs = false): bool;

    /** Buang jumlah permintaan racikan yang grupnya sudah tak punya obat (dipunyai komponen). */
    abstract private function buangPermintaanRacikanTanpaObat(): void;

    /** Baca SEP + simpan resep → No. SJP apotek, langsung disimpan ke JSON. */
    private function daftarkanResepKeBpjs(): bool
    {
        $tglKunjungan = Carbon::parse($this->infoKunjungan['rjDate'] ?: now());
        // Tgl resep, poli & dokter resep = isian modal (bawaan dari kunjungan RJ, boleh diubah sebelum SJP terbit).
        $tglResep = Carbon::createFromFormat('d/m/Y', (string) $this->formApotek['tglResep'])->startOfDay();

        $noSepAsal = strtoupper(trim((string) $this->formApotek['noSepAsal']));
        $balasanSep = $this->apotek_sep($noSepAsal)->getData(true);
        if ((string) ($balasanSep['metadata']['code'] ?? '') !== '200') {
            return $this->laporkanGagalKirim('Baca SEP gagal — ' . $this->pesanBalasanBpjs($balasanSep));
        }
        // SEP asal dari BALASAN BPJS — bentuk yang mereka akui sendiri.
        $sepAsal = (string) ($balasanSep['response']['noSep'] ?? '') ?: $noSepAsal;
        // POLIRSP wajib KODE poli referensi Apotek Online: balasan SEP memuat NAMA poli ("INSTALASI GAWAT DARURAT")
        // → ditolak "Poli tidak sesuai". KdDokter: kodedokter balasan SEP bisa KOSONG (SEP IGD).
        // Keduanya = pilihan di modal (kd_poli_bpjs / kd_dr_bpjs master); boleh beda dari SEP (terbukti diterima 2026-12-18).
        $poliResep = trim((string) ($this->formApotek['kdPoliBpjs'] ?? ''));
        $kodeDokter = trim((string) ($this->formApotek['kdDokterBpjs'] ?? ''));
        if ($poliResep === '' || $kodeDokter === '') {
            return $this->laporkanGagalKirim('Kode BPJS ' . ($poliResep === '' ? 'poli' : 'dokter') . ' resep belum diisi di master'
                . ($poliResep === '' ? ' Poli (kd_poli_bpjs).' : ' Dokter (kd_dr_bpjs).'));
        }
        $this->langkahKirim[] = ['ok' => true, 'teks' => "SEP terbaca. Poli resep: {$poliResep} · Dokter: {$kodeDokter}"];

        $selisihHari = self::selisihHariResepDariSep((string) ($balasanSep['response']['tglsep'] ?? ''), $tglResep);
        if ($selisihHari !== null && $selisihHari > self::BATAS_HARI_RESEP) {
            return $this->laporkanGagalKirim('Resep melewati batas ' . self::BATAS_HARI_RESEP . ' hari dari tanggal SEP ('
                . ($balasanSep['response']['tglsep'] ?? '?') . ' → ' . $tglResep->format('Y-m-d') . ", selisih {$selisihHari} hari).");
        }

        // Coba ulang SEKALI bila BPJS menolak karena No. Resep sudah terpakai (UAT 9.8): nomor itu
        // dicatat terpakai, ambil nomor berikutnya. Tolakan lain langsung dilaporkan.
        for ($percobaan = 1; $percobaan <= 2; $percobaan++) {
            if (!$this->siapkanNoResepBulanan($tglKunjungan)) {
                return false;
            }
            $balasanResep = $this->apotek_resep_insert([
                // TGLSJP = saat SJP apotek dibuat = HARI INI (BPJS: "TGLSJP harus sesuai dengan Tanggal hari ini",
                // terbukti di server uji 2026-12-18). Tanggal kunjungan tetap jadi TGLRSP (tanggal resep).
                'TGLSJP' => now()->format('Y-m-d H:i:s'),
                'REFASALSJP' => $sepAsal,
                'POLIRSP' => $poliResep,
                'KDJNSOBAT' => $this->formApotek['kdJnsObat'],
                'NORESEP' => $this->formApotek['noResep'],
                'IDUSERSJP' => (string) (auth()->user()->myuser_code ?? 'SIMRS'),
                'TGLRSP' => $tglResep->format('Y-m-d 00:00:00'),
                'TGLPELRSP' => now()->format('Y-m-d 00:00:00'),
                'KdDokter' => $kodeDokter,
                'iterasi' => $this->formApotek['iterasi'],
            ])->getData(true);
            if ((string) ($balasanResep['metadata']['code'] ?? '') === '200') {
                break;
            }
            if ($percobaan === 1 && self::tolakanNoResepTerpakai($balasanResep)) {
                $this->langkahKirim[] = ['ok' => false, 'teks' => "No. Resep {$this->formApotek['noResep']} sudah terpakai di BPJS — ambil nomor berikutnya."];
                $this->lepasNoResep();
                continue;
            }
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
        $this->formApotek['refAsalSjp'] = $sepAsal; // dipakai lagi saat hapus resep
        $this->formApotek['status'] = 'sebagian';
        // Pesan BPJS ikut tampil — memuat info iterasi ("… sudah dilakukan iterasi sebanyak N"), bukti UAT.
        $pesanBpjs = trim((string) ($balasanResep['metadata']['message'] ?? ''));
        $this->langkahKirim[] = ['ok' => true, 'teks' => 'Resep terdaftar. No. SJP apotek: ' . $noSjp
            . ($pesanBpjs !== '' ? " (BPJS: {$pesanBpjs})" : '')];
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
            // Format BPJS "R.01" (katalog). "R1" apa adanya ditolak server BPJS: "(400) Index and length must refer
            // to a location within the string" — mereka memotong teks ini (terbukti di server uji 2026-12-18).
            $payloadObat['JNSROBT'] = self::kodeGrupRacikanBpjs($obat['noRacikan']);
            $payloadObat['PERMINTAAN'] = max(1, (int) ($this->formApotek['permintaanRacikan'][$obat['noRacikan']] ?? 1));
            return $this->apotek_obat_racikan_insert($payloadObat)->getData(true);
        }
        return $this->apotek_obat_nonracikan_insert($payloadObat)->getData(true);
    }

    /** "R1" (penanda racikan di layar) → "R.01" (format JNSROBT/tipeobat BPJS). */
    private static function kodeGrupRacikanBpjs(string $noRacikan): string
    {
        return sprintf('R.%02d', (int) substr($noRacikan, 1));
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

        if ($this->hasilBpjsGagal) {
            $this->dispatch('toast', type: 'error', message: 'Cek di BPJS gagal — ' . $this->pesanBalasanBpjs($balasan), duration: 8000);
            return;
        }
        $jumlahObatBpjs = count($this->daftarObatBpjs);
        $jumlahObatBpjs > 0
            ? $this->dispatch('toast', type: 'success', message: "{$jumlahObatBpjs} obat tercatat di BPJS untuk SJP {$this->formApotek['noSjp']}.")
            : $this->dispatch('toast', type: 'warning', message: "Belum ada obat tercatat di BPJS untuk SJP {$this->formApotek['noSjp']}.");
    }

    /** Hari ke belakang yang ditarik tombol Riwayat Obat Peserta (cukup untuk 2–3 bulan iter). */
    private const HARI_RIWAYAT_OBAT = 90;

    /**
     * Riwayat obat peserta di BPJS (riwayatobat) — untuk memeriksa obat yang masih dalam masa pakai
     * SEBELUM kirim (BPJS menolak obat sama: "Obat Beirisan dengan pemakaian obat"). Hanya membaca.
     */
    public function tarikRiwayatObatPeserta(): void
    {
        $noKartuBpjs = $this->infoKunjungan['noKartuBpjs'] ?? '';
        if (!preg_match('/^\d{13}$/', $noKartuBpjs)) {
            $this->dispatch('toast', type: 'error', message: 'No. kartu BPJS pasien belum benar di Master Pasien (harus 13 digit).');
            return;
        }
        $tglAkhir = now();
        $tglAwal = now()->subDays(self::HARI_RIWAYAT_OBAT);
        $balasan = $this->apotek_pelayanan_riwayat($tglAwal->format('Y-m-d'), $tglAkhir->format('Y-m-d'), $noKartuBpjs)->getData(true);

        if ((string) ($balasan['metadata']['code'] ?? '') !== '200') {
            $this->riwayatObatPeserta = [];
            $this->dispatch('toast', type: 'error', message: 'Riwayat obat peserta gagal — ' . $this->pesanBalasanBpjs($balasan), duration: 8000);
            return;
        }
        // Bentuk balasan: {"list": {"nokartu", "namapeserta", "tgllhr", "history": [ {nosjp, tglpelayanan, noresep, kodeobat, namaobat, jmlobat} ]}}
        $history = $balasan['response']['list']['history'] ?? [];
        $rows = is_array($history) ? array_values(array_filter($history, 'is_array')) : [];
        usort($rows, fn($rowKiri, $rowKanan) => strcmp((string) ($rowKanan['tglpelayanan'] ?? ''), (string) ($rowKiri['tglpelayanan'] ?? '')));
        $this->riwayatObatPeserta = ['periode' => $tglAwal->format('d/m/Y') . ' – ' . $tglAkhir->format('d/m/Y'), 'rows' => $rows];

        $rows === []
            ? $this->dispatch('toast', type: 'warning', message: 'Tidak ada riwayat obat peserta di BPJS ' . self::HARI_RIWAYAT_OBAT . ' hari terakhir.')
            : $this->dispatch('toast', type: 'success', message: count($rows) . ' obat dalam riwayat peserta (' . self::HARI_RIWAYAT_OBAT . ' hari terakhir).');
    }

    /** Hapus SATU obat yang sudah terkirim — di BPJS dulu, sukses baru dari daftar. */
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function hapusObatDiBpjs(string $node, int $indeks): void
    {
        $obat = $this->formApotek[$node][$indeks] ?? null;
        if ($this->isFormLocked || !$obat || !$obat['terkirim'] || $this->formApotek['noSjp'] === '') {
            return;
        }
        $this->daftarObatBpjs = []; // hasil Cek sebelumnya basi begitu ada yang dihapus
        $balasan = $this->apotek_pelayanan_hapus([
            'nosepapotek' => $this->formApotek['noSjp'],
            'noresep' => $this->formApotek['noResep'],
            'kodeobat' => $obat['kodeDpho'],
            // tipeobat racikan = kode grup "R.01" (BPJS menyimpan TIPEOBAT = JNSROBT); "R" dibalas
            // "(404) Data tidak ditemukan" — terbukti di server uji 2026-12-18.
            'tipeobat' => $obat['jenis'] === 'racikan' ? self::kodeGrupRacikanBpjs($obat['noRacikan']) : 'N',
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
        $this->daftarObatBpjs = [];
        $this->langkahKirim = []; // jejak Kirim milik resep yang dihapus — tak relevan lagi
        // Ejaan field HURUF KECIL — berbeda dari simpan resep (NORESEP/REFASALSJP).
        $balasan = $this->apotek_resep_hapus([
            'nosjp' => $noSjp,
            'refasalsjp' => (string) (($this->formApotek['refAsalSjp'] ?? '') ?: $this->formApotek['noSepAsal']),
            'noresep' => $this->formApotek['noResep'],
        ])->getData(true);

        if (!$this->catatHasilBpjs($balasan, 'Hapus resep')) {
            $this->dispatch('toast', type: 'error', message: $this->pesanHasilBpjs);
            return;
        }
        $this->formApotek['noSjp'] = '';
        $this->formApotek['status'] = 'draft';
        // Nomor resep yang sudah pernah dipakai di BPJS tidak dipakai ulang → kiriman berikutnya dapat nomor baru.
        $this->lepasNoResep();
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
        // Daftar Pelayanan Obat (obat/daftar): {"detailsep": {..., "listobat": [ {..} ] }} — katalog BPJS
        // mencontohkan listobat sebagai SATU objek bila obatnya satu, jadi keduanya diterima.
        // Bila obatnya sudah KOSONG, BPJS membalas TANPA pembungkus detailsep: {"noSepApotek":..,"listobat":[]}
        // (terbukti di server uji 2026-12-18) — dua bentuk itu sama-sama dibaca daftar obatnya saja.
        $listObat = $isiResponse['detailsep']['listobat'] ?? (array_key_exists('listobat', $isiResponse) ? ($isiResponse['listobat'] ?? []) : null);
        if (is_array($listObat)) {
            return array_is_list($listObat) ? array_values(array_filter($listObat, 'is_array')) : [$listObat];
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

    /* ═══════════════════════════════════════
     | NO. RESEP — nomor urut per bulan (00001, 00002, …), mulai lagi tiap bulan
    ═══════════════════════════════════════ */
    /**
     * Isi formApotek.noResep dengan nomor berikutnya di bulan tanggal resep, lalu SIMPAN ke JSON — di bawah
     * kunci per bulan supaya dua petugas yang menekan Kirim bersamaan tidak mendapat nomor sama.
     * Sudah punya nomor (Kirim diulang) → dipakai lagi. Tanpa tabel penghitung: nomor terbesar dicari dari
     * node apotekOnline kunjungan kronis bulan itu (noResepTerbesarBulan).
     */
    private function siapkanNoResepBulanan(Carbon $tglResep): bool
    {
        if (($this->formApotek['noResep'] ?? '') !== '') {
            return true;
        }
        $bulan = $tglResep->format('Ym');
        $kunci = Cache::lock('apotek-online-noresep-' . $bulan, 20);
        try {
            $kunci->block(10);
        } catch (LockTimeoutException $e) {
            return $this->laporkanGagalKirim('Nomor resep sedang diambil petugas lain. Tunggu sebentar lalu klik Kirim lagi.');
        }

        try {
            $nomorBerikutnya = max([
                self::noResepTerbesarBulan($tglResep),
                ...array_map('intval', $this->formApotek['noResepTerpakai'] ?? []),
            ]) + 1;
            if ($nomorBerikutnya > self::NO_RESEP_TERBESAR) {
                return $this->laporkanGagalKirim('No. Resep bulan ' . $tglResep->format('m/Y') . ' sudah habis (maksimal 99999).');
            }
            $this->formApotek['noResep'] = str_pad((string) $nomorBerikutnya, 5, '0', STR_PAD_LEFT);
            $this->formApotek['noResepBulan'] = $bulan;
            $this->langkahKirim[] = ['ok' => true, 'teks' => "No. Resep {$this->formApotek['noResep']} (urutan bulan " . $tglResep->format('m/Y') . ')'];
            // Disimpan SEBELUM kunci dilepas — pengambil berikutnya sudah melihat nomor ini.
            return $this->simpanApotekOnlineKeJson('');
        } finally {
            $kunci->release();
        }
    }

    /** Nomor sekarang dipindah ke daftar terpakai (setelah hapus resep / tolakan nomor terpakai). */
    private function lepasNoResep(): void
    {
        $noResep = (string) ($this->formApotek['noResep'] ?? '');
        if ($noResep !== '' && ($this->formApotek['noResepBulan'] ?? '') !== '') {
            $this->formApotek['noResepTerpakai'][] = $noResep;
        }
        $this->formApotek['noResep'] = '';
    }

    /**
     * Nomor resep terbesar yang sudah diambil di bulan itu, dari node apotekOnline kunjungan KRONIS RJ
     * (satu-satunya pintu masuk Apotek Online). Hanya node bertanda noResepBulan = bulan itu yang dihitung —
     * nomor skema lama (5 digit No. RJ) diabaikan. CLOB dibaca lewat OracleLob (aman ORA-01555/22924).
     */
    private static function noResepTerbesarBulan(Carbon $tglResep): int
    {
        $bulan = $tglResep->format('Ym');
        $rjNoBulanIni = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->whereRaw(KronisRj::syaratSemua())
            ->whereRaw("h.rj_date >= to_date(?, 'yyyymmdd') AND h.rj_date < add_months(to_date(?, 'yyyymmdd'), 1)", [$bulan . '01', $bulan . '01'])
            ->pluck('h.rj_no')
            ->all();
        if (!$rjNoBulanIni) {
            return 0;
        }

        $penanda = OracleLob::penandaMany('rstxn_rjhdrs', 'rj_no', $rjNoBulanIni, [
            'no_resep_bulanan' => "CASE WHEN DBMS_LOB.INSTR(datadaftarpolirj_json, '\"noResepBulan\":\"{$bulan}\"') > 0 THEN 1 ELSE 0 END",
        ]);
        $rjNoBernomor = array_keys(array_filter($penanda, fn($nilai) => ($nilai['no_resep_bulanan'] ?? 0) === 1));
        if (!$rjNoBernomor) {
            return 0;
        }

        $terbesar = 0;
        foreach (OracleLob::readMany('rstxn_rjhdrs', 'rj_no', $rjNoBernomor, 'datadaftarpolirj_json') as $json) {
            $node = json_decode($json, true)['apotekOnline'] ?? [];
            if (($node['noResepBulan'] ?? '') !== $bulan) {
                continue;
            }
            foreach (array_merge([$node['noResep'] ?? ''], $node['noResepTerpakai'] ?? []) as $noResep) {
                $terbesar = max($terbesar, (int) $noResep);
            }
        }
        return $terbesar;
    }

    /** Tolakan BPJS karena No. Resep sudah dipakai — dari pesannya (kode tak dibedakan BPJS). */
    private static function tolakanNoResepTerpakai(array $balasan): bool
    {
        $pesan = strtolower((string) ($balasan['metadata']['message'] ?? ''));
        return str_contains($pesan, 'resep') && preg_match('/sudah|terpakai|digunakan|duplikat|exist/', $pesan) === 1;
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
