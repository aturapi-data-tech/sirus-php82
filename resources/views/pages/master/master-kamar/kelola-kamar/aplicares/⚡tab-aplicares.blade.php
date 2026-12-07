<?php
// TAB APLICARES BPJS — tampilkan apa adanya data ruangan yang terdaftar di Aplicares (dimuat otomatis saat tab dibuka),
// dipasangkan dengan master kamar RS (ACUAN). Aksi: Daftarkan, Daftarkan Ulang (kelas beda), Samakan (nama & kapasitas),
// Hapus, Selaraskan Semua. Angka tersedia BUKAN urusan tab ini (program Update TT). Sinkronkan lama DICABUT
// (2026-12-07, UX ditata ulang; RencanaSinkronKamar dihapus). Pola yang sama dipakai tab SIRS.
// Salah satu tab halaman Master Kamar (bar tab di ../../⚡master-kamar.blade.php);
// satu tab = satu komponen = satu file, state & aksinya sendiri.
// Dipasang pembungkus ../../⚡master-kamar.blade.php hanya saat tabnya aktif (bingkai tinggi tetap dari sana).

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\BPJS\AplicaresTrait;
use App\Support\Kamar\TempatTidurKamar;

new class extends Component {
    use AplicaresTrait;

    /* --- Data Terdaftar Aplicares (Section 3 tab Aplicares) --- */
    public bool   $loadingAplicares     = false;
    public string $aplicaresError       = '';
    public array  $aplicaresData        = [];
    public int    $aplicTotal           = 0;
    public bool   $sudahTarikAplicares  = false;

    /* --- Filter toolbar (berlaku di layar saja; data API tetap utuh di $aplicaresData) --- */
    public string $searchKeyword = '';
    public string $filterKelas = '';
    /** '' | selisih | bedaNama | belum | bedaKelas | tanpaKamar */
    public string $filterStatus = '';

    public const LABEL_STATUS = [
        'selisih' => 'Selisih kapasitas',
        'bedaNama' => 'Nama beda',
        'belum' => 'Belum terdaftar',
        'bedaKelas' => 'Kelas beda',
        'tanpaKamar' => 'Tak ada di RS',
    ];

    public function resetFilters(): void
    {
        $this->reset(['searchKeyword', 'filterKelas', 'filterStatus']);
    }

    /** Pilih / lepas filter dari chip rekap. */
    public function pilihKelas(string $kodeKelas): void
    {
        $this->filterKelas = $this->filterKelas === $kodeKelas ? '' : $kodeKelas;
    }

    public function pilihStatus(string $status): void
    {
        if (!array_key_exists($status, self::LABEL_STATUS)) {
            return;
        }
        $this->filterStatus = $this->filterStatus === $status ? '' : $status;
    }

    /** Kamar master SIRUS (room_id => data) — sisi kanan tabel. Tak bergantung API.
        Kap. RS = jumlah bed; namaRuangRs = nama yang dikirim ke BPJS (BANGSAL - KAMAR - KELAS RS).
        tersediaRs hanya untuk isi payload (wajib di API) — pemantauan tersedia ada di program Update TT. */
    #[Computed]
    public function kamarSirus(): array
    {
        return DB::table('rsmst_rooms as r')
            ->leftJoin('rsmst_class as c', 'c.class_id', '=', 'r.class_id')
            ->leftJoin('rsmst_bangsals as b', 'b.bangsal_id', '=', 'r.bangsal_id')
            ->leftJoin(DB::raw('(SELECT room_id AS room_id_bed, COUNT(*) AS jumlah_bed FROM rsmst_beds GROUP BY room_id) bd'), 'bd.room_id_bed', '=', 'r.room_id')
            ->leftJoin(DB::raw("(SELECT room_id AS room_id_inap, COUNT(*) AS jumlah_inap FROM rstxn_rihdrs WHERE ri_status = 'I' GROUP BY room_id) inap"), 'inap.room_id_inap', '=', 'r.room_id')
            ->select('r.room_id', 'r.room_name', 'r.active_status', 'r.aplic_kodekelas', 'c.class_desc', 'b.bangsal_name', 'bd.jumlah_bed', 'inap.jumlah_inap')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->room_id => [
                'tersediaRs' => max(0, (int) ($row->jumlah_bed ?? 0) - min((int) ($row->jumlah_bed ?? 0), (int) ($row->jumlah_inap ?? 0))),
                'roomId' => (string) $row->room_id,
                'namaKamar' => trim((string) $row->room_name),
                'namaBangsal' => trim((string) ($row->bangsal_name ?? '')),
                'kelasRs' => trim((string) ($row->class_desc ?? '')),
                'kodeKelasMapping' => strtoupper(trim((string) ($row->aplic_kodekelas ?? ''))),
                'jumlahBed' => (int) ($row->jumlah_bed ?? 0),
                'aktif' => trim((string) $row->active_status) === '1',
            ]])
            ->map(fn ($kamar) => $kamar + ['namaRuangRs' => TempatTidurKamar::namaRuang([
                'namaBangsal' => $kamar['namaBangsal'], 'namaKamar' => $kamar['namaKamar'], 'namaKelas' => $kamar['kelasRs'],
            ])])
            ->all();
    }

    /**
     * Baris pasangan Aplicares ⇄ kamar SIRUS (kunci koderuang = room_id):
     * semua ruang di Aplicares + kamar SIRUS aktif yang belum terdaftar.
     */
    #[Computed]
    public function barisPemetaan(): array
    {
        $kamarSirus = $this->kamarSirus;
        $urutanKelas = array_flip(array_keys(TempatTidurKamar::LABEL_KELAS_APLICARES));
        $baris = [];
        $roomIdTerdaftar = [];

        foreach ($this->aplicaresData as $ruangAplicares) {
            $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kodeKelas = strtoupper((string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '')));
            $kamar = $kamarSirus[$kodeRuang] ?? null;
            $roomIdTerdaftar[$kodeRuang] = true;
            $kapasitas = (int) ($ruangAplicares['kapasitas'] ?? 0);
            $baris[] = [
                'kunci' => $kodeKelas . '|' . $kodeRuang,
                'aplicares' => [
                    'kodeRuang' => $kodeRuang,
                    'kodeKelas' => $kodeKelas,
                    'namaRuang' => (string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? '')),
                    'kapasitas' => $kapasitas,
                    'tersedia' => (int) ($ruangAplicares['tersedia'] ?? 0),
                ],
                'kamar' => $kamar,
                'status' => match (true) {
                    // Acuan = database RS: ruang BPJS yang kamarnya tak ada / non aktif di master = harus dihapus dari BPJS
                    $kamar === null, !$kamar['aktif'] => 'tanpaKamar',
                    $kamar['kodeKelasMapping'] !== $kodeKelas => 'bedaKelas',
                    $kapasitas !== $kamar['jumlahBed'] => 'selisih',
                    self::normalNama((string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? ''))) !== self::normalNama($kamar['namaRuangRs']) => 'bedaNama',
                    default => '',
                },
            ];
        }

        if ($this->sudahTarikAplicares && $this->aplicaresError === '') {
            foreach ($kamarSirus as $roomId => $kamar) {
                if ($kamar['aktif'] && !isset($roomIdTerdaftar[$roomId])) {
                    $baris[] = ['kunci' => '|' . $roomId, 'aplicares' => null, 'kamar' => $kamar, 'status' => 'belum'];
                }
            }
        }

        return collect($baris)
            // Urut: kelas dulu (urutan baku LABEL_KELAS_APLICARES; kamar = mapping RS, tak ada di RS = kelas BPJS; tanpa kelas di akhir), lalu nama ruang
            ->sortBy(function ($row) use ($urutanKelas) {
                $kodeKelas = $row['kamar']['kodeKelasMapping'] ?? '';
                if ($kodeKelas === '' || $row['kamar'] === null) {
                    $kodeKelas = $row['aplicares']['kodeKelas'] ?? $kodeKelas;
                }

                return [$urutanKelas[$kodeKelas] ?? 999, mb_strtoupper($row['kamar']['namaKamar'] ?? ($row['aplicares']['namaRuang'] ?? '')), $row['kunci']];
            })
            ->values()
            ->all();
    }

    /** Bandingkan nama tanpa beda huruf besar/kecil, spasi ganda, dan ’ vs ' (TempatTidurKamar::normalNama). */
    public static function normalNama(string $nama): string
    {
        return TempatTidurKamar::normalNama($nama);
    }

    /** Baris yang tampil sesudah filter toolbar. */
    #[Computed]
    public function rows(): array
    {
        $keyword = mb_strtoupper(trim($this->searchKeyword));

        return collect($this->barisPemetaan)
            ->when($keyword !== '', fn ($rows) => $rows->filter(fn ($row) => str_contains(mb_strtoupper(implode(' ', [
                $row['aplicares']['namaRuang'] ?? '', $row['aplicares']['kodeRuang'] ?? '',
                $row['kamar']['namaBangsal'] ?? '', $row['kamar']['namaKamar'] ?? '', $row['kamar']['roomId'] ?? '',
            ])), $keyword)))
            ->when($this->filterKelas !== '', fn ($rows) => $rows->filter(fn ($row) => ($row['aplicares']['kodeKelas'] ?? '') === $this->filterKelas || ($row['kamar']['kodeKelasMapping'] ?? '') === $this->filterKelas))
            ->when($this->filterStatus !== '', fn ($rows) => $rows->where('status', $this->filterStatus))
            ->values()
            ->all();
    }

    /** Rekap: angka Aplicares (dari API) + jumlah per status + per kelas Aplicares. Tidak ikut filter. */
    #[Computed]
    public function rekap(): array
    {
        $semua = collect($this->barisPemetaan);
        $terdaftar = $semua->whereNotNull('aplicares')->pluck('aplicares');

        return [
            'ruang' => $terdaftar->count(),
            'kapasitas' => (int) $terdaftar->sum('kapasitas'),
            'tersedia' => (int) $terdaftar->sum('tersedia'),
            'status' => collect(array_keys(self::LABEL_STATUS))->mapWithKeys(fn ($status) => [$status => $semua->where('status', $status)->count()])->all(),
            'perKelas' => $terdaftar->groupBy('kodeKelas')->map(fn ($rows) => [
                'ruang' => $rows->count(),
                'kapasitas' => (int) $rows->sum('kapasitas'),
                'tersedia' => (int) $rows->sum('tersedia'),
            ])->sortKeys()->all(),
        ];
    }

    /** Simpan mapping kode kelas Aplicares kamar SIRUS langsung dari tabel (kosong = hapus mapping). Belum mengirim ke BPJS. */
    #[Authorize('master.kamar.ubah')]
    public function simpanKodeAplicares(string $roomId, string $kodeKelas): void
    {
        $kodeKelas = strtoupper(trim($kodeKelas));
        if ($kodeKelas !== '' && !array_key_exists($kodeKelas, TempatTidurKamar::LABEL_KELAS_APLICARES)) {
            $this->dispatch('toast', type: 'error', message: "Kode kelas {$kodeKelas} tidak dikenal.");
            return;
        }
        $kamar = $this->kamarSirus[$roomId] ?? null;
        if ($kamar === null) {
            return;
        }
        DB::table('rsmst_rooms')->where('room_id', $roomId)->update(['aplic_kodekelas' => $kodeKelas !== '' ? $kodeKelas : null]);
        unset($this->kamarSirus, $this->barisPemetaan, $this->rows, $this->rekap);
        $this->dispatch('toast', type: 'success', message: "Mapping Aplicares {$kamar['namaKamar']} → " . ($kodeKelas !== '' ? $kodeKelas : 'dikosongkan') . '.');
        $this->dispatch('master.kamar.saved', entity: 'kamar', roomId: $roomId);
    }

    /** Nama kelas Aplicares untuk kode (KL1 → Kelas I); kosong bila kode tak dikenal. */
    public function labelKelasAplicares(?string $kodeKelas): string
    {
        return TempatTidurKamar::LABEL_KELAS_APLICARES[strtoupper(trim((string) ($kodeKelas ?? '')))] ?? '';
    }

    /** Dipanggil wire:init saat tab dibuka — data API langsung tampil tanpa klik. */
    public function muatAwal(): void
    {
        if (!$this->sudahTarikAplicares) {
            $this->muatDaftarKamarTerdaftarAplicares(false);
        }
    }

    /* ═══════════════════════════════════════════════════════════════════
       DATA TERDAFTAR APLICARES (Section 3, tab Aplicares)
       Dipindah dari ⚡aplicares-actions.blade.php saat refactor unified.
       ═══════════════════════════════════════════════════════════════════ */
    public function muatDaftarKamarTerdaftarAplicares(bool $denganToast = true): void
    {
        $this->loadingAplicares = true;
        $this->aplicaresError   = '';

        try {
            // Tarik SEMUA halaman (maks 100 per panggilan; start = baris ke-, mulai 1) — pemetaan butuh daftar lengkap.
            $semua = [];
            $total = 0;
            for ($start = 1, $putaran = 0; $putaran < 20; $start += 100, $putaran++) {
                $respons  = $this->ketersediaanKamarRS($start, 100)->getOriginalContent();
                $body = $respons['response'] ?? [];
                $list = $body['list'] ?? ($body['data'] ?? []);
                $total = (int) ($body['total'] ?? 0);
                if (!is_array($list) || $list === []) {
                    break;
                }
                foreach ($list as $baris) {
                    // Kunci Aplicares = (kodekelas, koderuang): satu ruang bisa terdaftar di dua kelas (duplikat) — jangan digabung.
                    $kunci = ($baris['kodekelas'] ?? ($baris['kode_kelas'] ?? '')) . '|' . ($baris['koderuang'] ?? ($baris['kode_ruang'] ?? ''));
                    $semua[$kunci !== '|' ? $kunci : count($semua)] = $baris;
                }
                if (count($list) < 100 || count($semua) >= $total) {
                    break;
                }
            }
            $this->aplicaresData = array_values($semua);
            $this->aplicTotal    = max($total, count($this->aplicaresData));

            unset($this->kamarSirus, $this->barisPemetaan, $this->rows, $this->rekap);

            $jumlah = count($this->aplicaresData);
            if (!$denganToast) {
                // muat otomatis saat tab dibuka — tabel sudah cukup sebagai umpan balik
            } elseif ($jumlah === 0) {
                $this->dispatch('toast', type: 'info', message: 'Berhasil menarik data, tapi belum ada kamar yang terdaftar di Aplicares BPJS.');
            } else {
                $this->dispatch('toast', type: 'success', message: "Berhasil menarik {$jumlah} data kamar dari Aplicares.");
            }
        } catch (\Throwable $error) {
            $this->aplicaresError = $error->getMessage();
            $this->dispatch('toast', type: 'error', message: 'Gagal menarik data Aplicares: ' . $error->getMessage());
        }

        $this->sudahTarikAplicares = true;
        $this->loadingAplicares    = false;
    }

    /* =========================================================
       AKSI KE APLICARES — acuan = database RS (master kamar).
       Inti tiap aksi (kirim*) mengembalikan [berhasil, pesan] tanpa toast/muat ulang,
       supaya bisa dipakai per baris maupun Selaraskan Semua.
       Angka tersedia BUKAN urusan tab ini (program Update TT); di sini hanya ikut terkirim
       karena API mewajibkannya.
       ========================================================= */

    /** Alasan kamar belum bisa didaftarkan ke Aplicares ('' = siap). Dipakai tombol & dijaga ulang di server. */
    public function alasanTakBisaDaftar(array $kamar): string
    {
        return match (true) {
            !$kamar['aktif'] => 'Kamar non aktif',
            $kamar['kodeKelasMapping'] === '' => 'Pilih mapping dulu',
            !array_key_exists($kamar['kodeKelasMapping'], TempatTidurKamar::LABEL_KELAS_APLICARES) => 'Kode mapping tak dikenal',
            $kamar['jumlahBed'] < 1 => 'Belum ada bed',
            default => '',
        };
    }

    /** Payload Aplicares dari data RS (nama, kapasitas, tersedia) dengan kode kelas tertentu. */
    private function payloadDariRs(array $kamar, string $kodeKelas): array
    {
        return TempatTidurKamar::payloadAplicares([
            'roomId' => $kamar['roomId'],
            'namaBangsal' => $kamar['namaBangsal'],
            'namaKamar' => $kamar['namaKamar'],
            'namaKelas' => $kamar['kelasRs'],
            'kapasitas' => $kamar['jumlahBed'],
            'tersedia' => $kamar['tersediaRs'],
        ], $kodeKelas);
    }

    /** [berhasil, pesan] dari respons trait Aplicares (metadata.code 1 = sukses). */
    private function hasilRespons($respons): array
    {
        $isi = $respons->getOriginalContent();
        $code = $isi['metadata']['code'] ?? 500;

        return [$code == 1, (string) ($isi['metadata']['message'] ?? '-')];
    }

    private function kirimHapus(string $kodekelas, string $koderuang): array
    {
        try {
            return $this->hasilRespons($this->hapusRuangan($kodekelas, $koderuang));
        } catch (\Throwable $error) {
            return [false, $error->getMessage()];
        }
    }

    private function kirimDaftar(array $kamar): array
    {
        try {
            return $this->hasilRespons($this->ruanganBaru($this->payloadDariRs($kamar, $kamar['kodeKelasMapping'])));
        } catch (\Throwable $error) {
            return [false, $error->getMessage()];
        }
    }

    /** Update ruang yang sudah terdaftar dengan nama & kapasitas RS (kelas tetap yang terdaftar). */
    private function kirimSamakan(array $kamar, string $kodeKelasTerdaftar): array
    {
        try {
            return $this->hasilRespons($this->updateKetersediaanTempatTidur($this->payloadDariRs($kamar, $kodeKelasTerdaftar)));
        } catch (\Throwable $error) {
            return [false, $error->getMessage()];
        }
    }

    /**
     * Kelas beda: hapus baris kelas lama lalu daftarkan dengan kelas mapping RS.
     * Bila ruang yang sama SUDAH terdaftar dengan kelas mapping (duplikat dua kelas), cukup hapus yang lama.
     */
    private function kirimDaftarUlang(array $kamar, string $kodeKelasLama): array
    {
        [$berhasil, $pesan] = $this->kirimHapus($kodeKelasLama, $kamar['roomId']);
        if (!$berhasil) {
            return [false, "hapus kelas lama gagal: {$pesan}"];
        }
        $sudahAdaKelasBenar = collect($this->aplicaresData)->contains(fn ($ruangAplicares) =>
            (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')) === $kamar['roomId']
            && strtoupper((string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? ''))) === $kamar['kodeKelasMapping']
        );
        if ($sudahAdaKelasBenar) {
            return [true, 'duplikat kelas lama dihapus'];
        }
        [$berhasil, $pesan] = $this->kirimDaftar($kamar);

        return $berhasil ? [true, 'OK'] : [false, "kelas lama SUDAH terhapus, daftar ulang gagal: {$pesan} — klik Daftarkan ke BPJS"];
    }

    /** Kamar RS untuk aksi per baris (dibaca ulang dari DB), atau null + toast. */
    private function kamarUntukAksi(string $roomId): ?array
    {
        unset($this->kamarSirus);
        $kamar = $this->kamarSirus[$roomId] ?? null;
        if ($kamar === null) {
            $this->dispatch('toast', type: 'error', message: 'Kamar tidak ditemukan di master.');
        }

        return $kamar;
    }

    private function sudahTerdaftar(string $roomId): bool
    {
        return collect($this->aplicaresData)->contains(fn ($ruangAplicares) =>
            (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? '')) === $roomId
        );
    }

    /** Toast hasil aksi per baris + tarik ulang bila berhasil. */
    private function laporAksi(bool $berhasil, string $pesanSukses, string $pesanGagal): void
    {
        $this->dispatch('toast', type: $berhasil ? 'success' : 'error', message: $berhasil ? $pesanSukses : $pesanGagal);
        if ($berhasil) {
            $this->muatDaftarKamarTerdaftarAplicares(false);
        }
    }

    #[Authorize('master.kamar.ubah')]
    public function hapusKamarDariAplicares(string $kodekelas, string $koderuang): void
    {
        [$berhasil, $pesan] = $this->kirimHapus($kodekelas, $koderuang);
        $this->laporAksi($berhasil, "Ruangan {$koderuang} ({$kodekelas}) dihapus dari Aplicares.", "Gagal hapus {$koderuang}: {$pesan}");
    }

    /** Daftarkan kamar RS yang belum ada di Aplicares (POST bed/create) — kode ruang = room_id, kelas = mapping. */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanKeAplicares(string $roomId): void
    {
        $kamar = $this->kamarUntukAksi($roomId);
        if ($kamar === null) {
            return;
        }
        if ($this->sudahTerdaftar($roomId)) {
            $this->dispatch('toast', type: 'error', message: "Kamar {$kamar['namaKamar']} sudah terdaftar di Aplicares.");
            return;
        }
        $alasan = $this->alasanTakBisaDaftar($kamar);
        if ($alasan !== '') {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} belum bisa didaftarkan: {$alasan}.");
            return;
        }
        [$berhasil, $pesan] = $this->kirimDaftar($kamar);
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} terdaftar di Aplicares ({$kamar['kodeKelasMapping']}, {$kamar['jumlahBed']} bed).",
            "Gagal mendaftarkan {$kamar['namaKamar']}: {$pesan}");
    }

    /** Kelas beda: hapus kelas lama di BPJS, daftarkan lagi dengan kelas mapping RS. */
    #[Authorize('master.kamar.ubah')]
    public function daftarkanUlangAplicares(string $kodeKelasLama, string $roomId): void
    {
        $kamar = $this->kamarUntukAksi($roomId);
        if ($kamar === null) {
            return;
        }
        $alasan = $this->alasanTakBisaDaftar($kamar);
        if ($alasan !== '' || $kamar['kodeKelasMapping'] === $kodeKelasLama) {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} belum bisa didaftarkan ulang: " . ($alasan !== '' ? $alasan : 'kelas sudah sama') . '.');
            return;
        }
        [$berhasil, $pesan] = $this->kirimDaftarUlang($kamar, $kodeKelasLama);
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} didaftarkan ulang: {$kodeKelasLama} → {$kamar['kodeKelasMapping']}.",
            "Daftar ulang {$kamar['namaKamar']}: {$pesan}");
        if (!$berhasil) {
            $this->muatDaftarKamarTerdaftarAplicares(false);
        }
    }

    /** Samakan ruang terdaftar dengan RS: nama ruang & kapasitas (jumlah bed) dari master kamar. */
    #[Authorize('master.kamar.ubah')]
    public function samakanKapasitasAplicares(string $kodekelas, string $koderuang): void
    {
        $kamar = $this->kamarUntukAksi($koderuang);
        if ($kamar === null) {
            return;
        }
        if (!$kamar['aktif']) {
            $this->dispatch('toast', type: 'error', message: "{$kamar['namaKamar']} non aktif di RS — hapus dari BPJS, bukan disamakan.");
            return;
        }
        [$berhasil, $pesan] = $this->kirimSamakan($kamar, $kodekelas);
        $this->laporAksi($berhasil,
            "{$kamar['namaKamar']} disamakan dengan RS: {$kamar['jumlahBed']} bed, nama \"{$kamar['namaRuangRs']}\".",
            "Gagal samakan {$kamar['namaKamar']}: {$pesan}");
    }

    /** Hapus SEMUA ruangan dari Aplicares BPJS. */
    #[Authorize('master.kamar.ubah')]
    public function hapusSemuaDariAplicares(): void
    {
        if (empty($this->aplicaresData)) {
            $this->dispatch('toast', type: 'warning', message: 'Tidak ada data untuk dihapus.');
            return;
        }
        $ok = 0; $gagal = [];
        foreach ($this->aplicaresData as $ruangAplicares) {
            $koderuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            $kodekelas = (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? ''));
            [$berhasil] = ($koderuang === '' || $kodekelas === '') ? [false] : $this->kirimHapus($kodekelas, $koderuang);
            $berhasil ? $ok++ : $gagal[] = $koderuang !== '' ? $koderuang : '?';
        }
        $this->laporMassal('Hapus semua', ['dihapus' => $ok], $gagal);
    }

    /** Hapus dari BPJS semua ruang yang kamarnya tidak ada / non aktif di master kamar RS. */
    #[Authorize('master.kamar.ubah')]
    public function hapusYangTakAdaDiRs(): void
    {
        unset($this->kamarSirus, $this->barisPemetaan);
        $ok = 0; $gagal = [];
        foreach (collect($this->barisPemetaan)->where('status', 'tanpaKamar') as $row) {
            [$berhasil] = $this->kirimHapus($row['aplicares']['kodeKelas'], $row['aplicares']['kodeRuang']);
            $berhasil ? $ok++ : $gagal[] = $row['aplicares']['kodeRuang'];
        }
        $this->laporMassal('Hapus yang tak ada di RS', ['dihapus' => $ok], $gagal);
    }

    /**
     * Selaraskan Semua — samakan isi BPJS dengan database RS sekaligus:
     * tak ada di RS → hapus · belum terdaftar → daftarkan · kelas beda → daftar ulang · kapasitas/nama beda → samakan.
     * Kamar yang belum siap (mapping kosong / tanpa bed) dilewati & dilaporkan. Toleran: satu gagal tidak menghentikan yang lain.
     */
    #[Authorize('master.kamar.ubah')]
    public function selaraskanSemuaAplicares(): void
    {
        unset($this->kamarSirus, $this->barisPemetaan);
        $hitung = ['dihapus' => 0, 'didaftarkan' => 0, 'didaftarkan ulang' => 0, 'disamakan' => 0, 'dilewati' => 0];
        $gagal = [];

        foreach ($this->barisPemetaan as $row) {
            $aplicares = $row['aplicares'];
            $kamar = $row['kamar'];
            $berhasil = null;
            switch ($row['status']) {
                case 'tanpaKamar':
                    [$berhasil] = $this->kirimHapus($aplicares['kodeKelas'], $aplicares['kodeRuang']);
                    $jenis = 'dihapus';
                    break;
                case 'belum':
                    if ($this->alasanTakBisaDaftar($kamar) !== '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kirimDaftar($kamar);
                    $jenis = 'didaftarkan';
                    break;
                case 'bedaKelas':
                    if ($this->alasanTakBisaDaftar($kamar) !== '') { $hitung['dilewati']++; continue 2; }
                    [$berhasil] = $this->kirimDaftarUlang($kamar, $aplicares['kodeKelas']);
                    $jenis = 'didaftarkan ulang';
                    break;
                case 'selisih':
                case 'bedaNama':
                    [$berhasil] = $this->kirimSamakan($kamar, $aplicares['kodeKelas']);
                    $jenis = 'disamakan';
                    break;
                default:
                    continue 2;
            }
            $berhasil ? $hitung[$jenis]++ : $gagal[] = $kamar['namaKamar'] ?? $aplicares['kodeRuang'];
        }

        if (array_sum($hitung) === 0 && $gagal === []) {
            $this->dispatch('toast', type: 'info', message: 'Aplicares sudah selaras dengan master kamar RS.');
            return;
        }
        $this->laporMassal('Selaraskan Aplicares', $hitung, $gagal);
    }

    /** Toast ringkasan aksi massal + tarik ulang. */
    private function laporMassal(string $judul, array $hitung, array $gagal): void
    {
        $bagian = collect($hitung)->filter()->map(fn ($jumlah, $jenis) => "{$jumlah} {$jenis}")->implode(', ');
        $pesan = "{$judul} selesai: " . ($bagian !== '' ? $bagian : 'tidak ada yang berubah');
        if ($gagal) {
            $pesan .= '; ' . count($gagal) . ' gagal (' . implode(', ', array_slice($gagal, 0, 5)) . (count($gagal) > 5 ? '…' : '') . ')';
        }
        $sukses = array_sum($hitung) - ($hitung['dilewati'] ?? 0);
        $this->dispatch('toast', type: $gagal === [] ? 'success' : ($sukses === 0 ? 'error' : 'warning'), message: $pesan . '.');
        $this->muatDaftarKamarTerdaftarAplicares(false);
    }
};
?>



<div class="flex flex-col flex-1 min-h-0" wire:init="muatAwal">
    @php
        $rekap = $this->rekap;
        $rows = $this->rows;
        $bolehUbah = auth()->user()->can('master.kamar.ubah');
        $targetMuat = 'muatAwal,muatDaftarKamarTerdaftarAplicares,hapusSemuaDariAplicares,hapusYangTakAdaDiRs,selaraskanSemuaAplicares';
        $jumlahPerluDicek = array_sum($rekap['status']);
        $labelKelasAplicares = \App\Support\Kamar\TempatTidurKamar::LABEL_KELAS_APLICARES;
        $gayaStatus = [
            'selisih' => ['chip' => 'text-amber-700 dark:text-amber-400', 'aktif' => 'bg-amber-500 text-white', 'titik' => 'bg-amber-500', 'baris' => 'bg-amber-50/60 dark:bg-amber-900/10'],
            'bedaNama' => ['chip' => 'text-orange-700 dark:text-orange-400', 'aktif' => 'bg-orange-600 text-white', 'titik' => 'bg-orange-500', 'baris' => 'bg-amber-50/60 dark:bg-orange-900/10'],
            'belum' => ['chip' => 'text-red-700 dark:text-red-400', 'aktif' => 'bg-red-600 text-white', 'titik' => 'bg-red-500', 'baris' => 'bg-red-50/60 dark:bg-red-900/10'],
            'bedaKelas' => ['chip' => 'text-violet-700 dark:text-violet-400', 'aktif' => 'bg-violet-600 text-white', 'titik' => 'bg-violet-500', 'baris' => 'bg-violet-50/60 dark:bg-violet-900/10'],
            'tanpaKamar' => ['chip' => 'text-muted dark:text-gray-400', 'aktif' => 'bg-gray-700 text-white', 'titik' => 'bg-gray-400', 'baris' => 'bg-surface-soft dark:bg-gray-800/40'],
        ];
    @endphp

    {{-- ══ TOOLBAR (pola standar list: cari · filter · aksi · refresh/reset) ══ --}}
    <div class="px-4 py-3 border-b bg-surface-soft border-hairline dark:bg-gray-900 dark:border-gray-700 shrink-0">
        {{-- Satu baris di layar lebar: filter mengisi sisa (kotak cari menyusut), tombol tidak menyusut --}}
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="flex flex-col flex-1 min-w-0 gap-2 sm:flex-row sm:items-center">
                <div class="w-full min-w-0 sm:flex-1">
                    <x-text-input type="text" wire:model.live.debounce.300ms="searchKeyword" placeholder="Cari ruang / bangsal / kamar..." class="block w-full" />
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterKelas">
                        <option value="">Semua kelas BPJS</option>
                        @foreach ($labelKelasAplicares as $kodeKelas => $namaKelas)
                            <option value="{{ $kodeKelas }}">{{ $kodeKelas }} — {{ $namaKelas }}</option>
                        @endforeach
                    </x-select-input>
                </div>
                <div class="w-full sm:w-44 shrink-0">
                    <x-select-input wire:model.live="filterStatus">
                        <option value="">Semua status</option>
                        @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                            <option value="{{ $kodeStatus }}">{{ $labelStatus }}</option>
                        @endforeach
                    </x-select-input>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 whitespace-nowrap lg:flex-nowrap shrink-0">
                @if ($bolehUbah && $jumlahPerluDicek > 0)
                    <x-confirm-button variant="primary" action="selaraskanSemuaAplicares()" title="Selaraskan Semua dengan Master Kamar RS"
                        :message="'Samakan isi Aplicares BPJS dengan master kamar RS sekarang? ' . $rekap['status']['tanpaKamar'] . ' dihapus (tak ada di RS), ' . $rekap['status']['belum'] . ' didaftarkan, ' . $rekap['status']['bedaKelas'] . ' didaftarkan ulang (kelas beda), ' . ($rekap['status']['selisih'] + $rekap['status']['bedaNama']) . ' disamakan (kapasitas/nama). Kamar yang mapping-nya kosong atau belum punya bed dilewati.'"
                        confirmText="Ya, selaraskan" cancelText="Batal">
                        <x-ikon nama="proses" />
                        Selaraskan Semua ({{ $jumlahPerluDicek }})
                    </x-confirm-button>
                @endif
                @if ($bolehUbah && $rekap['status']['tanpaKamar'] > 0)
                    <x-confirm-button variant="danger-soft" action="hapusYangTakAdaDiRs()" title="Hapus yang Tak Ada di RS"
                        :message="'Hapus ' . $rekap['status']['tanpaKamar'] . ' ruang dari Aplicares BPJS yang kamarnya tidak ada atau non aktif di master kamar RS? Acuannya database RS.'"
                        confirmText="Ya, hapus" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus yang Tak Ada di RS ({{ $rekap['status']['tanpaKamar'] }})
                    </x-confirm-button>
                @endif
                @if (!empty($aplicaresData) && $bolehUbah)
                    <x-confirm-button variant="danger" action="hapusSemuaDariAplicares()" title="Hapus Semua dari Aplicares"
                        :message="'Yakin hapus SEMUA ' . count($aplicaresData) . ' ruangan dari Aplicares BPJS? Aksi ini TIDAK BISA DIBATALKAN — semua data ketersediaan kamar di sisi BPJS akan dihapus dan perlu didaftarkan ulang.'"
                        confirmText="Ya, hapus semua" cancelText="Batal">
                        <x-ikon nama="hapus" />
                        Hapus Semua
                    </x-confirm-button>
                @endif
                <x-secondary-button type="button" wire:click="muatDaftarKamarTerdaftarAplicares" wire:loading.attr="disabled" wire:target="{{ $targetMuat }}"
                    title="Tarik ulang data dari API Aplicares BPJS">
                    <x-loading size="xs" wire:loading wire:target="{{ $targetMuat }}" />
                    <x-ikon nama="muat-ulang" wire:loading.remove wire:target="{{ $targetMuat }}" />
                    Tarik Ulang dari BPJS
                </x-secondary-button>
                <x-toolbar-refresh-reset :label="null" />
            </div>
        </div>
    </div>

    {{-- ══ REKAP (strip ala daftar kamar; chip status & kelas bisa diklik = filter) ══ --}}
    @if ($sudahTarikAplicares && $aplicaresError === '')
        <div class="flex flex-wrap items-center gap-4 px-5 py-2 text-xs border-b border-hairline bg-surface-soft dark:border-gray-800 dark:bg-gray-800/40 shrink-0">
            <div class="flex items-center gap-2">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Aplicares</span>
                <span class="text-muted dark:text-gray-400">Ruang</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['ruang'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="text-muted dark:text-gray-400">Kapasitas</span>
                <span class="font-bold text-ink dark:text-gray-200">{{ $rekap['kapasitas'] }}</span>
                <span class="text-hairline dark:text-gray-600">|</span>
                <span class="inline-block w-2 h-2 rounded-full bg-success"></span>
                <span class="text-muted dark:text-gray-400">Tersedia</span>
                <span class="font-bold text-success dark:text-emerald-400">{{ $rekap['tersedia'] }}</span>
            </div>
            <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Perlu Dicek</span>
                @foreach ($this::LABEL_STATUS as $kodeStatus => $labelStatus)
                    @if ($rekap['status'][$kodeStatus] > 0)
                        <button type="button" wire:click="pilihStatus('{{ $kodeStatus }}')" wire:key="chip-status-{{ $kodeStatus }}"
                            class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full transition {{ $filterStatus === $kodeStatus ? $gayaStatus[$kodeStatus]['aktif'] : $gayaStatus[$kodeStatus]['chip'] . ' hover:bg-surface-card dark:hover:bg-gray-700' }}">
                            <span class="inline-block w-2 h-2 rounded-full {{ $filterStatus === $kodeStatus ? 'bg-white' : $gayaStatus[$kodeStatus]['titik'] }}"></span>
                            {{ $labelStatus }} <span class="font-bold">{{ $rekap['status'][$kodeStatus] }}</span>
                        </button>
                    @endif
                @endforeach
                @if (array_sum($rekap['status']) === 0)
                    <span class="font-semibold text-success dark:text-emerald-400">Semua selaras</span>
                @endif
            </div>
            @if (!empty($rekap['perKelas']))
                <span class="hidden w-px h-4 sm:inline-block bg-hairline dark:bg-gray-600"></span>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="px-1.5 py-0.5 rounded bg-surface-card dark:bg-gray-700/60 font-semibold text-[10px] uppercase tracking-wider text-muted dark:text-gray-300">Per Kelas</span>
                    @foreach ($rekap['perKelas'] as $kodeKelas => $rekapKelas)
                        @php $kelasAktif = $filterKelas !== '' && $filterKelas === (string) $kodeKelas; @endphp
                        <button type="button" wire:click="pilihKelas('{{ $kodeKelas }}')" wire:key="chip-kelas-{{ $kodeKelas }}"
                            title="{{ $labelKelasAplicares[$kodeKelas] ?? $kodeKelas }} — {{ $rekapKelas['ruang'] }} ruang, tersedia {{ $rekapKelas['tersedia'] }} dari {{ $rekapKelas['kapasitas'] }}"
                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border transition {{ $kelasAktif ? 'bg-blue-600 border-blue-600 text-white' : 'border-blue-200 bg-canvas text-blue-700 hover:bg-blue-50 dark:border-blue-800 dark:bg-gray-800 dark:text-blue-300 dark:hover:bg-blue-900/20' }}">
                            <span class="font-mono font-bold">{{ $kodeKelas !== '' ? $kodeKelas : '-' }}</span>
                            <span class="{{ $kelasAktif ? 'text-white/80' : 'text-muted dark:text-gray-400' }}">{{ $rekapKelas['ruang'] }} · {{ $rekapKelas['tersedia'] }}/{{ $rekapKelas['kapasitas'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- ══ GALAT API ══ --}}
    @if ($aplicaresError)
        <div class="px-5 py-4 border-l-4 border-red-500 bg-red-50 dark:bg-red-900/20 shrink-0">
            <div class="text-sm font-semibold text-red-700 dark:text-red-300">Gagal menarik data dari Aplicares</div>
            <div class="mt-1 text-xs text-red-700 break-words dark:text-red-400">{{ $aplicaresError }}</div>
            <div class="mt-2 text-xs text-red-700 dark:text-red-400">Cek koneksi ke API BPJS / kredensial, lalu klik <strong>Tarik Ulang dari BPJS</strong>.</div>
        </div>
    @endif

    {{-- ══ TABEL: kiri Master Kamar RS (acuan) + mapping (bisa diubah di sini) · kanan Aplicares BPJS (API) ══ --}}
    <div class="flex-1 min-h-0 overflow-auto">
        <div wire:loading.flex wire:target="{{ $targetMuat }}" class="flex-col items-center justify-center h-full gap-2 py-16 text-sm text-muted-soft">
            <x-loading size="md" />
            Memuat data dari Aplicares…
        </div>
        <table class="ds-table ds-table-entri table-fixed" wire:loading.remove wire:target="{{ $targetMuat }}">
            {{-- Lebar tetap: kolom nama (Bangsal/Kamar & Ruang) berbagi sisa lebar sama rata supaya dua sisi sejajar --}}
            <colgroup>
                <col>
                <col class="w-32">
                <col class="w-20">
                <col class="w-48">
                <col>
                <col class="w-40">
                <col class="w-16">
                <col class="w-20">
                @if ($bolehUbah)
                    <col class="w-48">
                @endif
            </colgroup>
            <thead class="sticky top-0 z-10">
                <tr class="text-left">
                    <th colspan="4">Master Kamar RS (acuan)</th>
                    <th colspan="4" class="border-l border-hairline dark:border-gray-700">Aplicares BPJS</th>
                    @if ($bolehUbah)
                        <th></th>
                    @endif
                </tr>
                <tr class="text-left">
                    <th>Bangsal / Kamar</th>
                    <th>Kelas RS</th>
                    <th class="ds-c" title="Jumlah bed kamar di master kamar">Kap. RS</th>
                    <th>Mapping Aplicares</th>
                    <th class="border-l border-hairline dark:border-gray-700">Ruang</th>
                    <th>Kelas BPJS</th>
                    <th class="ds-c">Kap.</th>
                    <th class="ds-c" title="Angka dari BPJS — diperbarui lewat program Update TT">Tersedia</th>
                    @if ($bolehUbah)
                        <th>Aksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    @php
                        $aplicares = $row['aplicares'];
                        $kamar = $row['kamar'];
                        $status = $row['status'];
                    @endphp
                    <tr wire:key="pemetaan-aplicares-{{ $row['kunci'] }}" class="{{ $status !== '' ? $gayaStatus[$status]['baris'] : '' }}">
                        {{-- ── Kiri: Master Kamar RS (acuan) ── --}}
                        @if ($kamar)
                            <td>
                                <div class="text-xs text-muted dark:text-gray-400">{{ $kamar['namaBangsal'] !== '' ? $kamar['namaBangsal'] : '-' }}</div>
                                <div class="font-semibold text-ink dark:text-white">
                                    {{ $kamar['namaKamar'] }}
                                    <span class="ml-1 text-xs font-normal font-mono text-muted dark:text-gray-400">{{ $kamar['roomId'] }}</span>
                                    @unless ($kamar['aktif'])
                                        <x-badge variant="gray">Non Aktif</x-badge>
                                    @endunless
                                </div>
                                @if (!$kamar['aktif'] && $aplicares)
                                    <div class="mt-0.5 text-[11px] italic text-muted dark:text-gray-400">Non aktif di RS — hapus dari BPJS</div>
                                @endif
                            </td>
                            <td class="text-sm">{{ $kamar['kelasRs'] !== '' ? $kamar['kelasRs'] : '-' }}</td>
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $aplicares && $aplicares['kapasitas'] !== $kamar['jumlahBed']])>{{ $kamar['jumlahBed'] }}</span>
                            </td>
                            <td>
                                @if ($bolehUbah)
                                    <div class="w-full">
                                        <x-select-input wire:key="mapping-{{ $row['kunci'] }}-{{ $kamar['kodeKelasMapping'] }}"
                                            wire:change="simpanKodeAplicares('{{ $kamar['roomId'] }}', $event.target.value)"
                                            :error="$status === 'bedaKelas'">
                                            <option value="" @selected($kamar['kodeKelasMapping'] === '')>— Belum dipilih —</option>
                                            @if ($kamar['kodeKelasMapping'] !== '' && !isset($labelKelasAplicares[$kamar['kodeKelasMapping']]))
                                                <option value="{{ $kamar['kodeKelasMapping'] }}" selected>{{ $kamar['kodeKelasMapping'] }} (tak dikenal)</option>
                                            @endif
                                            @foreach ($labelKelasAplicares as $kodeKelas => $namaKelas)
                                                <option value="{{ $kodeKelas }}" @selected($kamar['kodeKelasMapping'] === $kodeKelas)>{{ $kodeKelas }} — {{ $namaKelas }}</option>
                                            @endforeach
                                        </x-select-input>
                                    </div>
                                @else
                                    <span class="font-mono text-sm">{{ $kamar['kodeKelasMapping'] !== '' ? $kamar['kodeKelasMapping'] : '-' }}</span>
                                @endif
                                @if ($status === 'bedaKelas')
                                    <div class="mt-1 text-[11px] text-violet-700 dark:text-violet-400">
                                        {{ $kamar['kodeKelasMapping'] === '' ? 'Mapping kosong' : 'Beda dengan kelas di BPJS' }} ({{ $aplicares['kodeKelas'] }})
                                    </div>
                                @endif
                            </td>
                        @else
                            <td colspan="4">
                                <span class="text-sm italic text-muted dark:text-gray-400">Kode ruang {{ $aplicares['kodeRuang'] }} tidak ada di master kamar RS — hapus dari BPJS</span>
                            </td>
                        @endif

                        {{-- ── Kanan: Aplicares BPJS ── --}}
                        @if ($aplicares)
                            <td class="border-l border-hairline dark:border-gray-700">
                                <div @class(['font-semibold', 'text-ink dark:text-white' => $status !== 'bedaNama', 'px-1 -mx-1 rounded bg-orange-100 text-orange-800 dark:bg-orange-900/40 dark:text-orange-300' => $status === 'bedaNama'])>{{ $aplicares['namaRuang'] !== '' ? $aplicares['namaRuang'] : '-' }}</div>
                                @if ($status === 'bedaNama')
                                    <div class="mt-0.5 text-[11px] text-orange-700 dark:text-orange-400">Di RS: {{ $kamar['namaRuangRs'] }}</div>
                                @endif
                                <div class="mt-0.5 text-xs font-mono text-muted dark:text-gray-400">{{ $aplicares['kodeRuang'] !== '' ? $aplicares['kodeRuang'] : '-' }}</div>
                            </td>
                            <td>
                                <span class="px-2 py-0.5 rounded-full text-xs font-mono bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300 whitespace-nowrap">
                                    {{ $aplicares['kodeKelas'] !== '' ? $aplicares['kodeKelas'] : '-' }}{{ isset($labelKelasAplicares[$aplicares['kodeKelas']]) ? ' — ' . $labelKelasAplicares[$aplicares['kodeKelas']] : '' }}
                                </span>
                            </td>
                            @php
                                $kapasitasBeda = $kamar && $aplicares['kapasitas'] !== $kamar['jumlahBed'];
                            @endphp
                            <td class="ds-c font-mono font-semibold">
                                <span @class(['px-1.5 py-0.5 rounded', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' => $kapasitasBeda])
                                    @if ($kapasitasBeda) title="Di BPJS {{ $aplicares['kapasitas'] }}, di RS {{ $kamar['jumlahBed'] }} bed" @endif>{{ $aplicares['kapasitas'] }}</span>
                            </td>
                            <td class="ds-c font-mono font-semibold">
                                <span class="text-success dark:text-emerald-400">{{ $aplicares['tersedia'] }}</span>
                            </td>
                        @else
                            <td colspan="4" class="border-l border-hairline dark:border-gray-700">
                                <span class="inline-flex items-center gap-1.5 text-sm font-semibold text-red-700 dark:text-red-400">
                                    <span class="inline-block w-2 h-2 bg-red-500 rounded-full"></span>
                                    Belum terdaftar di Aplicares
                                </span>
                            </td>
                        @endif

                        {{-- ── Aksi ke Aplicares ── --}}
                        @if ($bolehUbah)
                            <td>
                                @if ($aplicares)
                                    {{-- Hapus selalu di kiri (lurus satu kolom); Daftarkan Ulang / Samakan di kanannya sesuai status --}}
                                    <div class="flex flex-wrap items-center justify-start gap-1.5">
                                        <x-confirm-button variant="danger-soft"
                                            :action="'hapusKamarDariAplicares(\'' . $aplicares['kodeKelas'] . '\', \'' . $aplicares['kodeRuang'] . '\')'"
                                            title="Hapus dari Aplicares"
                                            :message="'Hapus ruangan ' . $aplicares['kodeRuang'] . ' (' . $aplicares['kodeKelas'] . ') dari Aplicares BPJS?'"
                                            confirmText="Ya, hapus" cancelText="Batal">
                                            <x-ikon nama="hapus" />
                                            Hapus
                                        </x-confirm-button>
                                        @if ($status === 'bedaKelas' && $this->alasanTakBisaDaftar($kamar) === '')
                                            <x-confirm-button variant="primary"
                                                :action="'daftarkanUlangAplicares(\'' . $aplicares['kodeKelas'] . '\', \'' . $kamar['roomId'] . '\')'"
                                                title="Daftarkan Ulang dengan Kelas RS"
                                                :message="'Ruang ' . $aplicares['kodeRuang'] . ' terdaftar di BPJS sebagai ' . $aplicares['kodeKelas'] . ', mapping RS ' . $kamar['kodeKelasMapping'] . ' (' . ($labelKelasAplicares[$kamar['kodeKelasMapping']] ?? '') . '). Hapus baris ' . $aplicares['kodeKelas'] . ' di BPJS lalu daftarkan sebagai ' . $kamar['kodeKelasMapping'] . '?'"
                                                confirmText="Ya, daftarkan ulang" cancelText="Batal">
                                                <x-ikon nama="kirim" />
                                                Daftarkan Ulang
                                            </x-confirm-button>
                                        @endif
                                        @if (in_array($status, ['selisih', 'bedaNama'], true))
                                            @php
                                                $perubahan = [];
                                                if ($aplicares['kapasitas'] !== $kamar['jumlahBed']) {
                                                    $perubahan[] = 'kapasitas ' . $aplicares['kapasitas'] . ' → ' . $kamar['jumlahBed'];
                                                }
                                                if ($this::normalNama($aplicares['namaRuang']) !== $this::normalNama($kamar['namaRuangRs'])) {
                                                    $perubahan[] = 'nama "' . $aplicares['namaRuang'] . '" → "' . $kamar['namaRuangRs'] . '"';
                                                }
                                            @endphp
                                            <x-confirm-button variant="secondary"
                                                :action="'samakanKapasitasAplicares(\'' . $aplicares['kodeKelas'] . '\', \'' . $aplicares['kodeRuang'] . '\')'"
                                                title="Samakan dengan RS"
                                                :message="'Samakan ruang ' . $aplicares['kodeRuang'] . ' di Aplicares dengan master kamar RS: ' . implode(', ', $perubahan) . '?'"
                                                confirmText="Ya, samakan" cancelText="Batal">
                                                <x-ikon nama="muat-ulang" />
                                                Samakan
                                            </x-confirm-button>
                                        @endif
                                    </div>
                                @elseif ($kamar)
                                    @php $alasanTakBisa = $this->alasanTakBisaDaftar($kamar); @endphp
                                    @if ($alasanTakBisa === '')
                                        <x-confirm-button variant="primary"
                                            :action="'daftarkanKeAplicares(\'' . $kamar['roomId'] . '\')'"
                                            title="Daftarkan ke Aplicares BPJS"
                                            :message="'Daftarkan ' . $kamar['namaBangsal'] . ' - ' . $kamar['namaKamar'] . ' ke Aplicares BPJS sebagai ' . $kamar['kodeKelasMapping'] . ' (' . ($labelKelasAplicares[$kamar['kodeKelasMapping']] ?? '') . '), kode ruang ' . $kamar['roomId'] . ', kapasitas ' . $kamar['jumlahBed'] . ' bed?'"
                                            confirmText="Ya, daftarkan" cancelText="Batal">
                                            <x-ikon nama="kirim" />
                                            Daftarkan ke BPJS
                                        </x-confirm-button>
                                    @else
                                        <span class="text-xs italic text-muted dark:text-gray-400">{{ $alasanTakBisa }}</span>
                                    @endif
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $bolehUbah ? 9 : 8 }}" class="px-6 py-16 text-center text-muted dark:text-gray-400">
                            @if (!$sudahTarikAplicares)
                                Memuat data dari Aplicares…
                            @elseif ($aplicaresError !== '')
                                Data belum bisa ditampilkan.
                            @elseif (empty($this->barisPemetaan))
                                Belum ada ruangan di Aplicares maupun kamar aktif di master.
                            @else
                                Tidak ada baris yang cocok dengan filter.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ══ KAKI ══ --}}
    @if ($sudahTarikAplicares && $aplicaresError === '')
        <div class="px-4 py-2 text-xs border-t bg-canvas border-hairline text-muted dark:bg-gray-900 dark:border-gray-700 dark:text-gray-400 shrink-0">
            Menampilkan {{ count($rows) }} dari {{ count($this->barisPemetaan) }} baris ·
            Mapping Aplicares tersimpan di master kamar begitu dipilih (belum dikirim ke BPJS).
        </div>
    @endif
</div>
