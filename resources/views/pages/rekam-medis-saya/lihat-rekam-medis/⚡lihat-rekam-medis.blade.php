<?php

use Livewire\Component;
use Livewire\WithPagination;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\AksesRekamMedisPasien;
use App\Support\OracleLob;
use App\Support\EresepJson;
use App\Support\HasilLab;
use App\Support\KategoriNilaiRujukanLab;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

/*
 * LIHAT REKAM MEDIS — halaman PUBLIK dari link yang disetujui Manager Medis
 * (/rekam-medis-saya/{token}). Aturan: App\Support\AksesRekamMedisPasien.
 *
 * Keadaan link dihitung ulang di SETIAP request (render & ganti halaman), tidak disimpan di
 * properti klien. No RM dibaca dari baris akses di server — klien tidak pernah mengirim No RM
 * atau nomor kunjungan, jadi tidak ada celah mengganti pasien/kunjungan.
 *
 * Tampilan ini SENGAJA terpisah dari rekam-medis-display internal (keputusan user 12/12/2026):
 * hanya baca, tanpa aksi petugas, isinya ringkasan per kunjungan.
 */
new #[Layout('layouts.app-fullscreen')] class extends Component {
    use WithPagination;

    #[Locked]
    public string $token = '';

    public string $tglLahirUlang = '';

    /*
     * Isi panel tampilan (hasil lab satu pemeriksaan / berkas radiologi). Boleh diubah klien: with()
     * selalu menyaring ulang ke No RM pemilik link, jadi nilai asing hanya menghasilkan panel kosong.
     */
    public string $checkupNoTampil = '';
    public array $berkasTampil = [];

    /**
     * Kunjungan yang isinya tampil di kanan (pola viewer SSRME): "RJ-123", "SEMUA", atau kosong =
     * terbaru. Boleh diubah klien: with() hanya menerima kunci yang ada di daftar kunjungan pemilik link.
     */
    public string $kunjunganTampil = '';

    /** Tab isi di kanan. Hanya tab aktif yang di-query di with(). */
    public string $tab = 'ringkasan';

    /** Periode daftar kunjungan, format yyyy-mm (kosong = semua). */
    public string $bulanAwal = '';
    public string $bulanAkhir = '';

    /** Jumlah kunjungan yang dirender di daftar kiri (pasien lama bisa punya ratusan). */
    public int $batasKunjungan = self::KUNJUNGAN_PER_MUAT;

    private const KUNJUNGAN_PER_MUAT = 20;

    private const TAB = [
        'ringkasan' => 'Ringkasan',
        'obat' => 'Obat',
        'laboratorium' => 'Laboratorium',
        'radiologi' => 'Radiologi',
        'akses' => 'Riwayat Akses',
    ];

    private const PENUNJANG_TERBARU = 20;

    /**
     * Diagnosis lintas kunjungan dibaca dari TABEL RELASIONAL (rstxn_*dtls), bukan CLOB EMR, dan
     * dibatasi sekian kunjungan terakhir — supaya tetap ringan. CLOB EMR hanya dibaca untuk kunjungan
     * terpilih, atau halaman aktif tab Obat pada "Semua Kunjungan" (5 per halaman).
     */
    private const KUNJUNGAN_TERAKHIR = 20;
    private const RIWAYAT_AKSES_TERAKHIR = 30;

    /** Salah ketik tgl lahir sebanyak ini → link DICABUT otomatis (permanen, bukan sekadar jeda). */
    private const BATAS_SALAH_TGL = 3;
    private const KUNJUNGAN_PER_HALAMAN = 5;

    public function mount(string $token): void
    {
        $this->token = preg_match('/^[0-9a-f]{64}$/', $token) ? $token : '';

        // Dicatat sekali per buka halaman (bukan tiap render) — tanda link bocor / ditebak.
        $rowAkses = $this->rowAkses();
        $kejadianLog = match ($this->keadaan($rowAkses)) {
            'KEDALUWARSA' => AksesRekamMedisPasien::LOG_LINK_KEDALUWARSA,
            'PERANGKAT_LAIN' => AksesRekamMedisPasien::LOG_LINK_PERANGKAT_LAIN,
            'TIDAK_VALID' => AksesRekamMedisPasien::LOG_LINK_TIDAK_DIKENAL,
            default => null,
        };
        if ($kejadianLog !== null) {
            AksesRekamMedisPasien::catatLog($kejadianLog, [
                'akses_no' => $rowAkses->akses_no ?? null,
                'reg_no' => $rowAkses->reg_no ?? null,
                'keterangan' => $rowAkses ? 'Status ' . $rowAkses->status : 'Token tidak ada di tabel',
            ]);
        }
    }

    protected function rules(): array
    {
        return [
            'tglLahirUlang' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (!AksesRekamMedisPasien::tanggalValid(AksesRekamMedisPasien::tanggalBergaris((string) $value))) {
                        $fail(':attribute harus 8 angka ddmmyyyy, contoh 31011980.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return ['tglLahirUlang.required' => ':attribute wajib diisi.'];
    }

    protected function validationAttributes(): array
    {
        return ['tglLahirUlang' => 'Tanggal lahir'];
    }

    private function rowAkses(): ?object
    {
        return AksesRekamMedisPasien::rowAksesDariToken($this->token);
    }

    /** TIDAK_VALID / SIAP_DIBUKA / AKTIF / PERANGKAT_LAIN / KEDALUWARSA — aturan di AksesRekamMedisPasien. */
    private function keadaan(?object $rowAkses): string
    {
        return AksesRekamMedisPasien::keadaanAkses($rowAkses);
    }

    public function bukaRekamMedis(): void
    {
        $rowAkses = $this->rowAkses();
        if ($this->keadaan($rowAkses) !== 'SIAP_DIBUKA') {
            return;
        }

        $this->tglLahirUlang = preg_replace('/\D+/', '', $this->tglLahirUlang);
        $this->validate();

        // Penghitung hidup selama umur link (24 jam); batasnya ditegakkan lewat status DICABUT di
        // tabel, jadi tetap berlaku walau cache dikosongkan saat deploy.
        $kunciPercobaan = 'akses-rekam-medis-pasien:buka:' . $rowAkses->akses_no;

        $tglLahirMaster = DB::table('rsmst_pasiens')
            ->where('reg_no', $rowAkses->reg_no)
            ->value(DB::raw("to_char(birth_date, 'dd/mm/yyyy')"));

        if ($tglLahirMaster === null || $tglLahirMaster !== AksesRekamMedisPasien::tanggalBergaris($this->tglLahirUlang)) {
            $percobaanKe = RateLimiter::hit($kunciPercobaan, AksesRekamMedisPasien::JAM_BATAS_LINK * 3600);
            AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_SALAH_TGL_LAHIR, [
                'akses_no' => $rowAkses->akses_no,
                'reg_no' => $rowAkses->reg_no,
                'keterangan' => 'Diketik ' . AksesRekamMedisPasien::tanggalBergaris($this->tglLahirUlang) . ' · salah ke-' . $percobaanKe . ' dari ' . self::BATAS_SALAH_TGL,
            ]);

            if ($percobaanKe >= self::BATAS_SALAH_TGL) {
                DB::table(AksesRekamMedisPasien::TABEL)
                    ->where('akses_no', $rowAkses->akses_no)
                    ->where('status', AksesRekamMedisPasien::STATUS_DISETUJUI)
                    ->update([
                        'status' => AksesRekamMedisPasien::STATUS_DICABUT,
                        'keterangan' => 'Dicabut otomatis: ' . self::BATAS_SALAH_TGL . '× salah tgl lahir saat membuka link',
                    ]);
                AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_BUKA_DIBATASI, [
                    'akses_no' => $rowAkses->akses_no,
                    'reg_no' => $rowAkses->reg_no,
                    'keterangan' => 'Link dicabut otomatis setelah ' . self::BATAS_SALAH_TGL . '× salah tgl lahir',
                ]);
                RateLimiter::clear($kunciPercobaan);
                return;
            }

            $this->addError('tglLahirUlang', 'Tanggal lahir tidak sesuai. Sisa percobaan: ' . (self::BATAS_SALAH_TGL - $percobaanKe) . '.');
            return;
        }

        $kunciSesi = bin2hex(random_bytes(32));
        $sekarang = AksesRekamMedisPasien::sekarang();

        // Bersyarat status + batas waktu: dua klik/perangkat bersamaan → hanya satu yang menang.
        $jumlahDiubah = DB::table(AksesRekamMedisPasien::TABEL)
            ->where('akses_no', $rowAkses->akses_no)
            ->where('status', AksesRekamMedisPasien::STATUS_DISETUJUI)
            ->where('token_batas_date', '>', $sekarang)
            ->update([
                'status' => AksesRekamMedisPasien::STATUS_DIBUKA,
                'buka_date' => $sekarang,
                'buka_batas_date' => $sekarang->copy()->addMinutes(AksesRekamMedisPasien::MENIT_AKTIF),
                'buka_sesi_hash' => AksesRekamMedisPasien::hash($kunciSesi),
                'buka_ip' => AksesRekamMedisPasien::potong(request()->ip(), 45),
                'buka_ua' => AksesRekamMedisPasien::potong(request()->userAgent(), 300),
            ]);

        if ($jumlahDiubah === 1) {
            session()->put(AksesRekamMedisPasien::KUNCI_SESI . '.' . $rowAkses->akses_no, $kunciSesi);
            RateLimiter::clear($kunciPercobaan);
            AksesRekamMedisPasien::catatLog(AksesRekamMedisPasien::LOG_DIBUKA, [
                'akses_no' => $rowAkses->akses_no,
                'reg_no' => $rowAkses->reg_no,
                'keterangan' => 'Aktif ' . AksesRekamMedisPasien::MENIT_AKTIF . ' menit',
            ]);
        }

        $this->reset('tglLahirUlang');
        $this->resetPage();
    }

    /** Ringkasan satu kunjungan dari JSON EMR — hanya field yang ditampilkan ke pasien (acuan: section Resume Medis SATUSEHAT). */
    private function ringkasanKunjungan(string $layanan, array $dataDaftar): array
    {
        $diagnosisList = collect($dataDaftar['diagnosis'] ?? [])
            ->filter(fn($diagnosis) => is_array($diagnosis))
            ->map(fn($diagnosis) => [
                'kode' => (string) ($diagnosis['icdX'] ?? ($diagnosis['diagId'] ?? '')),
                'nama' => (string) ($diagnosis['diagDesc'] ?? ''),
            ])
            ->values()
            ->all();

        $tindakanList = collect($dataDaftar['procedure'] ?? [])
            ->filter(fn($tindakan) => is_array($tindakan) && filled($tindakan['procedureDesc'] ?? ''))
            ->map(fn($tindakan) => trim((string) $tindakan['procedureDesc']))
            ->unique()
            ->values()
            ->all();

        $resumeMedis = '';
        if ($layanan === 'RI') {
            $resumeHtml = (string) data_get($dataDaftar, 'resumeMedis', '');
            $resumeHtml = preg_replace('#<\s*br\s*/{0,1}>|</\s*(p|div|li|h[1-6]|tr)\s*>#i', "\n", $resumeHtml);
            $resumeMedis = trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($resumeHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        $alergi = trim((string) data_get($dataDaftar, 'anamnesa.alergi.alergi', ''));
        if ($alergi === '' && data_get($dataDaftar, 'anamnesa.alergi.adaAlergi') === 'Tidak') {
            $alergi = 'Tidak ada';
        }

        $tindakLanjut = trim((string) data_get($dataDaftar, 'perencanaan.tindakLanjut.tindakLanjut', ''));
        $keteranganTindakLanjut = trim((string) data_get($dataDaftar, 'perencanaan.tindakLanjut.keteranganTindakLanjut', ''));

        return [
            'keluhanUtama' => trim((string) data_get($dataDaftar, 'anamnesa.keluhanUtama.keluhanUtama', '')),
            'alergi' => $alergi,
            'tandaVitalList' => $this->tandaVital($dataDaftar),
            'diagnosisList' => $diagnosisList,
            'diagnosisFreeText' => trim((string) ($dataDaftar['diagnosisFreeText'] ?? '')),
            'tindakanList' => $tindakanList,
            'terapi' => $layanan === 'RI' ? '' : trim((string) data_get($dataDaftar, 'perencanaan.terapi.terapi', '')),
            'tindakLanjut' => trim($tindakLanjut . ($keteranganTindakLanjut !== '' && $keteranganTindakLanjut !== $tindakLanjut ? ' — ' . $keteranganTindakLanjut : '')),
            'tglPulang' => $layanan === 'RI' ? trim((string) data_get($dataDaftar, 'perencanaan.tindakLanjut.tglPulang', '')) : '',
            'resumeMedis' => $resumeMedis,
        ];
    }

    /** Tanda vital & antropometri yang terisi: [label => nilai bersatuan]. */
    private function tandaVital(array $dataDaftar): array
    {
        // Angka 0 = form tidak diisi (BB/TB 0 kg/cm muncul di data nyata), diperlakukan kosong.
        $nilai = function (string $jalur) use ($dataDaftar) {
            $teks = trim((string) data_get($dataDaftar, $jalur, ''));

            return is_numeric($teks) && (float) $teks == 0.0 ? '' : $teks;
        };

        $sistolik = $nilai('pemeriksaan.tandaVital.sistolik');
        $diastolik = $nilai('pemeriksaan.tandaVital.distolik');

        return array_filter([
            'Tekanan Darah' => $sistolik !== '' && $diastolik !== '' ? $sistolik . '/' . $diastolik . ' mmHg' : '',
            'Nadi' => $nilai('pemeriksaan.tandaVital.frekuensiNadi') !== '' ? $nilai('pemeriksaan.tandaVital.frekuensiNadi') . ' x/menit' : '',
            'Napas' => $nilai('pemeriksaan.tandaVital.frekuensiNafas') !== '' ? $nilai('pemeriksaan.tandaVital.frekuensiNafas') . ' x/menit' : '',
            'Suhu' => $nilai('pemeriksaan.tandaVital.suhu') !== '' ? $nilai('pemeriksaan.tandaVital.suhu') . ' °C' : '',
            'SpO2' => $nilai('pemeriksaan.tandaVital.spo') !== '' ? $nilai('pemeriksaan.tandaVital.spo') . ' %' : '',
            'Berat Badan' => $nilai('pemeriksaan.nutrisi.bb') !== '' ? $nilai('pemeriksaan.nutrisi.bb') . ' kg' : '',
            'Tinggi Badan' => $nilai('pemeriksaan.nutrisi.tb') !== '' ? $nilai('pemeriksaan.nutrisi.tb') . ' cm' : '',
        ], fn($teks) => $teks !== '');
    }

    /** JSON EMR kunjungan yang diminta saja (OracleLob::readMany) → [layanan-nomor => array]. */
    private function dataDaftar(iterable $kunjunganList): array
    {
        $sumberJson = [
            'RJ' => ['rstxn_rjhdrs', 'rj_no', 'datadaftarpolirj_json'],
            'UGD' => ['rstxn_ugdhdrs', 'rj_no', 'datadaftarugd_json'],
            'RI' => ['rstxn_rihdrs', 'rihdr_no', 'datadaftarri_json'],
        ];

        $dataPerKunjungan = [];
        foreach ($sumberJson as $layanan => [$tabel, $kolomKunci, $kolomJson]) {
            $nomorList = collect($kunjunganList)->where('layanan_status', $layanan)->pluck('txn_no')->all();
            if (empty($nomorList)) {
                continue;
            }

            foreach (OracleLob::readMany($tabel, $kolomKunci, $nomorList, $kolomJson) as $nomor => $json) {
                $dataDaftar = json_decode($json ?: '[]', true);
                $dataPerKunjungan[$layanan . '-' . $nomor] = is_array($dataDaftar) ? $dataDaftar : [];
            }
        }

        return $dataPerKunjungan;
    }

    /**
     * E-resep DOKTER per kunjungan (keputusan user 12/12: bukan obat yang diproses apotek).
     * RJ/UGD satu lembar, RI bisa banyak lembar — diseragamkan EresepJson::lembar().
     *
     * @param array<string, array> $dataPerKunjungan [layanan-nomor => JSON EMR]
     */
    private function susunEresep(array $dataPerKunjungan): array
    {
        $eresepPerKunjungan = [];
        foreach ($dataPerKunjungan as $kunci => $dataDaftar) {
            $lembarList = [];
            foreach (EresepJson::lembar($dataDaftar) as $lembar) {
                $nonRacikanList = collect($lembar['nonRacikan'])
                    ->filter(fn($obat) => filled($obat['productName'] ?? ''))
                    ->map(fn($obat) => [
                        'nama' => trim((string) $obat['productName']),
                        'jumlah' => trim((string) ($obat['qty'] ?? '')),
                        'aturanPakai' => $this->aturanPakai($obat),
                    ])
                    ->values()
                    ->all();

                $racikanList = [];
                foreach ($lembar['racikan'] as $noRacikan => $bahanList) {
                    // Jumlah, takar & signa racikan ditulis di baris bahan yang ber-qty (pola cetak e-resep).
                    $barisInduk = collect($bahanList)->first(fn($bahan) => filled($bahan['qty'] ?? '')) ?? [];
                    $racikanList[] = [
                        'nomor' => (string) $noRacikan,
                        'bahanList' => collect($bahanList)
                            ->filter(fn($bahan) => filled($bahan['productName'] ?? ''))
                            ->map(fn($bahan) => trim(trim((string) $bahan['productName']) . (filled($bahan['dosis'] ?? '') ? ' — ' . trim((string) $bahan['dosis']) : '')))
                            ->values()
                            ->all(),
                        'jumlah' => trim(trim((string) ($barisInduk['qty'] ?? '')) . ' ' . trim((string) ($barisInduk['takar'] ?? ''))),
                        'aturanPakai' => trim(trim((string) ($barisInduk['catatanKhusus'] ?? '')) . (filled($barisInduk['catatan'] ?? '') ? ' (' . trim((string) $barisInduk['catatan']) . ')' : '')),
                    ];
                }

                if (!empty($nonRacikanList) || !empty($racikanList)) {
                    $lembarList[] = [
                        'tglResep' => trim((string) ($lembar['resepDate'] ?? '')),
                        'nonRacikanList' => $nonRacikanList,
                        'racikanList' => $racikanList,
                    ];
                }
            }

            $eresepPerKunjungan[$kunci] = $lembarList;
        }

        return $eresepPerKunjungan;
    }

    /** Signa non-racikan "S 2dd1" dibaca pasien sebagai "2 x sehari, 1 Tablet" + catatan khusus. */
    private function aturanPakai(array $obat): string
    {
        $kaliSehari = trim((string) ($obat['signaX'] ?? ''));
        $takaran = trim((string) ($obat['signaHari'] ?? ''));
        $catatanKhusus = trim((string) ($obat['catatanKhusus'] ?? ''));

        $aturan = $kaliSehari !== '' && $takaran !== ''
            ? $kaliSehari . ' x sehari, ' . $takaran . ' ' . trim((string) ($obat['takar'] ?? ''))
            : '';

        return trim(trim($aturan) . ($catatanKhusus !== '' ? ($aturan !== '' ? ' · ' : '') . $catatanKhusus : ''));
    }

    /**
     * Item hasil lab pasien — HANYA pemeriksaan berstatus 'H' (Selesai/divalidasi) dan item yang
     * sudah berhasil; yang masih proses tidak ditampilkan ke pasien. Status Tinggi/Rendah dari
     * lab_result_status (rentang normal), sama dengan display RM; ambang kritis tidak ditampilkan.
     */
    private function queryHasilLab(string $regNo)
    {
        return DB::table('lbtxn_checkuphdrs as hd')
            ->join('lbtxn_checkupdtls as dt', 'dt.checkup_no', '=', 'hd.checkup_no')
            ->join('lbmst_clabitems as it', 'it.clabitem_id', '=', 'dt.clabitem_id')
            ->join('lbmst_clabs as kl', 'kl.clab_id', '=', 'it.clab_id')
            ->join('rsmst_pasiens as ps', 'ps.reg_no', '=', 'hd.reg_no')
            ->select(
                'hd.checkup_no', 'hd.status_rjri', 'hd.ref_no', 'kl.clab_desc', 'kl.app_seq', 'it.item_seq',
                'it.clabitem_id', 'it.clabitem_desc', 'dt.lab_result', 'dt.lab_result_status',
                'it.unit_desc', 'it.unit_convert', 'it.lowhigh_status', 'it.normal_m', 'it.normal_f',
                'it.low_limit_m', 'it.low_limit_f', 'it.high_limit_m', 'it.high_limit_f', 'ps.sex',
                DB::raw("to_char(hd.checkup_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"),
            )
            ->where('hd.reg_no', $regNo)
            ->where('hd.checkup_status', 'H')
            ->whereRaw("nvl(it.hidden_status, 'N') = 'N'")
            ->whereNotNull('dt.lab_result');
    }

    private function barisHasilLab(object $row): array
    {
        $perempuan = strtoupper((string) $row->sex) === 'P';
        $status = strtoupper(trim((string) $row->lab_result_status));

        $keterangan = match (true) {
            ($row->lowhigh_status ?? '') === KategoriNilaiRujukanLab::JENIS => KategoriNilaiRujukanLab::labelHasil((string) $row->clabitem_id, (string) $row->lab_result),
            in_array($status, ['H', 'HH', 'HIGH'], true) => 'Tinggi',
            in_array($status, ['L', 'LL', 'LOW'], true) => 'Rendah',
            $status === 'R' => 'Abnormal',
            $status === 'B' => 'Borderline',
            default => '',
        };

        return [
            'kelompok' => trim((string) $row->clab_desc),
            'tglPeriksa' => $row->tgl_periksa,
            'pemeriksaan' => ltrim(trim((string) $row->clabitem_desc), '*'),
            'hasil' => trim(HasilLab::teksTampil($row->lab_result, $row->unit_convert, $row->lowhigh_status) . ' ' . $row->unit_desc),
            'nilaiRujukan' => $this->nilaiRujukanLab($row, $perempuan),
            'keterangan' => $keterangan,
            'diLuarNormal' => in_array($keterangan, ['Tinggi', 'Rendah', 'Abnormal'], true),
        ];
    }

    private function nilaiRujukanLab(object $row, bool $perempuan): string
    {
        $batasBawah = (string) ($perempuan ? $row->low_limit_f : $row->low_limit_m);
        $batasAtas = (string) ($perempuan ? $row->high_limit_f : $row->high_limit_m);
        $satuan = (string) $row->unit_desc;

        if (($row->lowhigh_status ?? '') === 'Y' && ($batasBawah !== '' || $batasAtas !== '')) {
            $tampil = fn(string $batas) => HasilLab::teksTampil($batas, $row->unit_convert, $row->lowhigh_status);

            return trim(match (true) {
                $batasBawah !== '' && $batasAtas !== '' => $tampil($batasBawah) . ' – ' . $tampil($batasAtas),
                $batasBawah === '' => '< ' . $tampil($batasAtas),
                default => '> ' . $tampil($batasBawah),
            } . ' ' . $satuan);
        }

        $teks = trim((string) ($perempuan ? $row->normal_f : $row->normal_m));

        return $teks !== '' ? trim($teks . ' ' . $satuan) : '-';
    }

    /** Pemeriksaan radiologi satu kunjungan: nama pemeriksaan + apakah hasil bacaan sudah ada. */
    private function radiologiKunjungan(object $kunjungan, string $regNo): array
    {
        return $this->queryRadiologi($regNo)
            ->where('rad_rjri', $kunjungan->layanan_status)
            ->where('txn_no', $kunjungan->txn_no)
            ->orderBy('rad_date')
            ->get()
            ->map(fn($row) => $this->barisRadiologi($row))
            ->all();
    }

    /** Radiologi lintas kunjungan: PENUNJANG_TERBARU terbaru pada periode yang dipilih. */
    private function radiologiTerbaru(string $regNo): array
    {
        return $this->saringPeriode($this->queryRadiologi($regNo), 'rad_date')
            ->orderByDesc('rad_date')
            ->limit(self::PENUNJANG_TERBARU)
            ->get()
            ->map(fn($row) => $this->barisRadiologi($row))
            ->all();
    }

    private function queryRadiologi(string $regNo)
    {
        return DB::table('rsview_rads')
            ->select('rad_rjri', 'txn_no', 'txn_no_dtl', 'rad_desc', 'rad_upload_pdf', 'rad_upload_pdf_foto', DB::raw("to_char(rad_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"))
            ->where('reg_no', $regNo);
    }

    private function barisRadiologi(object $row): array
    {
        return [
            'layanan' => (string) $row->rad_rjri,
            'txnNoDtl' => (string) $row->txn_no_dtl,
            'pemeriksaan' => trim((string) $row->rad_desc),
            'tglPeriksa' => $row->tgl_periksa,
            'hasilAda' => filled($row->rad_upload_pdf),
            'fotoAda' => filled($row->rad_upload_pdf_foto),
        ];
    }

    /** Pemeriksaan lab Selesai (H) yang sudah berhasil. */
    private function queryPemeriksaanLab(string $regNo)
    {
        return DB::table('lbtxn_checkuphdrs as hd')
            ->where('hd.reg_no', $regNo)
            ->where('hd.checkup_status', 'H')
            ->whereExists(fn($subQuery) => $subQuery->select(DB::raw(1))->from('lbtxn_checkupdtls as dt')
                ->whereColumn('dt.checkup_no', 'hd.checkup_no')->whereNotNull('dt.lab_result'));
    }

    /** Lab satu kunjungan. */
    private function pemeriksaanLabKunjungan(object $kunjungan, string $regNo): array
    {
        return $this->daftarPemeriksaanLab($this->queryPemeriksaanLab($regNo)
            ->where('hd.status_rjri', $kunjungan->layanan_status)
            ->where('hd.ref_no', $kunjungan->txn_no));
    }

    /** Lab lintas kunjungan: PENUNJANG_TERBARU terbaru pada periode yang dipilih. */
    private function pemeriksaanLabTerbaru(string $regNo): array
    {
        return $this->daftarPemeriksaanLab(
            $this->saringPeriode($this->queryPemeriksaanLab($regNo), 'hd.checkup_date')->limit(self::PENUNJANG_TERBARU)
        );
    }

    /** Baris daftar lab (tanggal + kelompok pemeriksaan); hasilnya dibuka lewat lihatHasilLab(). */
    private function daftarPemeriksaanLab($query): array
    {
        $labList = $query
            ->select('hd.checkup_no', DB::raw("to_char(hd.checkup_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"))
            ->orderByDesc('hd.checkup_date')
            ->get();

        $kelompokPerPemeriksaan = $labList->isEmpty() ? collect() : DB::table('lbtxn_checkupdtls as dt')
            ->join('lbmst_clabitems as it', 'it.clabitem_id', '=', 'dt.clabitem_id')
            ->join('lbmst_clabs as kl', 'kl.clab_id', '=', 'it.clab_id')
            ->whereIn('dt.checkup_no', $labList->pluck('checkup_no')->all())
            ->whereNotNull('dt.lab_result')
            ->select('dt.checkup_no', 'kl.clab_desc')
            ->distinct()
            ->get()
            ->groupBy('checkup_no')
            ->map(fn($kelompokList) => $kelompokList->pluck('clab_desc')->map(fn($nama) => trim((string) $nama))->implode(', '));

        return $labList->map(fn($row) => [
            'checkupNo' => (string) $row->checkup_no,
            'tglPeriksa' => $row->tgl_periksa,
            'kelompok' => (string) ($kelompokPerPemeriksaan[$row->checkup_no] ?? ''),
        ])->all();
    }

    /**
     * Semua kunjungan pasien (tanpa CLOB), terbaru di atas. Dasar daftar kiri
     * sekaligus penyaring kunjungan terpilih: kunci dari klien hanya dipakai bila ada di daftar ini.
     */
    private function semuaKunjunganPasien(string $regNo)
    {
        return DB::table('rsview_ermstatus')
            ->select('txn_no', 'layanan_status', 'poli', DB::raw("to_char(txn_date, 'yyyy-mm-dd hh24:mi') as tgl_urut"))
            ->where('reg_no', $regNo)
            ->whereNotNull('txn_date')
            ->whereIn('layanan_status', ['RJ', 'UGD', 'RI'])
            ->orderByDesc('txn_date')
            ->orderByDesc('txn_no')
            ->get()
            ->each(function ($row) {
                $tglKunjungan = Carbon::parse($row->tgl_urut)->locale('id');
                $row->bulan = $tglKunjungan->format('Y-m');
                $row->label_bulan = $tglKunjungan->translatedFormat('M Y');
                $row->label_tanggal = $tglKunjungan->translatedFormat('d M Y');
                $row->jam_kunjungan = $tglKunjungan->format('H:i');
            });
    }

    /** Batas periode [awal, akhir] berformat yyyy-mm; kosong = tanpa batas, terbalik = ditukar. */
    private function periode(): array
    {
        $bulanValid = fn(string $bulan) => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan) ? $bulan : '';
        $awal = $bulanValid($this->bulanAwal);
        $akhir = $bulanValid($this->bulanAkhir);

        return $awal !== '' && $akhir !== '' && $awal > $akhir ? [$akhir, $awal] : [$awal, $akhir];
    }

    /** Saring query penunjang "Semua Kunjungan" ke periode yang dipilih. */
    private function saringPeriode($query, string $kolomTanggal)
    {
        [$awal, $akhir] = $this->periode();

        return $query
            ->when($awal !== '', fn($subQuery) => $subQuery->whereRaw("{$kolomTanggal} >= to_date(?, 'yyyy-mm')", [$awal]))
            ->when($akhir !== '', fn($subQuery) => $subQuery->whereRaw("{$kolomTanggal} < add_months(to_date(?, 'yyyy-mm'), 1)", [$akhir]));
    }

    public function pilihKunjungan(string $kunci): void
    {
        $this->kunjunganTampil = $kunci;
        $this->resetPage();
    }

    public function pilihTab(string $tab): void
    {
        if (!array_key_exists($tab, self::TAB)) {
            return;
        }

        $this->tab = $tab;
        $this->resetPage();
    }

    public function tampilkanLebihBanyak(): void
    {
        $this->batasKunjungan += self::KUNJUNGAN_PER_MUAT;
    }

    public function updatedBulanAwal(): void
    {
        $this->terapkanPeriode();
    }

    public function updatedBulanAkhir(): void
    {
        $this->terapkanPeriode();
    }

    public function resetPeriode(): void
    {
        $this->reset(['bulanAwal', 'bulanAkhir']);
        $this->terapkanPeriode();
    }

    /** Periode berubah → kembali ke kunjungan terbaru periode itu; "Semua Kunjungan" dipertahankan. */
    private function terapkanPeriode(): void
    {
        if ($this->kunjunganTampil !== 'SEMUA') {
            $this->kunjunganTampil = '';
        }
        $this->reset('batasKunjungan');
        $this->resetPage();
    }

    /** Diagnosis ICD-10 per kunjungan dari tabel detail relasional (dual-write EMR), N kunjungan terakhir. */
    private function riwayatDiagnosis($kunjunganList): array
    {
        $tabelDetail = ['RJ' => ['rstxn_rjdtls', 'rj_no'], 'UGD' => ['rstxn_ugddtls', 'rj_no'], 'RI' => ['rstxn_ridtls', 'rihdr_no']];

        $diagnosisPerKunjungan = [];
        foreach ($tabelDetail as $layanan => [$tabel, $kolomKunci]) {
            $nomorList = $kunjunganList->where('layanan_status', $layanan)->pluck('txn_no')->all();
            if (empty($nomorList)) {
                continue;
            }

            $rows = DB::table($tabel . ' as dtl')
                ->join('rsmst_mstdiags as md', 'md.diag_id', '=', 'dtl.diag_id')
                ->whereIn('dtl.' . $kolomKunci, $nomorList)
                ->select('dtl.' . $kolomKunci . ' as nomor', 'md.icdx', 'md.diag_desc')
                ->distinct()
                ->get();
            foreach ($rows as $row) {
                $diagnosisPerKunjungan[$layanan . '-' . $row->nomor][] = ['kode' => trim((string) $row->icdx), 'nama' => trim((string) $row->diag_desc)];
            }
        }

        return $this->susunPerKunjungan($kunjunganList, $diagnosisPerKunjungan);
    }

    /** Gabungkan isi per kunjungan dengan identitas kunjungannya; kunjungan tanpa isi dilewati. */
    private function susunPerKunjungan($kunjunganList, array $isiPerKunjungan): array
    {
        return $kunjunganList
            ->map(fn($kunjungan) => [
                'kunci' => $kunjungan->layanan_status . '-' . $kunjungan->txn_no,
                'layanan' => $kunjungan->layanan_status,
                'labelTanggal' => $kunjungan->label_tanggal,
                'poli' => $kunjungan->poli,
                'isiList' => $isiPerKunjungan[$kunjungan->layanan_status . '-' . $kunjungan->txn_no] ?? [],
            ])
            ->filter(fn($kunjungan) => !empty($kunjungan['isiList']))
            ->values()
            ->all();
    }

    /** Riwayat akses fitur ini untuk pasien (pola SSRME: pasien tahu kapan rekam medisnya dibuka). */
    private function riwayatAkses(string $regNo): array
    {
        if (!AksesRekamMedisPasien::logTerpasang()) {
            return [];
        }

        return DB::table(AksesRekamMedisPasien::TABEL_LOG)
            ->select('kejadian', DB::raw("to_char(log_date, 'dd/mm/yyyy hh24:mi:ss') as tgl_kejadian"))
            ->where('reg_no', $regNo)
            ->whereIn('kejadian', array_keys(AksesRekamMedisPasien::LOG_UNTUK_PASIEN))
            ->orderByDesc('log_date')
            ->limit(self::RIWAYAT_AKSES_TERAKHIR)
            ->get()
            ->map(fn($row) => [
                'tgl' => $row->tgl_kejadian,
                'kejadian' => AksesRekamMedisPasien::LOG_UNTUK_PASIEN[$row->kejadian] ?? $row->kejadian,
                'peringatan' => in_array($row->kejadian, AksesRekamMedisPasien::LOG_MENCURIGAKAN, true),
            ])
            ->all();
    }

    public function lihatHasilLab(string $checkupNo): void
    {
        $this->berkasTampil = [];
        $this->checkupNoTampil = ctype_digit($checkupNo) ? $checkupNo : '';
        $this->dispatch('open-modal', name: 'tampilan-penunjang');
    }

    public function lihatBerkas(string $layanan, string $txnNoDtl, string $jenis): void
    {
        $this->checkupNoTampil = '';
        $this->berkasTampil = ['layanan' => $layanan, 'txnNoDtl' => $txnNoDtl, 'jenis' => $jenis];
        $this->dispatch('open-modal', name: 'tampilan-penunjang');
    }

    public function tutupTampilan(): void
    {
        $this->reset(['checkupNoTampil', 'berkasTampil']);
        $this->dispatch('close-modal', name: 'tampilan-penunjang');
    }

    /** Isi panel tampilan — selalu disaring ke No RM pemilik link. */
    private function panelTampil(string $regNo): ?array
    {
        if ($this->checkupNoTampil !== '') {
            $hasilList = $this->queryHasilLab($regNo)
                ->where('hd.checkup_no', $this->checkupNoTampil)
                ->orderBy('kl.app_seq')->orderBy('it.item_seq')
                ->get()
                ->map(fn($row) => $this->barisHasilLab($row))
                ->all();

            return empty($hasilList) ? null : [
                'jenis' => 'lab',
                'judul' => 'Hasil Laboratorium · ' . $hasilList[0]['tglPeriksa'],
                'hasilList' => $hasilList,
            ];
        }

        if (!empty($this->berkasTampil)) {
            $layanan = (string) ($this->berkasTampil['layanan'] ?? '');
            $txnNoDtl = (string) ($this->berkasTampil['txnNoDtl'] ?? '');
            $jenis = (string) ($this->berkasTampil['jenis'] ?? '');
            $berkas = AksesRekamMedisPasien::berkasRadiologi($regNo, $layanan, $txnNoDtl, $jenis);

            return $berkas === null ? ['jenis' => 'tidak-ada', 'judul' => 'Berkas tidak ditemukan'] : [
                'jenis' => $berkas['gambar'] ? 'gambar' : 'pdf',
                'judul' => ($jenis === 'foto' ? 'Foto' : 'Hasil Bacaan') . ' · ' . $berkas['pemeriksaan'],
                'namaFile' => $berkas['namaFile'],
                'url' => route('rekam-medis-saya.berkas', ['token' => $this->token, 'layanan' => $layanan, 'txnNoDtl' => $txnNoDtl, 'jenis' => $jenis]),
            ];
        }

        return null;
    }

    public function with(): array
    {
        $rowAkses = $this->rowAkses();
        $keadaan = $this->keadaan($rowAkses);

        if ($keadaan !== 'AKTIF') {
            return ['keadaan' => $keadaan];
        }

        $regNo = (string) $rowAkses->reg_no;
        $tab = array_key_exists($this->tab, self::TAB) ? $this->tab : 'ringkasan';

        $pasien = DB::table('rsmst_pasiens')
            ->select('reg_no', 'reg_name', DB::raw("to_char(birth_date, 'dd/mm/yyyy') as tgl_lahir"))
            ->where('reg_no', $regNo)
            ->first();

        $semuaList = $this->semuaKunjunganPasien($regNo);
        [$bulanAwal, $bulanAkhir] = $this->periode();
        $kunjunganList = $semuaList
            ->filter(fn($row) => ($bulanAwal === '' || $row->bulan >= $bulanAwal) && ($bulanAkhir === '' || $row->bulan <= $bulanAkhir))
            ->values();

        // Kunci kiriman klien dicocokkan ke daftar milik pasien ini; tidak ditemukan → kunjungan terbaru.
        $kunjunganAktif = $this->kunjunganTampil === 'SEMUA'
            ? null
            : $kunjunganList->first(fn($row) => $row->layanan_status . '-' . $row->txn_no === $this->kunjunganTampil) ?? $kunjunganList->first();

        $data = [
            'keadaan' => $keadaan,
            'tabAktif' => $tab,
            'tabList' => self::TAB,
            'namaTersamar' => AksesRekamMedisPasien::samarkanNama($pasien->reg_name ?? ''),
            'pasien' => $pasien,
            'panelTampil' => $this->panelTampil($regNo),
            'sisaDetik' => max(0, (int) AksesRekamMedisPasien::sekarang()->diffInSeconds(Carbon::parse($rowAkses->buka_batas_date, config('app.timezone')), false)),
            'bulanList' => $semuaList->pluck('label_bulan', 'bulan')->all(),
            'jumlahKunjungan' => $kunjunganList->count(),
            'kunjunganList' => $kunjunganList->take(max(self::KUNJUNGAN_PER_MUAT, $this->batasKunjungan)),
            'kunjunganAktif' => $kunjunganAktif,
            'semuaKunjungan' => $kunjunganAktif === null,
        ];

        if ($tab === 'akses') {
            $data['riwayatAksesList'] = $this->riwayatAkses($regNo);
        }

        return $data + ($kunjunganAktif === null
            ? $this->isiSemuaKunjungan($tab, $regNo, $kunjunganList)
            : $this->isiKunjungan($tab, $regNo, $kunjunganAktif));
    }

    /** Isi tab untuk SATU kunjungan terpilih; CLOB EMR hanya dibaca untuk kunjungan itu. */
    private function isiKunjungan(string $tab, string $regNo, object $kunjungan): array
    {
        $kunci = $kunjungan->layanan_status . '-' . $kunjungan->txn_no;

        return match ($tab) {
            'ringkasan' => ['ringkasan' => $this->ringkasanKunjungan($kunjungan->layanan_status, $this->dataDaftar([$kunjungan])[$kunci] ?? [])],
            'obat' => ['kunjunganObatList' => collect([$kunjungan]), 'eresepPerKunjungan' => $this->susunEresep($this->dataDaftar([$kunjungan]))],
            'laboratorium' => ['pemeriksaanLabList' => $this->pemeriksaanLabKunjungan($kunjungan, $regNo)],
            'radiologi' => ['radiologiList' => $this->radiologiKunjungan($kunjungan, $regNo)],
            default => [],
        };
    }

    /** Isi tab lintas kunjungan ("Semua Kunjungan"), mengikuti periode yang dipilih. */
    private function isiSemuaKunjungan(string $tab, string $regNo, $kunjunganList): array
    {
        if ($tab === 'obat') {
            $halaman = max(1, (int) $this->getPage());
            $halamanList = $kunjunganList->forPage($halaman, self::KUNJUNGAN_PER_HALAMAN)->values();

            return [
                'kunjunganObatList' => new LengthAwarePaginator($halamanList, $kunjunganList->count(), self::KUNJUNGAN_PER_HALAMAN, $halaman),
                'eresepPerKunjungan' => $this->susunEresep($this->dataDaftar($halamanList)),
            ];
        }

        return match ($tab) {
            'ringkasan' => [
                'riwayatDiagnosisList' => $this->riwayatDiagnosis($kunjunganList->take(self::KUNJUNGAN_TERAKHIR)),
                'batasDiagnosis' => self::KUNJUNGAN_TERAKHIR,
                'jumlahLab' => $this->saringPeriode($this->queryPemeriksaanLab($regNo), 'hd.checkup_date')->count(),
                'jumlahRadiologi' => $this->saringPeriode(DB::table('rsview_rads')->where('reg_no', $regNo), 'rad_date')->count(),
            ],
            'laboratorium' => ['pemeriksaanLabList' => $this->pemeriksaanLabTerbaru($regNo)],
            'radiologi' => ['radiologiList' => $this->radiologiTerbaru($regNo)],
            default => [],
        };
    }
};
?>

<div class="relative min-h-screen bg-surface-soft">
    <div class="w-full px-4 py-6 lg:px-8">
        {{-- Saat AKTIF di layar lebar, logo & judul pindah ke kolom kiri (satu kesatuan sidebar). --}}
        <div @class(['flex flex-wrap items-center gap-3 mb-6', 'lg:hidden' => $keadaan === 'AKTIF'])>
            <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-14 shrink-0">
            <div class="flex-1">
                <h1 class="text-xl font-bold leading-tight text-brand-green">Rekam Medis Saya</h1>
                <div class="mt-1.5 h-0.5 w-24 bg-brand-lime"></div>
            </div>
        </div>

        @if ($keadaan === 'SIAP_DIBUKA')
            <div class="max-w-md p-6 mx-auto border shadow-sm bg-canvas border-hairline rounded-2xl">
                <form wire:submit="bukaRekamMedis" class="space-y-4">
                    <p class="text-sm text-body">
                        Untuk keamanan, ketik ulang tanggal lahir Anda. Setelah tombol ditekan, rekam medis dapat
                        dilihat selama <span class="font-semibold">{{ \App\Support\AksesRekamMedisPasien::MENIT_AKTIF }} menit</span>
                        hanya di perangkat ini, lalu link tidak dapat dibuka lagi.
                    </p>
                    <div>
                        <x-input-label for="tglLahirUlang" value="Tanggal Lahir" />
                        <x-text-input id="tglLahirUlang" wire:model="tglLahirUlang" inputmode="numeric" maxlength="8"
                            autocomplete="off" placeholder="ddmmyyyy, contoh 31011980" class="mt-1" />
                        <x-input-error :messages="$errors->get('tglLahirUlang')" class="mt-1" />
                    </div>
                    <x-primary-button type="submit" class="w-full justify-center" wire:loading.attr="disabled"
                        wire:target="bukaRekamMedis">
                        <x-ikon nama="lihat" />
                        Lihat Rekam Medis
                    </x-primary-button>
                </form>
            </div>
        @elseif ($keadaan === 'AKTIF')
            @php
                $namaLayananList = ['RJ' => 'Rawat Jalan', 'UGD' => 'Gawat Darurat', 'RI' => 'Rawat Inap'];
                $warnaLayananList = ['RJ' => 'info', 'UGD' => 'danger', 'RI' => 'purple'];
                $kelasKartu = 'p-4 text-base border shadow-sm bg-canvas border-hairline rounded-2xl';
                $targetMuat = 'pilihKunjungan,pilihTab,bulanAwal,bulanAkhir,resetPeriode';
            @endphp
            {{-- Pola viewer SSRME: kunjungan ke bawah di kiri, isi kunjungan terpilih dalam tab di kanan. --}}
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start">
                {{-- Layar lebar: kolom kiri setinggi layar & menempel, hanya daftar kunjungan yang bergulir.
                     HP: pembungkus ini "contents", jadi kartu identitas (sisa waktu) menempel di atas
                     sepanjang halaman dan daftar kunjungan menjadi baris kartu yang digeser. --}}
                <aside class="contents lg:flex lg:flex-col lg:gap-2 lg:sticky lg:top-6 lg:w-72 xl:w-80 lg:h-[calc(100vh-3rem)] lg:shrink-0">
                    <div class="items-center hidden gap-3 px-1 pb-2 lg:flex shrink-0">
                        <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-12 shrink-0">
                        <div>
                            <div class="text-xl font-bold leading-tight text-brand-green">Rekam Medis Saya</div>
                            <div class="mt-1 h-0.5 w-16 bg-brand-lime"></div>
                        </div>
                    </div>

                    {{-- Nama disamarkan (pola SSRME): layar bisa terlihat/terfoto orang lain. --}}
                    <div class="sticky top-0 z-20 p-3 space-y-1 border shadow-sm lg:static bg-canvas border-hairline rounded-2xl shrink-0">
                        <div class="text-base font-semibold tracking-wide break-words text-ink">{{ $namaTersamar ?: '-' }}</div>
                        <div class="text-sm text-muted">
                            No RM <span class="font-mono">{{ $pasien->reg_no ?? '-' }}</span> · Lahir {{ $pasien->tgl_lahir ?? '-' }}
                        </div>
                        {{-- Hitung mundur hanya tampilan; batas sebenarnya dicek server di setiap request. --}}
                        <div wire:key="hitung-mundur" x-data="{ sisa: {{ (int) $sisaDetik }} }"
                            x-init="const pewaktu = setInterval(() => { if (sisa > 0) { sisa--; } if (sisa === 0) { clearInterval(pewaktu); $wire.$refresh(); } }, 1000)"
                            class="flex items-center justify-between px-3 py-1.5 mt-2 text-sm font-semibold rounded-lg bg-amber-50 text-amber-800 border border-amber-200">
                            Sisa waktu
                            <span class="font-mono"
                                x-text="String(Math.floor(sisa / 60)).padStart(2, '0') + ':' + String(sisa % 60).padStart(2, '0')"></span>
                        </div>
                    </div>

                    <div class="flex flex-col min-h-0 p-3 border shadow-sm lg:flex-1 bg-canvas border-hairline rounded-2xl">
                        <div class="flex items-center justify-between mb-2 shrink-0">
                            <span class="text-sm font-semibold text-ink">Periode Kunjungan</span>
                            @if ($bulanAwal !== '' || $bulanAkhir !== '')
                                <button type="button" wire:click="resetPeriode" class="text-sm font-semibold text-brand-green hover:underline">Reset</button>
                            @endif
                        </div>
                        <div class="grid grid-cols-2 gap-2 mb-3 shrink-0">
                            <div>
                                <x-input-label for="bulanAwal" value="Bulan awal" />
                                <x-select-input id="bulanAwal" wire:model.live="bulanAwal" class="mt-1">
                                    <option value="">Semua</option>
                                    @foreach ($bulanList as $kodeBulan => $namaBulan)
                                        <option value="{{ $kodeBulan }}">{{ $namaBulan }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                            <div>
                                <x-input-label for="bulanAkhir" value="Bulan akhir" />
                                <x-select-input id="bulanAkhir" wire:model.live="bulanAkhir" class="mt-1">
                                    <option value="">Semua</option>
                                    @foreach ($bulanList as $kodeBulan => $namaBulan)
                                        <option value="{{ $kodeBulan }}">{{ $namaBulan }}</option>
                                    @endforeach
                                </x-select-input>
                            </div>
                        </div>

                        <div class="flex gap-3 pb-1 overflow-x-auto lg:flex-col lg:flex-1 lg:min-h-0 lg:overflow-x-hidden lg:overflow-y-auto lg:pr-1">
                            <button type="button" wire:click="pilihKunjungan('SEMUA')" wire:key="pilih-semua" aria-pressed="{{ $semuaKunjungan ? 'true' : 'false' }}"
                                @class([
                                    'w-40 p-3 text-left border rounded-xl shrink-0 lg:w-full',
                                    'border-brand-green bg-brand-green/10' => $semuaKunjungan,
                                    'border-hairline bg-canvas hover:bg-surface-soft' => !$semuaKunjungan,
                                ])>
                                <div class="text-sm font-semibold text-ink">Semua Kunjungan</div>
                                <div class="text-xs text-muted">{{ $jumlahKunjungan }} kunjungan</div>
                            </button>

                            <ol class="flex gap-3 lg:flex-col lg:gap-0 lg:ml-2 lg:border-l-2 lg:border-hairline">
                                @forelse ($kunjunganList as $row)
                                    @php
                                        $kunciKunjungan = $row->layanan_status . '-' . $row->txn_no;
                                        $terpilih = $kunjunganAktif && $kunciKunjungan === $kunjunganAktif->layanan_status . '-' . $kunjunganAktif->txn_no;
                                    @endphp
                                    <li wire:key="pilih-{{ $kunciKunjungan }}" class="relative w-56 shrink-0 lg:w-auto lg:pl-5 lg:pb-3">
                                        <span @class([
                                            'absolute hidden w-3 h-3 rounded-full top-1 -left-[7px] lg:block',
                                            'bg-brand-green' => $terpilih,
                                            'bg-gray-300' => !$terpilih,
                                        ])></span>
                                        <div class="mb-1 text-sm font-semibold text-ink">{{ $row->label_tanggal }}</div>
                                        <button type="button" wire:click="pilihKunjungan('{{ $kunciKunjungan }}')" aria-pressed="{{ $terpilih ? 'true' : 'false' }}"
                                            @class([
                                                'w-full p-3 space-y-1.5 text-left border rounded-xl',
                                                'border-brand-green bg-brand-green/10' => $terpilih,
                                                'border-hairline bg-canvas hover:bg-surface-soft' => !$terpilih,
                                            ])>
                                            <x-badge variant="{{ $warnaLayananList[$row->layanan_status] ?? 'gray' }}">{{ $namaLayananList[$row->layanan_status] ?? $row->layanan_status }}</x-badge>
                                            <div class="text-sm text-body">{{ $row->poli ?: '-' }}</div>
                                        </button>
                                    </li>
                                @empty
                                    <li class="text-sm lg:pl-5 text-muted">Tidak ada kunjungan.</li>
                                @endforelse
                            </ol>

                            @if ($jumlahKunjungan > $kunjunganList->count())
                                <button type="button" wire:click="tampilkanLebihBanyak" wire:loading.attr="disabled"
                                    class="px-3 py-2 text-sm font-semibold shrink-0 text-brand-green hover:underline">
                                    Tampilkan lebih banyak
                                </button>
                            @endif
                        </div>
                    </div>
                </aside>

                <div class="flex-1 min-w-0" wire:loading.class="opacity-50" wire:target="{{ $targetMuat }}">
                    <div class="flex flex-col justify-end mb-3 lg:min-h-14">
                        @if ($kunjunganAktif)
                            {{-- Kolom poli dari rsview_ermstatus sudah memuat "dokter / poli". --}}
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-2xl font-bold leading-tight text-ink">{{ $kunjunganAktif->label_tanggal }}</h2>
                                <x-badge variant="{{ $warnaLayananList[$kunjunganAktif->layanan_status] ?? 'gray' }}">{{ $namaLayananList[$kunjunganAktif->layanan_status] ?? $kunjunganAktif->layanan_status }}</x-badge>
                            </div>
                            <div class="text-base text-muted">{{ $kunjunganAktif->poli ?: '-' }} · pukul {{ $kunjunganAktif->jam_kunjungan }}</div>
                        @else
                            <h2 class="text-2xl font-bold leading-tight text-ink">Semua Kunjungan</h2>
                            <div class="text-base text-muted">Gabungan isi rekam medis dari semua kunjungan{{ $bulanAwal !== '' || $bulanAkhir !== '' ? ' pada periode yang dipilih' : '' }}.</div>
                        @endif
                    </div>

                    <x-tabs variant="underline" class="mb-4 overflow-x-auto overflow-y-hidden">
                        @foreach ($tabList as $kodeTab => $labelTab)
                            <x-tab wire:key="tab-{{ $kodeTab }}" :active="$tabAktif === $kodeTab" color="brand" wire:click="pilihTab('{{ $kodeTab }}')">{{ $labelTab }}</x-tab>
                        @endforeach
                    </x-tabs>

                    @if ($tabAktif === 'ringkasan' && $semuaKunjungan)
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div class="{{ $kelasKartu }}">
                                <div class="text-sm font-semibold uppercase text-muted">Kunjungan</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $jumlahKunjungan }}</div>
                            </div>
                            <div class="{{ $kelasKartu }}">
                                <div class="text-sm font-semibold uppercase text-muted">Hasil Laboratorium</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $jumlahLab }}</div>
                                <button type="button" wire:click="pilihTab('laboratorium')" class="mt-1 font-semibold text-brand-green hover:underline">Lihat hasil</button>
                            </div>
                            <div class="{{ $kelasKartu }}">
                                <div class="text-sm font-semibold uppercase text-muted">Pemeriksaan Radiologi</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $jumlahRadiologi }}</div>
                                <button type="button" wire:click="pilihTab('radiologi')" class="mt-1 font-semibold text-brand-green hover:underline">Lihat hasil</button>
                            </div>
                        </div>

                        <div class="mt-4 {{ $kelasKartu }}">
                            <div class="mb-2 text-lg font-semibold text-ink">Riwayat Diagnosis</div>
                            <div class="divide-y divide-hairline">
                                @forelse ($riwayatDiagnosisList as $kunjungan)
                                    <div wire:key="diagnosis-{{ $kunjungan['kunci'] }}" class="py-2">
                                        <div class="flex flex-wrap items-center gap-2 mb-1">
                                            <span class="font-semibold text-ink">{{ $kunjungan['labelTanggal'] }}</span>
                                            <x-badge variant="{{ $warnaLayananList[$kunjungan['layanan']] ?? 'gray' }}">{{ $namaLayananList[$kunjungan['layanan']] ?? $kunjungan['layanan'] }}</x-badge>
                                            <span class="text-muted">{{ $kunjungan['poli'] ?: '-' }}</span>
                                        </div>
                                        @foreach ($kunjungan['isiList'] as $diagnosis)
                                            <div class="text-body"><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                        @endforeach
                                    </div>
                                @empty
                                    <div class="py-2 text-muted">Belum ada data.</div>
                                @endforelse
                            </div>
                            <div class="mt-2 text-sm text-muted">Dari catatan diagnosis {{ $batasDiagnosis }} kunjungan terakhir.</div>
                        </div>
                    @elseif ($tabAktif === 'ringkasan')
                        <div class="gap-4 columns-1 md:columns-2 2xl:columns-3">
                            <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Tanda Vital</div>
                                <dl class="divide-y divide-hairline">
                                    @forelse ($ringkasan['tandaVitalList'] as $labelTandaVital => $nilaiTandaVital)
                                        <div class="flex justify-between gap-4 py-2">
                                            <dt class="text-muted">{{ $labelTandaVital }}</dt>
                                            <dd class="font-semibold text-right text-ink">{{ $nilaiTandaVital }}</dd>
                                        </div>
                                    @empty
                                        <div class="text-muted">Tidak ada catatan.</div>
                                    @endforelse
                                </dl>
                            </div>

                            <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Diagnosis</div>
                                <div class="space-y-1.5 text-body">
                                    @foreach ($ringkasan['diagnosisList'] as $diagnosis)
                                        <div><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                    @endforeach
                                    @if ($ringkasan['diagnosisFreeText'] !== '')
                                        <div class="break-words whitespace-pre-line">{{ $ringkasan['diagnosisFreeText'] }}</div>
                                    @elseif (empty($ringkasan['diagnosisList']))
                                        <div class="text-muted">Tidak ada catatan.</div>
                                    @endif
                                </div>
                            </div>

                            <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Keluhan Utama</div>
                                <div class="break-words whitespace-pre-line text-body">{{ $ringkasan['keluhanUtama'] ?: '-' }}</div>
                            </div>

                            <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Alergi</div>
                                <div class="break-words whitespace-pre-line text-body">{{ $ringkasan['alergi'] ?: '-' }}</div>
                            </div>

                            @if (!empty($ringkasan['tindakanList']))
                                <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                    <div class="mb-2 text-lg font-semibold text-ink">Tindakan</div>
                                    <ul class="list-disc list-inside text-body">
                                        @foreach ($ringkasan['tindakanList'] as $namaTindakan)
                                            <li>{{ $namaTindakan }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            @if ($kunjunganAktif->layanan_status !== 'RI')
                                <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                    <div class="mb-2 text-lg font-semibold text-ink">Terapi</div>
                                    <div class="break-words whitespace-pre-line text-body">{{ $ringkasan['terapi'] ?: '-' }}</div>
                                </div>
                            @endif

                            <div class="mb-4 break-inside-avoid {{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Tindak Lanjut</div>
                                <div class="break-words text-body">{{ $ringkasan['tindakLanjut'] ?: '-' }}</div>
                                @if ($ringkasan['tglPulang'] !== '')
                                    <div class="text-muted">Pulang {{ $ringkasan['tglPulang'] }}</div>
                                @endif
                            </div>
                        </div>

                        @if ($ringkasan['resumeMedis'] !== '')
                            <div class="{{ $kelasKartu }}">
                                <div class="mb-2 text-lg font-semibold text-ink">Resume Medis</div>
                                <div class="break-words whitespace-pre-line text-body">{{ $ringkasan['resumeMedis'] }}</div>
                            </div>
                        @endif
                    @elseif ($tabAktif === 'obat')
                        {{-- E-resep dokter: kunjungan terpilih, atau 5 kunjungan per halaman pada "Semua Kunjungan". --}}
                        <div class="space-y-3 text-base">
                            @forelse ($kunjunganObatList as $row)
                                @php
                                    $kunciKunjungan = $row->layanan_status . '-' . $row->txn_no;
                                    $lembarList = $eresepPerKunjungan[$kunciKunjungan] ?? [];
                                @endphp
                                <div wire:key="obat-{{ $kunciKunjungan }}" class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                    @if ($semuaKunjungan)
                                        <div class="flex flex-wrap items-center gap-2 mb-2">
                                            <span class="font-semibold text-ink">{{ $row->label_tanggal }}</span>
                                            <x-badge variant="{{ $warnaLayananList[$row->layanan_status] ?? 'gray' }}">{{ $namaLayananList[$row->layanan_status] ?? $row->layanan_status }}</x-badge>
                                            <span class="text-muted">{{ $row->poli ?: '-' }}</span>
                                        </div>
                                    @endif
                                    @forelse ($lembarList as $lembar)
                                        <div @class(['pt-2 mt-2 border-t border-hairline' => !$loop->first])>
                                            @if ($lembar['tglResep'] !== '' && count($lembarList) > 1)
                                                <div class="mb-1 text-sm font-semibold text-muted">Resep {{ $lembar['tglResep'] }}</div>
                                            @endif
                                            <ul class="divide-y divide-hairline">
                                                @foreach ($lembar['nonRacikanList'] as $obat)
                                                    <li class="flex flex-wrap py-1.5 gap-x-3">
                                                        <span class="flex-1 font-semibold text-body">{{ $obat['nama'] }}</span>
                                                        @if ($obat['jumlah'] !== '')
                                                            <span class="font-mono text-muted">Jml {{ $obat['jumlah'] }}</span>
                                                        @endif
                                                        <span class="w-full text-muted">{{ $obat['aturanPakai'] ?: '-' }}</span>
                                                    </li>
                                                @endforeach
                                                @foreach ($lembar['racikanList'] as $racikan)
                                                    <li class="py-1.5">
                                                        <div class="flex flex-wrap gap-x-3">
                                                            <span class="flex-1 font-semibold text-body">Racikan {{ $racikan['nomor'] }}</span>
                                                            @if ($racikan['jumlah'] !== '')
                                                                <span class="font-mono text-muted">Jml {{ $racikan['jumlah'] }}</span>
                                                            @endif
                                                        </div>
                                                        <ul class="ml-4 list-disc list-inside text-body">
                                                            @foreach ($racikan['bahanList'] as $bahan)
                                                                <li>{{ $bahan }}</li>
                                                            @endforeach
                                                        </ul>
                                                        <div class="text-muted">{{ $racikan['aturanPakai'] ?: '-' }}</div>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @empty
                                        <div class="text-muted">Tidak ada e-resep pada kunjungan ini.</div>
                                    @endforelse
                                </div>
                            @empty
                                <div class="text-center p-4 border shadow-sm bg-canvas border-hairline rounded-2xl text-muted">Belum ada data kunjungan.</div>
                            @endforelse
                            <div class="text-sm text-muted">Resep yang ditulis dokter. Obat yang Anda terima dari apotek bisa berbeda merek atau jumlah.</div>
                            @if ($semuaKunjungan)
                                <div>{{ $kunjunganObatList->links() }}</div>
                            @endif
                        </div>
                    @elseif ($tabAktif === 'laboratorium')
                        <div class="{{ $kelasKartu }}">
                            <ul class="divide-y divide-hairline">
                                @forelse ($pemeriksaanLabList as $lab)
                                    <li wire:key="penunjang-lab-{{ $lab['checkupNo'] }}" class="flex items-center gap-3 py-2">
                                        <div class="flex-1 min-w-0">
                                            <div class="font-mono text-sm text-muted">{{ $lab['tglPeriksa'] }}</div>
                                            <div class="text-body">{{ $lab['kelompok'] ?: 'Pemeriksaan laboratorium' }}</div>
                                        </div>
                                        <x-lihat-button wire:click="lihatHasilLab('{{ $lab['checkupNo'] }}')" label="Lihat Hasil" />
                                    </li>
                                @empty
                                    <li class="py-2 text-muted">
                                        Belum ada hasil laboratorium{{ $semuaKunjungan ? '' : ' pada kunjungan ini' }}.
                                        @if (!$semuaKunjungan)
                                            <button type="button" wire:click="pilihKunjungan('SEMUA')" class="font-semibold text-brand-green hover:underline">Lihat dari semua kunjungan</button>
                                        @endif
                                    </li>
                                @endforelse
                            </ul>
                        </div>
                    @elseif ($tabAktif === 'radiologi')
                        <div class="{{ $kelasKartu }}">
                            <ul class="divide-y divide-hairline">
                                @forelse ($radiologiList as $radiologi)
                                    <li wire:key="penunjang-rad-{{ $radiologi['layanan'] }}-{{ $radiologi['txnNoDtl'] }}" class="flex flex-wrap items-center gap-2 py-2">
                                        <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                                            <div class="font-mono text-sm text-muted">{{ $radiologi['tglPeriksa'] }}</div>
                                            <div class="text-body">{{ $radiologi['pemeriksaan'] }}</div>
                                        </div>
                                        @if (!$radiologi['hasilAda'])
                                            <x-badge variant="gray">Dalam proses</x-badge>
                                        @endif
                                        {{-- Dua tombol selalu tampil; yang berkasnya belum diunggah dimatikan. --}}
                                        <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'bacaan')" label="Lihat Bacaan"
                                            :title="$radiologi['hasilAda'] ? 'Lihat Bacaan' : 'Bacaan belum tersedia'" :disabled="!$radiologi['hasilAda']" />
                                        <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'foto')" label="Lihat Foto"
                                            :title="$radiologi['fotoAda'] ? 'Lihat Foto' : 'Foto belum tersedia'" :disabled="!$radiologi['fotoAda']" />
                                    </li>
                                @empty
                                    <li class="py-2 text-muted">
                                        Belum ada pemeriksaan radiologi{{ $semuaKunjungan ? '' : ' pada kunjungan ini' }}.
                                        @if (!$semuaKunjungan)
                                            <button type="button" wire:click="pilihKunjungan('SEMUA')" class="font-semibold text-brand-green hover:underline">Lihat dari semua kunjungan</button>
                                        @endif
                                    </li>
                                @endforelse
                            </ul>
                        </div>
                    @elseif ($tabAktif === 'akses')
                        <div class="{{ $kelasKartu }}">
                            <p class="mb-3 text-muted">Catatan kapan rekam medis Anda diminta, disetujui, dan dibuka lewat layanan ini. Bila ada yang tidak Anda kenali, segera hubungi rumah sakit.</p>
                            <ul class="divide-y divide-hairline">
                                @forelse ($riwayatAksesList as $akses)
                                    <li class="flex flex-wrap gap-x-4 py-2">
                                        <span class="font-mono text-muted">{{ $akses['tgl'] }}</span>
                                        <span @class(['font-semibold text-red-700' => $akses['peringatan'], 'text-body' => !$akses['peringatan']])>{{ $akses['kejadian'] }}</span>
                                    </li>
                                @empty
                                    <li class="py-2 text-muted">Belum ada catatan.</li>
                                @endforelse
                            </ul>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Tampilan hasil lab satu pemeriksaan / berkas radiologi. Berkas lewat route rekam-medis-saya.berkas
                 (dicek ulang: link AKTIF di browser ini + milik pasien), bukan files.show petugas. --}}
            <x-modal name="tampilan-penunjang" size="full" height="full" focusable>
                <div class="flex flex-col h-[calc(100vh-4rem)]" wire:key="tampilan-penunjang-{{ $checkupNoTampil }}-{{ implode('-', $berkasTampil) }}">
                    <x-modul-dokumen.header :judul="$panelTampil['judul'] ?? 'Hasil Penunjang'"
                        ikon="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                        tutup="tutupTampilan" />
                    <div class="flex-1 min-h-0 overflow-y-auto bg-surface-soft">
                        @if (($panelTampil['jenis'] ?? '') === 'lab')
                            <div class="p-4 text-base">
                                @include('pages.rekam-medis-saya.lihat-rekam-medis.tabel-hasil-lab', ['hasilList' => $panelTampil['hasilList']])
                                <div class="mt-2 text-sm text-muted">Konsultasikan arti hasil dengan dokter Anda.</div>
                            </div>
                        @elseif (($panelTampil['jenis'] ?? '') === 'gambar')
                            <x-pratinjau-gambar :src="$panelTampil['url']" />
                        @elseif (($panelTampil['jenis'] ?? '') === 'pdf')
                            <x-pratinjau-pdf :src="$panelTampil['url']" :namaFile="$panelTampil['namaFile']" />
                        @elseif ($panelTampil !== null)
                            <div class="p-6 text-sm text-center text-muted">
                                Berkas belum tersedia. Silakan hubungi rumah sakit.
                            </div>
                        @endif
                    </div>
                </div>
            </x-modal>
        @else
            <div class="max-w-md p-6 mx-auto space-y-3 text-sm border shadow-sm bg-canvas border-hairline rounded-2xl text-body">
                @if ($keadaan === 'KEDALUWARSA')
                    <div class="font-semibold text-ink">Link sudah tidak aktif</div>
                    <p>Masa berlaku link ini sudah habis. Untuk melihat rekam medis lagi, silakan ajukan permintaan baru.</p>
                @elseif ($keadaan === 'PERANGKAT_LAIN')
                    <div class="font-semibold text-ink">Link sedang dipakai di perangkat lain</div>
                    <p>Link ini sudah dibuka di perangkat atau browser lain dan hanya berlaku di sana.</p>
                @else
                    <div class="font-semibold text-ink">Link tidak valid</div>
                    <p>Link tidak dikenali atau sudah dicabut oleh rumah sakit.</p>
                @endif
                <a href="{{ route('rekam-medis-saya') }}"
                    class="inline-flex items-center gap-2 font-semibold text-brand-green hover:underline">
                    <x-ikon nama="kirim" />
                    Ajukan permintaan baru
                </a>
            </div>
        @endif
    </div>
</div>
