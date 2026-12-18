<?php
// resources/views/pages/transaksi/rj/apotek-online-rj/apotek-online-rj-actions.blade.php
// ╔══════════════════════════════════════════════════════════════════════╗
// ║  APOTEK ONLINE RJ — klaim obat PRB/kronis/kemo ke BPJS (apotek-rest)  ║
// ╚══════════════════════════════════════════════════════════════════════╝
// Dibuka dari Casemix → Obat Kronis Rawat Jalan (tombol "Apotek Online" per kunjungan).
//
// POLA SEP/PRB:
//   buka  = kerangka formApotek di MEMORI saja (draft tersimpan dimuat; belum ada → daftar obat KOSONG).
//           Obat kronis rjobats hanya tampil sebagai rujukan di kolom kiri, diisi manual oleh apoteker.
//           Tidak menulis DB, tidak memanggil BPJS.
//   entri = cari obat DPHO (API referensi BPJS) → Jml → Signa dd Signa → JHO → Catatan → Enter.
//   Kirim = (1) simpan node `apotekOnline` ke JSON → (2) bila belum punya No. SJP: baca SEP + simpan
//           resep → No. SJP LANGSUNG disimpan (tak boleh yatim) → (3) kirim obat yang BELUM terkirim
//           satu per satu, tiap sukses ditandai & disimpan. Gagal di tengah → klik Kirim lagi: resep
//           tidak dibuat ulang, hanya obat yang belum terkirim yang dikirim.
//
// Node JSON datadaftarpolirj_json.apotekOnline (kompatibel dgn versi lama): status draft|sebagian|terkirim,
// noSjp, kdJnsObat, iterasi, noResep (urut bulanan, diambil saat Kirim), noResepBulan (yyyymm),
// noResepTerpakai[] (nomor yang pernah dipakai di BPJS lalu dihapus), obat[], obatRacikan[], permintaanRacikan{R1:n}, ubahAt/Oleh,
// kirimAt/Oleh, jmlObatTerkirim. Baris obat: jenis, noRacikan, productId, nama, kodeDpho, signa1, signa2,
// jml, jho, catatan, terkirim(bool). Jebakan payload BPJS: skill apotek-online.

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Authorize;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Rj\ApotekOnlineKlaimRJTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Support\EresepJson;
use App\Support\RacikanEresep;

new class extends Component {
    use EmrRJTrait, ApotekOnlineKlaimRJTrait, WithRenderVersioningTrait;

    #[Locked]
    public ?string $rjNo = null;

    /** Ringkas kunjungan/SEP (selalu segar dari DB). */
    public array $infoKunjungan = [];

    /** E-resep dokter apa adanya — hanya dipakai menebak signa di daftar rujukan. */
    public array $eresepLembar = [];

    /** Obat kronis kunjungan (rstxn_rjobats) — RUJUKAN di kolom kiri; apoteker mengentri kiriman manual. */
    public array $obatRujukan = [];

    /** Isi node apotekOnline yang sedang disusun (memori sampai Kirim). */
    public array $formApotek = [];

    /** Kunjungan batal (F): hanya lihat. */
    public bool $isFormLocked = false;

    /** Tab entri obat, meniru E-Resep: NonRacikan | Racikan. */
    public string $tabObat = 'NonRacikan';

    /** Baris isian obat yang sedang diisi (setelah obat DPHO dipilih). */
    public array $formEntriObat = [];

    /** Jejak langkah Kirim terakhir & hasil cek di BPJS. */
    public array $langkahKirim = [];
    public array $daftarObatBpjs = [];

    /** Riwayat obat peserta dari BPJS (Referensi → Riwayat Peserta, di dalam modal): ['periode' => …, 'rows' => […]]; kosong = belum ditarik. */
    public array $riwayatObatPeserta = [];
    public string $pesanHasilBpjs = '';
    public bool $hasilBpjsGagal = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-apotek-online'];

    public const JENIS_OBAT = ['1' => 'PRB', '2' => 'Kronis belum stabil', '3' => 'Kemoterapi'];

    public function mount(): void
    {
        $this->registerAreas(['modal-apotek-online']);
        $this->formEntriObat = $this->formEntriObatKosong();
    }

    /* ═══════════════════════════════════════
     | BUKA / TUTUP
    ═══════════════════════════════════════ */
    #[On('apotek-online-rj.daftarkan')]
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function open(string $rjNo): void
    {
        $this->kosongkanModal();

        $dataDaftarRj = $this->findDataRJ($rjNo);
        if (empty($dataDaftarRj)) {
            $this->dispatch('toast', type: 'error', message: 'Data Rawat Jalan tidak ditemukan.');
            return;
        }

        $this->rjNo = $rjNo;
        $this->muatInfoKunjungan();
        $this->eresepLembar = EresepJson::lembar($dataDaftarRj);
        $this->obatRujukan = $this->muatObatRujukan();

        $draftTersimpan = is_array($dataDaftarRj['apotekOnline'] ?? null) ? $dataDaftarRj['apotekOnline'] : [];
        $this->formApotek = (!empty($draftTersimpan['obat']) || !empty($draftTersimpan['obatRacikan']) || !empty($draftTersimpan['noSjp']))
            ? $this->lengkapiDraftTersimpan($draftTersimpan)
            : $this->formApotekKosong();

        $this->formEntriObat['noRacikan'] = $this->daftarNoRacikan()[0] ?? 'R1';

        $this->incrementVersion('modal-apotek-online');
        $this->dispatch('open-modal', name: 'apotek-online-rj-actions');
    }

    public function closeModal(): void
    {
        $this->kosongkanModal();
        $this->dispatch('close-modal', name: 'apotek-online-rj-actions');
    }

    private function kosongkanModal(): void
    {
        $this->reset(['rjNo', 'infoKunjungan', 'eresepLembar', 'obatRujukan', 'formApotek', 'isFormLocked', 'tabObat', 'langkahKirim',
            'daftarObatBpjs', 'pesanHasilBpjs', 'hasilBpjsGagal', 'riwayatObatPeserta']);
        $this->formEntriObat = $this->formEntriObatKosong();
        $this->resetValidation();
        $this->resetVersion();
    }

    private function muatInfoKunjungan(): void
    {
        $kunjungan = DB::table('rstxn_rjhdrs as h')
            ->join('rsmst_pasiens as p', 'h.reg_no', '=', 'p.reg_no')
            ->leftJoin('rsmst_doctors as d', 'h.dr_id', '=', 'd.dr_id')
            ->leftJoin('rsmst_polis as po', 'h.poli_id', '=', 'po.poli_id')
            ->leftJoin('rsmst_klaimtypes as k', 'k.klaim_id', '=', 'h.klaim_id')
            ->where('h.rj_no', $this->rjNo)
            ->select('h.vno_sep', 'h.rj_status', 'h.dr_id', 'h.poli_id', 'p.nokartu_bpjs', 'h.status_kronis', 'h.status_iter', 'd.dr_name', 'd.kd_dr_bpjs', 'po.poli_desc', 'po.kd_poli_bpjs',
                'k.klaim_status', DB::raw("to_char(h.rj_date,'yyyy-mm-dd hh24:mi:ss') as rj_date"),
                DB::raw("to_char(h.rj_date,'dd/mm/yyyy hh24:mi:ss') as rj_date_tampil"))
            ->first();

        $this->isFormLocked = ($kunjungan->rj_status ?? '') === 'F';
        $this->infoKunjungan = [
            // vno_sep kolom TEKS BEBAS (…/ITER, LAB, BATAL) — ditampilkan apa adanya di isian No. SEP Asal;
            // user sendiri yang membuang tambahannya (formApotek.noSepAsal).
            'noSepAsli' => trim((string) ($kunjungan->vno_sep ?? '')),
            'noKartuBpjs' => trim((string) ($kunjungan->nokartu_bpjs ?? '')),
            'drId' => (string) ($kunjungan->dr_id ?? ''),
            'drName' => $kunjungan->dr_name ?? '-',
            'poliId' => (string) ($kunjungan->poli_id ?? ''),
            'poliDesc' => $kunjungan->poli_desc ?? '-',
            // KdDokter & POLIRSP resep Apotek Online = KODE BPJS dokter & poli kunjungan: balasan baca SEP apotek
            // memuat poli berupa NAMA dan kodedokter bisa kosong (terbukti di server uji 2026-12-18).
            'kdDokterBpjs' => trim((string) ($kunjungan->kd_dr_bpjs ?? '')),
            'kdPoliBpjs' => trim((string) ($kunjungan->kd_poli_bpjs ?? '')),
            'rjDate' => $kunjungan->rj_date ?? '',              // format kirim BPJS (yyyy-mm-dd …)
            'rjDateTampil' => $kunjungan->rj_date_tampil ?? '', // format layar dd/mm/yyyy hh24:mi:ss
            // Model kronis LAMA = klaim KRONIS (seluruh obat kronis); BARU = split BPJS/kronis di apotek.
            'modelLama' => ($kunjungan->klaim_status ?? '') === 'KRONIS',
            'statusKronisHdr' => $kunjungan->status_kronis ?? 'N',
            'statusIterHdr' => $kunjungan->status_iter ?? 'N',
        ];
    }

    private function formEntriObatKosong(): array
    {
        // noRacikan = racikan yang SEDANG DIISI (dipilih lewat tombol, bukan diketik);
        // permintaan hanya ditanya saat racikan itu baru (belum punya bahan).
        return ['kodeDpho' => '', 'nama' => '', 'noRacikan' => 'R1', 'permintaan' => '', 'jml' => '', 'signa1' => '1', 'signa2' => '1', 'jho' => '', 'catatan' => ''];
    }

    /** Node lama → bentuk lengkap; klaim lama tanpa penanda per baris dianggap terkirim bila status terkirim. */
    private function lengkapiDraftTersimpan(array $node): array
    {
        $semuaTerkirim = ($node['status'] ?? '') === 'terkirim';
        $lengkapiDaftarObat = function (array $daftarObat, string $jenis) use ($semuaTerkirim) {
            return array_values(array_map(fn($obat) => [
                'jenis' => $jenis,
                'noRacikan' => (string) ($obat['noRacikan'] ?? ''),
                'productId' => (string) ($obat['productId'] ?? ''),
                'nama' => (string) ($obat['nama'] ?? '-'),
                'kodeDpho' => trim((string) ($obat['kodeDpho'] ?? '')),
                'signa1' => (string) ($obat['signa1'] ?? '1'),
                'signa2' => (string) ($obat['signa2'] ?? '1'),
                'jml' => (string) ($obat['jml'] ?? ''),
                'jho' => (string) ($obat['jho'] ?? ''),
                'catatan' => (string) ($obat['catatan'] ?? ''),
                'terkirim' => (bool) ($obat['terkirim'] ?? $semuaTerkirim),
            ], array_filter($daftarObat, 'is_array')));
        };

        return array_merge($node, [
            'status' => (string) ($node['status'] ?? 'draft'),
            'noSjp' => (string) ($node['noSjp'] ?? ''),
            'kdJnsObat' => (string) ($node['kdJnsObat'] ?? '2'),
            'iterasi' => (string) ($node['iterasi'] ?? '0'),
            // No. Resep diambil saat Kirim (nomor urut bulanan); klaim lama tetap menampilkan nomor yang dikirim.
            // Draf skema lama (5 digit No. RJ, belum pernah punya SJP) → nomornya dibuang, dapat nomor urut saat Kirim.
            'noResep' => (($node['noSjp'] ?? '') === '' && ($node['noResepBulan'] ?? '') === '') ? '' : (string) ($node['noResep'] ?? ''),
            'noResepBulan' => (string) ($node['noResepBulan'] ?? ''),
            'noSepAsal' => (string) ($node['noSepAsal'] ?? '') ?: $this->infoKunjungan['noSepAsli'],
            ...$this->dokterPoliTglResep($node),
            'noResepTerpakai' => array_values(array_filter((array) ($node['noResepTerpakai'] ?? []), 'is_string')),
            'obat' => $lengkapiDaftarObat($node['obat'] ?? [], 'nonRacikan'),
            'obatRacikan' => $lengkapiDaftarObat($node['obatRacikan'] ?? [], 'racikan'),
            'permintaanRacikan' => array_filter((array) ($node['permintaanRacikan'] ?? []), 'is_numeric'),
        ]);
    }

    /**
     * Daftar RUJUKAN obat kronis kunjungan (porsi kronis saja — qty_bpjs sudah lewat INA-CBG,
     * mengklaimnya lagi = klaim ganda). Model LAMA (klaim KRONIS): seluruh obat kunjungan = kronis.
     * TIDAK dimasukkan ke kiriman: apoteker mengentri sendiri (kode DPHO dipilih manual).
     */
    private function muatObatRujukan(): array
    {
        $queryObatKronis = DB::table('rstxn_rjobats as o')
            ->join('immst_products as p', 'o.product_id', '=', 'p.product_id')
            ->where('o.rj_no', $this->rjNo)
            ->orderBy('o.rjobat_dtl')
            ->select('o.product_id', 'p.product_name', 'o.qty', 'o.qty_kronis', 'o.rj_carapakai', 'o.catatan_khusus');

        if ($this->infoKunjungan['modelLama']) {
            $queryObatKronis->where('o.qty', '>', 0);
        } else {
            $queryObatKronis->where('o.status_kronis', 'Y')->where('o.qty_kronis', '>', 0);
        }
        if (RacikanEresep::strukturSiap('rstxn_rjobatracikans', 'admin_rjobat_dtl')) {
            $queryObatKronis->whereNotExists(fn($subQuery) => $subQuery->selectRaw('1')->from('rstxn_rjobatracikans as r')
                ->whereColumn('r.rj_no', 'o.rj_no')->whereColumn('r.admin_rjobat_dtl', 'o.rjobat_dtl'));
        }

        // Signa dari e-resep dokter, dipetakan per productId (signaX = Signa1, signaHari = Signa2).
        $signaEresep = [];
        foreach ($this->eresepLembar as $lembar) {
            foreach ($lembar['nonRacikan'] as $obatEresep) {
                $productId = trim((string) ($obatEresep['productId'] ?? ''));
                if ($productId !== '') {
                    $signaEresep[$productId] = [(int) ($obatEresep['signaX'] ?? 0), (int) ($obatEresep['signaHari'] ?? 0)];
                }
            }
        }

        $obat = [];
        foreach ($queryObatKronis->get() as $obatKronis) {
            [$signa1, $signa2] = $signaEresep[(string) $obatKronis->product_id] ?? [0, 0];
            $signa1 = $signa1 > 0 ? $signa1 : 1;
            $signa2 = $signa2 > 0 ? $signa2 : 1;
            $jml = (int) ($this->infoKunjungan['modelLama'] ? $obatKronis->qty : $obatKronis->qty_kronis);

            $obat[] = [
                'nama' => (string) ($obatKronis->product_name ?? '-'),
                'signa1' => (string) $signa1, 'signa2' => (string) $signa2,
                'jml' => (string) $jml,
                // JHO = jumlah HARI obat, bukan jumlah butir.
                'jho' => (string) max(1, (int) ceil($jml / ($signa1 * $signa2))),
                'catatan' => trim((string) ($obatKronis->catatan_khusus ?: $obatKronis->rj_carapakai)),
            ];
        }

        return $obat;
    }

    /**
     * Dokter, poli & tgl resep yang dikirim ke BPJS (KdDokter, POLIRSP, TGLRSP): isian modal, bawaan dari
     * kunjungan RJ; node tersimpan menang. Node lama (sebelum 2026-12-18) tak punya key ini → bawaan kunjungan.
     */
    private function dokterPoliTglResep(array $node): array
    {
        $tglKunjungan = substr((string) ($this->infoKunjungan['rjDateTampil'] ?? ''), 0, 10);
        return [
            'drId' => (string) ($node['drId'] ?? $this->infoKunjungan['drId']),
            'drName' => (string) ($node['drName'] ?? $this->infoKunjungan['drName']),
            'kdDokterBpjs' => (string) ($node['kdDokterBpjs'] ?? $this->infoKunjungan['kdDokterBpjs']),
            'poliId' => (string) ($node['poliId'] ?? $this->infoKunjungan['poliId']),
            'poliDesc' => (string) ($node['poliDesc'] ?? $this->infoKunjungan['poliDesc']),
            'kdPoliBpjs' => (string) ($node['kdPoliBpjs'] ?? $this->infoKunjungan['kdPoliBpjs']),
            'tglResep' => (string) ($node['tglResep'] ?? '') ?: ($tglKunjungan ?: now()->format('d/m/Y')),
        ];
    }

    #[On('lov.selected.apotekOnlineDokter')]
    public function pilihDokterResep(string $target, ?array $payload = null): void
    {
        if ($this->isFormLocked || ($this->formApotek['noSjp'] ?? '') !== '' || !$payload) {
            return;
        }
        $this->formApotek['drId'] = (string) ($payload['dr_id'] ?? '');
        $this->formApotek['drName'] = (string) ($payload['dr_name'] ?? '');
        $this->formApotek['kdDokterBpjs'] = trim((string) ($payload['kd_dr_bpjs'] ?? ''));

        // Poli ikut dokter, seperti DPJP di form SEP (rjFormDokterVclaim) — payload lov-dokter sudah membawa poli.
        // Masih bisa diganti lewat LOV Poli (dokter praktik di lebih dari satu poli). wire:key LOV poli memuat
        // poliId, jadi LOV ikut tampil poli baru.
        if (trim((string) ($payload['poli_id'] ?? '')) !== '') {
            $this->formApotek['poliId'] = (string) $payload['poli_id'];
            $this->formApotek['poliDesc'] = (string) ($payload['poli_desc'] ?? '');
            $this->formApotek['kdPoliBpjs'] = trim((string) ($payload['kd_poli_bpjs'] ?? ''));
        }
    }

    #[On('lov.selected.apotekOnlinePoli')]
    public function pilihPoliResep(string $target, ?array $payload = null): void
    {
        if ($this->isFormLocked || ($this->formApotek['noSjp'] ?? '') !== '' || !$payload) {
            return;
        }
        $this->formApotek['poliId'] = (string) ($payload['poli_id'] ?? '');
        $this->formApotek['poliDesc'] = (string) ($payload['poli_desc'] ?? '');
        $this->formApotek['kdPoliBpjs'] = trim((string) ($payload['kd_poli_bpjs'] ?? ''));
    }

    /** Kembalikan dokter, poli & tgl resep ke data kunjungan. */
    public function dokterPoliTglDariKunjungan(): void
    {
        if ($this->isFormLocked || ($this->formApotek['noSjp'] ?? '') !== '') {
            return;
        }
        $this->formApotek = array_merge($this->formApotek, $this->dokterPoliTglResep([]));
        $this->incrementVersion('modal-apotek-online');
    }

    /** Kerangka kiriman baru: daftar obat KOSONG — diisi apoteker lewat entri DPHO. */
    private function formApotekKosong(): array
    {
        return [
            'status' => 'draft',
            'noSjp' => '',
            'kdJnsObat' => ($this->infoKunjungan['modelLama'] || $this->infoKunjungan['statusKronisHdr'] === 'Y') ? '2' : '1',
            'iterasi' => $this->infoKunjungan['statusIterHdr'] === 'Y' ? '1' : '0',
            'noResep' => '',
            'noResepBulan' => '',
            'noSepAsal' => $this->infoKunjungan['noSepAsli'],
            ...$this->dokterPoliTglResep([]),
            'noResepTerpakai' => [],
            'obat' => [],
            'obatRacikan' => [],
            'permintaanRacikan' => [],
        ];
    }

    /* ═══════════════════════════════════════
     | ENTRI OBAT (pola E-Resep: pilih → Jml → Signa dd Signa → JHO → Catatan → Enter)
    ═══════════════════════════════════════ */
    #[On('lov.selected.apotekOnlineEntri')]
    public function pilihObatDpho(string $target, array $payload): void
    {
        $kodeDpho = trim((string) ($payload['kode'] ?? ''));
        if ($kodeDpho === '') {
            return;
        }
        $this->formEntriObat['kodeDpho'] = $kodeDpho;
        $this->formEntriObat['nama'] = (string) ($payload['nama'] ?? $kodeDpho);
        $this->incrementVersion('modal-apotek-online');
    }

    public function batalEntriObat(): void
    {
        $noRacikan = $this->formEntriObat['noRacikan'] ?: 'R1';
        // Permintaan racikan baru (diisi di toolbar) tetap — yang dibatalkan hanya obat yang sedang diisi.
        $this->formEntriObat = array_merge($this->formEntriObatKosong(), [
            'noRacikan' => $noRacikan,
            'permintaan' => $this->formEntriObat['permintaan'] ?? '',
        ]);
        $this->incrementVersion('modal-apotek-online');
    }

    /* ═══════════════════════════════════════
     | RACIKAN — pilih racikan yang diisi, Permintaan per grup, JHO per grup
    ═══════════════════════════════════════ */
    /** Racikan yang sedang diisi belum punya bahan → baris entri menanyakan Permintaan. */
    public function racikanAktifBaru(): bool
    {
        return !isset($this->formApotek['permintaanRacikan'][$this->formEntriObat['noRacikan']]);
    }

    /** Daftar No. Racikan yang sudah punya bahan, urut R1, R2, … */
    public function daftarNoRacikan(): array
    {
        $noRacikanList = array_values(array_unique(array_column($this->formApotek['obatRacikan'] ?? [], 'noRacikan')));
        usort($noRacikanList, fn($noRacikanKiri, $noRacikanKanan) => (int) substr($noRacikanKiri, 1) <=> (int) substr($noRacikanKanan, 1));
        return $noRacikanList;
    }

    /** Pindah mengisi bahan ke racikan yang sudah ada. */
    public function pilihRacikanAktif(string $noRacikan): void
    {
        if (!in_array($noRacikan, $this->daftarNoRacikan(), true)) {
            return;
        }
        $this->formEntriObat['noRacikan'] = $noRacikan;
        $this->formEntriObat['permintaan'] = '';
        $this->incrementVersion('modal-apotek-online');
    }

    /** Tombol "+ Racikan baru": siapkan nomor berikutnya (R2, R3, …) — baris baru muncul setelah bahan pertama ditambah. */
    public function siapkanRacikanBaru(): void
    {
        $nomorTerbesar = 0;
        foreach ($this->daftarNoRacikan() as $noRacikan) {
            $nomorTerbesar = max($nomorTerbesar, (int) substr($noRacikan, 1));
        }
        $this->formEntriObat['noRacikan'] = 'R' . ($nomorTerbesar + 1);
        $this->formEntriObat['permintaan'] = '';
        $this->incrementVersion('modal-apotek-online');
    }

    /**
     * JHO racikan = hari obat SATU racikan, sama untuk semua bahannya:
     * Permintaan (bungkus) ÷ (Signa1 × Signa2). Bahan yang sudah terkirim tidak diubah.
     */
    private function hitungUlangJhoRacikan(string $noRacikan): void
    {
        $permintaan = (int) ($this->formApotek['permintaanRacikan'][$noRacikan] ?? 0);
        if ($permintaan < 1) {
            return;
        }
        foreach ($this->formApotek['obatRacikan'] as $indeks => $bahan) {
            if ($bahan['noRacikan'] !== $noRacikan || $bahan['terkirim']) {
                continue;
            }
            $dosisSehari = max(1, (int) $bahan['signa1']) * max(1, (int) $bahan['signa2']);
            $this->formApotek['obatRacikan'][$indeks]['jho'] = (string) max(1, (int) ceil($permintaan / $dosisSehari));
        }
    }

    /** Permintaan grup atau signa bahan racikan diubah di tabel → JHO grup ikut dihitung ulang. */
    public function updatedFormApotek(mixed $value, string $key): void
    {
        if (preg_match('/^permintaanRacikan\.(.+)$/', $key, $cocok)) {
            $this->hitungUlangJhoRacikan($cocok[1]);
            return;
        }
        if (preg_match('/^obatRacikan\.(\d+)\.signa[12]$/', $key, $cocok)) {
            $noRacikan = $this->formApotek['obatRacikan'][(int) $cocok[1]]['noRacikan'] ?? '';
            if ($noRacikan !== '') {
                $this->hitungUlangJhoRacikan($noRacikan);
            }
        }
    }

    public function tambahObat(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $entri = $this->formEntriObat;
        $isRacikan = $this->tabObat === 'Racikan';
        $noRacikan = strtoupper(trim((string) $entri['noRacikan']));

        if ($entri['kodeDpho'] === '') {
            $this->dispatch('toast', type: 'warning', message: 'Pilih obat DPHO dari hasil pencarian dulu.');
            return;
        }
        if ((int) $entri['jml'] < 1 || (int) $entri['signa1'] < 1 || (int) $entri['signa2'] < 1) {
            $this->dispatch('toast', type: 'warning', message: 'Jumlah dan Signa wajib diisi angka lebih dari 0.');
            return;
        }
        if ($isRacikan && !preg_match('/^R\d+$/', $noRacikan)) {
            $this->dispatch('toast', type: 'warning', message: 'Pilih racikan yang diisi dulu (R1, R2, …).');
            return;
        }
        $racikanBaru = $isRacikan && $this->racikanAktifBaru();
        if ($racikanBaru && (int) $entri['permintaan'] < 1) {
            $this->dispatch('toast', type: 'warning', message: "Racikan {$noRacikan} baru: isi Permintaan (jumlah bungkus) dulu.");
            return;
        }

        $node = $isRacikan ? 'obatRacikan' : 'obat';
        foreach ($this->formApotek[$node] as $obat) {
            if ($obat['kodeDpho'] === $entri['kodeDpho'] && (!$isRacikan || $obat['noRacikan'] === $noRacikan)) {
                $this->dispatch('toast', type: 'warning', message: 'Obat itu sudah ada di daftar.');
                return;
            }
        }

        $jumlahHariObat = (int) $entri['jho'] > 0
            ? (int) $entri['jho']
            : max(1, (int) ceil((int) $entri['jml'] / ((int) $entri['signa1'] * (int) $entri['signa2'])));

        $this->formApotek[$node][] = [
            'jenis' => $isRacikan ? 'racikan' : 'nonRacikan',
            'noRacikan' => $isRacikan ? $noRacikan : '',
            'productId' => '',
            'nama' => $entri['nama'],
            'kodeDpho' => $entri['kodeDpho'],
            'signa1' => (string) (int) $entri['signa1'],
            'signa2' => (string) (int) $entri['signa2'],
            'jml' => (string) (int) $entri['jml'],
            'jho' => (string) $jumlahHariObat,
            'catatan' => mb_substr(trim((string) $entri['catatan']), 0, 100),
            'terkirim' => false,
        ];
        if ($racikanBaru) {
            $this->formApotek['permintaanRacikan'][$noRacikan] = (string) (int) $entri['permintaan'];
        }
        if ($isRacikan) {
            $this->hitungUlangJhoRacikan($noRacikan);
        }

        $this->formEntriObat = array_merge($this->formEntriObatKosong(), ['noRacikan' => $isRacikan ? $noRacikan : 'R1']);
        $this->incrementVersion('modal-apotek-online');
    }

    /** Hapus baris yang BELUM terkirim (lokal). Baris terkirim dihapus lewat hapusObatDiBpjs(). */
    public function hapusObatBelumTerkirim(string $node, int $indeks): void
    {
        if ($this->isFormLocked || !in_array($node, ['obat', 'obatRacikan'], true)) {
            return;
        }
        $obat = $this->formApotek[$node][$indeks] ?? null;
        if (!$obat || $obat['terkirim']) {
            return;
        }
        unset($this->formApotek[$node][$indeks]);
        $this->formApotek[$node] = array_values($this->formApotek[$node]);
        $this->buangPermintaanRacikanTanpaObat();
        // Resep sudah ber-SJP → susunan obat sudah tersimpan di JSON (termasuk baris yang ditolak BPJS);
        // tanpa simpan, baris yang dibuang muncul lagi saat modal dibuka ulang.
        if (($this->formApotek['noSjp'] ?? '') !== '') {
            if ($this->jumlahObatBelumTerkirim() === 0 && ($this->formApotek['status'] ?? '') === 'sebagian') {
                $this->formApotek['status'] = 'terkirim'; // sisa obat semuanya sudah terkirim
            }
            $this->simpanApotekOnlineKeJson('Apotek Online — buang obat belum terkirim ' . $obat['nama'], true);
        }
        $this->incrementVersion('modal-apotek-online');
    }

    private function buangPermintaanRacikanTanpaObat(): void
    {
        $noRacikanTerpakai = array_unique(array_column($this->formApotek['obatRacikan'] ?? [], 'noRacikan'));
        $this->formApotek['permintaanRacikan'] = array_intersect_key($this->formApotek['permintaanRacikan'] ?? [], array_flip($noRacikanTerpakai));
    }

    public function jumlahObatBelumTerkirim(): int
    {
        return count(array_filter(array_merge($this->formApotek['obat'] ?? [], $this->formApotek['obatRacikan'] ?? []), fn($obat) => !$obat['terkirim']));
    }

    /* ═══════════════════════════════════════
     | KIRIM — simpan JSON dulu, lalu push ke BPJS (pola SEP)
    ═══════════════════════════════════════ */
    #[Authorize('casemix.kronis-rj.kirimApotekOnline')]
    public function kirimKlaim(): void
    {
        if ($this->isFormLocked || !$this->rjNo) {
            return;
        }
        if ($this->formEntriObat['kodeDpho'] !== '') {
            $this->dispatch('toast', type: 'warning', message: 'Ada obat yang sudah dipilih tapi belum ditambahkan. Tekan Enter di Catatan atau batalkan isiannya dulu.');
            return;
        }
        $kesalahan = $this->cariKesalahanSebelumKirim();
        if ($kesalahan !== '') {
            $this->dispatch('toast', type: 'warning', message: $kesalahan, duration: 8000);
            return;
        }

        $this->langkahKirim = [];
        // Hasil Cek/Hapus sebelumnya bukan bagian kiriman ini — jangan tampil di bawah jejak Kirim yang baru.
        $this->pesanHasilBpjs = '';
        $this->daftarObatBpjs = [];

        // (1) Simpan susunan ke JSON dulu — gagal simpan = jangan sentuh BPJS.
        if (!$this->simpanApotekOnlineKeJson('')) {
            return;
        }

        try {
            // (2) Resep: hanya bila belum punya No. SJP. Sudah punya = kirim ulang obat yang tertinggal saja.
            if ($this->formApotek['noSjp'] === '' && !$this->daftarkanResepKeBpjs()) {
                return;
            }

            // (3) Obat yang belum terkirim, satu per satu; tiap sukses langsung disimpan.
            $jumlahGagal = 0;
            foreach (['obat', 'obatRacikan'] as $node) {
                foreach ($this->formApotek[$node] as $indeks => $obat) {
                    if ($obat['terkirim']) {
                        continue;
                    }
                    $balasan = $this->kirimObatKeBpjs($obat);
                    if ((string) ($balasan['metadata']['code'] ?? '') === '200') {
                        $this->formApotek[$node][$indeks]['terkirim'] = true;
                        $this->langkahKirim[] = ['ok' => true, 'teks' => 'Obat terkirim: ' . $obat['nama']];
                        $this->simpanApotekOnlineKeJson('');
                    } else {
                        $jumlahGagal++;
                        $this->langkahKirim[] = ['ok' => false, 'teks' => $obat['nama'] . ' — ' . $this->pesanBalasanBpjs($balasan)];
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->langkahKirim[] = ['ok' => false, 'teks' => 'Kesalahan: ' . $e->getMessage()];
            $jumlahGagal = ($jumlahGagal ?? 0) + 1;
        }

        $jumlahBelumTerkirim = $this->jumlahObatBelumTerkirim();
        $this->formApotek['status'] = $jumlahBelumTerkirim === 0 ? 'terkirim' : 'sebagian';
        if ($jumlahBelumTerkirim === 0) {
            $this->formApotek['kirimAt'] = now(config('app.timezone'))->format('Y-m-d H:i:s');
            $this->formApotek['kirimOleh'] = $this->namaPetugas();
        }
        $this->formApotek['jmlObatTerkirim'] = count(array_merge($this->formApotek['obat'], $this->formApotek['obatRacikan'])) - $jumlahBelumTerkirim;
        $this->simpanApotekOnlineKeJson('Apotek Online — SJP ' . $this->formApotek['noSjp'] . ', ' . $this->formApotek['jmlObatTerkirim'] . ' obat terkirim' . ($jumlahBelumTerkirim ? ", {$jumlahBelumTerkirim} belum" : ''));

        $jumlahBelumTerkirim === 0
            ? $this->dispatch('toast', type: 'success', message: "Klaim terkirim. No. SJP {$this->formApotek['noSjp']}.")
            : $this->dispatch('toast', type: 'error', message: "{$jumlahBelumTerkirim} obat belum terkirim. Data sudah tersimpan — perbaiki lalu klik Kirim lagi.", duration: 8000);
    }

    /** Pemeriksaan lokal sebelum menyentuh BPJS. String kosong = siap. */
    private function cariKesalahanSebelumKirim(): string
    {
        // SEP asal harus persis 19 karakter huruf/angka — tambahan seperti /ITER dibuang user di isian.
        $noSepAsal = trim((string) ($this->formApotek['noSepAsal'] ?? ''));
        if ($this->formApotek['noSjp'] === '' && !preg_match('/^[A-Za-z0-9]{19}$/', $noSepAsal)) {
            return "No. SEP Asal \"{$noSepAsal}\" belum benar: harus 19 karakter huruf/angka. Hapus tambahan seperti /ITER di isian No. SEP Asal.";
        }
        if ($this->formApotek['noSjp'] === '') {
            $tglResep = (string) ($this->formApotek['tglResep'] ?? '');
            $tglValid = preg_match('#^\d{2}/\d{2}/\d{4}$#', $tglResep) && Carbon::canBeCreatedFromFormat($tglResep, 'd/m/Y');
            if (!$tglValid) {
                return "Tgl Resep \"{$tglResep}\" belum benar: format dd/mm/yyyy.";
            }
            if (trim((string) ($this->formApotek['kdDokterBpjs'] ?? '')) === '') {
                return 'Dokter resep belum punya kode BPJS (master Dokter → kd_dr_bpjs). Pilih dokter lain atau lengkapi master.';
            }
            if (trim((string) ($this->formApotek['kdPoliBpjs'] ?? '')) === '') {
                return 'Poli resep belum punya kode BPJS (master Poli → kd_poli_bpjs). Pilih poli lain atau lengkapi master.';
            }
        }
        $semuaObat = array_merge($this->formApotek['obat'] ?? [], $this->formApotek['obatRacikan'] ?? []);
        if (!$semuaObat) {
            return 'Belum ada obat untuk diklaim.';
        }
        if ($this->jumlahObatBelumTerkirim() === 0) {
            return 'Semua obat sudah terkirim ke BPJS.';
        }
        foreach ($semuaObat as $obat) {
            if ($obat['terkirim']) {
                continue;
            }
            if ($obat['kodeDpho'] === '') {
                return "{$obat['nama']} belum punya kode DPHO. Hapus barisnya lalu cari obat DPHO-nya, atau petakan di Master Obat.";
            }
            foreach (['jml' => 'Jumlah', 'signa1' => 'Signa', 'signa2' => 'Signa', 'jho' => 'JHO'] as $namaField => $label) {
                if ((int) $obat[$namaField] < 1) {
                    return "{$label} {$obat['nama']} harus lebih dari 0.";
                }
            }
        }
        foreach (array_unique(array_column($this->formApotek['obatRacikan'] ?? [], 'noRacikan')) as $noRacikan) {
            if ((int) ($this->formApotek['permintaanRacikan'][$noRacikan] ?? 0) < 1) {
                return "Permintaan racikan {$noRacikan} harus lebih dari 0.";
            }
        }
        return '';
    }

    /* ═══════════════════════════════════════
     | SIMPAN NODE
    ═══════════════════════════════════════ */
    /**
     * Tulis node apotekOnline dalam transaksi kecil: baca fresh, timpa hanya key apotekOnline.
     * $logAksi kosong = tanpa log admin. $sudahDiBpjs = perubahan sudah terjadi di BPJS (pesan gagal
     * menyebut No. SJP supaya bisa dicatat manual).
     */
    private function simpanApotekOnlineKeJson(string $logAksi, bool $sudahDiBpjs = false): bool
    {
        $this->formApotek['ubahAt'] = now(config('app.timezone'))->format('Y-m-d H:i:s');
        $this->formApotek['ubahOleh'] = $this->namaPetugas();

        try {
            DB::transaction(function () use ($logAksi) {
                $this->lockRJRow($this->rjNo);
                $dataDaftarRj = $this->findDataRJ($this->rjNo) ?? [];
                if (empty($dataDaftarRj)) {
                    throw new \RuntimeException('Data RJ tidak ditemukan.');
                }
                $dataDaftarRj['apotekOnline'] = $this->formApotek;
                $this->updateJsonRJ((int) $this->rjNo, $dataDaftarRj);
                if ($logAksi !== '') {
                    $this->appendAdminLogRJ((int) $this->rjNo, $logAksi);
                }
            });
            $this->incrementVersion('modal-apotek-online');
            $this->dispatch('apotek-online-rj.refresh');
            return true;
        } catch (\Throwable $e) {
            $pesan = $sudahDiBpjs
                ? 'Perubahan sudah terjadi di BPJS (SJP ' . ($this->formApotek['noSjp'] ?: '-') . ') tapi GAGAL tercatat di SIRUS: ' . $e->getMessage() . ' — ulangi tanpa menutup form.'
                : 'Data Apotek Online gagal disimpan, belum dikirim ke BPJS: ' . $e->getMessage();
            $this->dispatch('toast', type: 'error', message: $pesan, duration: 10000);
            return false;
        }
    }

    private function namaPetugas(): string
    {
        return (string) (auth()->user()->myuser_name ?? auth()->user()->name ?? '-');
    }
};
?>

<div>
    <x-modal name="apotek-online-rj-actions" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full" x-data="{ tryClose() { $wire.closeModal() } }"
            wire:key="{{ $this->renderKey('modal-apotek-online', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Apotek Online BPJS" jalur="RJ" :readOnly="$isFormLocked"
                ikon="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10">
                Klaim obat PRB, kronis, dan kemoterapi ke BPJS langsung dari SIRUS (tanpa membuka web Apotek Online).
                <x-slot:badge>
                    @if ($rjNo)
                        @if (($formApotek['status'] ?? '') === 'terkirim')
                            <x-badge variant="success">SJP: {{ $formApotek['noSjp'] }}</x-badge>
                        @elseif (($formApotek['noSjp'] ?? '') !== '')
                            <x-badge variant="warning">SJP {{ $formApotek['noSjp'] }} · sebagian</x-badge>
                        @else
                            <x-badge variant="warning">Belum dikirim ke BPJS</x-badge>
                        @endif
                    @endif
                </x-slot:badge>
            </x-modul-dokumen.header>

            @if ($rjNo)
                @php
                    $sudahAdaSjp = ($formApotek['noSjp'] ?? '') !== '';
                @endphp

                <div class="grid flex-1 grid-cols-1 gap-4 px-6 py-4 lg:grid-cols-12">

                    @include('pages::transaksi.rj.apotek-online-rj.partials.data-resep')

                    {{-- ══ KANAN: identitas pasien + Obat klaim (pola E-Resep RJ) ══ --}}
                    <div class="space-y-4 lg:col-span-8">
                        <livewire:pages::transaksi.rj.display-pasien-rj.display-pasien-rj :rjNo="$rjNo"
                            wire:key="{{ $this->renderKey('modal-apotek-online', ['display-pasien', $rjNo]) }}" />

                        <div class="p-4 space-y-3 border shadow-sm bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-100">Obat Diklaim</h3>
                                <span class="text-sm text-muted dark:text-gray-400">{{ $this->jumlahObatBelumTerkirim() }} belum terkirim</span>
                            </div>

                            {{-- Tab standar (x-tabs underline, sama dengan Casemix / E-Resep) --}}
                            <x-tabs variant="underline">
                                <x-tab :active="$tabObat === 'NonRacikan'" wire:click="$set('tabObat', 'NonRacikan')">
                                    Non Racikan ({{ count($formApotek['obat'] ?? []) }})
                                </x-tab>
                                <x-tab :active="$tabObat === 'Racikan'" wire:click="$set('tabObat', 'Racikan')">
                                    Racikan ({{ count($this->daftarNoRacikan()) }})
                                </x-tab>
                            </x-tabs>

                            @php
                                $isTabRacikan = $tabObat === 'Racikan';
                                $daftarNoRacikan = $this->daftarNoRacikan();
                                $racikanAktifBaru = $this->racikanAktifBaru();
                            @endphp

                            @if ($isTabRacikan)
                                @include('pages::transaksi.rj.apotek-online-rj.partials.racikan-aktif')
                            @endif
                            @include('pages::transaksi.rj.apotek-online-rj.partials.entri-obat')

                            {{-- Tabel obat tab aktif --}}
                            @php
                                $kolomObat = ['Obat', 'Jml · Signa · JHO' => 'text-center', 'Catatan' => 'w-48'];
                                if (!$isFormLocked) {
                                    $kolomObat['Aksi'] = 'text-center w-20';
                                }
                            @endphp
                            @if ($isTabRacikan)
                                @include('pages::transaksi.rj.apotek-online-rj.partials.tabel-racikan')
                            @else
                                @include('pages::transaksi.rj.apotek-online-rj.partials.tabel-non-racikan')
                            @endif

                            @include('pages::transaksi.rj.apotek-online-rj.partials.hasil-bpjs')
                            @include('pages::transaksi.rj.apotek-online-rj.partials.riwayat-obat-peserta')
                        </div>
                    </div>
                </div>

                @include('pages::transaksi.rj.apotek-online-rj.partials.footer')
            @endif
        </div>
    </x-modal>
</div>
