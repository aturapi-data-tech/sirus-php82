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

    /** Bagian tampilan (pola viewer SSRME). Hanya bagian aktif yang di-query di with(). */
    public string $bagian = 'rangkuman';

    private const BAGIAN = [
        'rangkuman' => 'Rangkuman',
        'kunjungan' => 'Riwayat Kunjungan',
        'diagnosis' => 'Diagnosis',
        'obat' => 'Obat',
        'laboratorium' => 'Laboratorium',
        'radiologi' => 'Radiologi',
        'akses' => 'Riwayat Akses',
    ];

    /** Keterangan di bawah judul bagian (area kanan atas, sejajar logo di kolom kiri). */
    private const KETERANGAN_BAGIAN = [
        'rangkuman' => 'Ringkasan kondisi dan kunjungan terakhir Anda.',
        'kunjungan' => 'Catatan dokter per kunjungan, terbaru di atas.',
        'diagnosis' => 'Diagnosis dari kunjungan-kunjungan terakhir.',
        'obat' => 'Resep yang ditulis dokter per kunjungan.',
        'laboratorium' => 'Hasil pemeriksaan laboratorium yang sudah selesai.',
        'radiologi' => 'Pemeriksaan radiologi beserta hasil bacaan dan fotonya.',
        'akses' => 'Catatan kapan rekam medis Anda diminta dan dibuka.',
    ];

    private const PENUNJANG_TERBARU = 20;

    /**
     * Bagian Diagnosis lintas kunjungan dibaca dari TABEL RELASIONAL (rstxn_*dtls), bukan CLOB EMR,
     * dan dibatasi sekian kunjungan terakhir — supaya tetap ringan. CLOB EMR hanya dibaca untuk
     * 1 kunjungan terakhir (Rangkuman) & halaman aktif Obat / Riwayat Kunjungan (5 per halaman).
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
        return ['required' => ':attribute wajib diisi.'];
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

    /** CLOB hanya dibaca untuk kunjungan di halaman aktif (pola OracleLob::readMany). */
    /** JSON EMR kunjungan di halaman aktif saja (OracleLob::readMany) → [layanan-nomor => array]. */
    private function dataDaftarHalaman($kunjunganList): array
    {
        $sumberJson = [
            'RJ' => ['rstxn_rjhdrs', 'rj_no', 'datadaftarpolirj_json'],
            'UGD' => ['rstxn_ugdhdrs', 'rj_no', 'datadaftarugd_json'],
            'RI' => ['rstxn_rihdrs', 'rihdr_no', 'datadaftarri_json'],
        ];

        $dataPerKunjungan = [];
        foreach ($sumberJson as $layanan => [$tabel, $kolomKunci, $kolomJson]) {
            $nomorList = collect($kunjunganList->items())->where('layanan_status', $layanan)->pluck('txn_no')->all();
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

    private function ringkasanHalaman($kunjunganList): array
    {
        $ringkasan = [];
        foreach ($this->dataDaftarHalaman($kunjunganList) as $kunci => $dataDaftar) {
            $ringkasan[$kunci] = $this->ringkasanKunjungan(explode('-', $kunci, 2)[0], $dataDaftar);
        }

        return $ringkasan;
    }

    /**
     * E-resep DOKTER per kunjungan di halaman aktif (keputusan user 12/12: bukan obat yang diproses
     * apotek). RJ/UGD satu lembar, RI bisa banyak lembar — diseragamkan EresepJson::lembar().
     */
    private function eresepHalaman($kunjunganList): array
    {
        return $this->susunEresep($this->dataDaftarHalaman($kunjunganList));
    }

    /** @param array<string, array> $dataPerKunjungan [layanan-nomor => JSON EMR] */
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

    /** Batasi query penunjang ke kunjungan di halaman aktif: (kolom layanan, kolom nomor) per jalur. */
    private function saringKunjunganHalaman($query, $kunjunganList, string $kolomLayanan, string $kolomNomor): void
    {
        $nomorPerLayanan = collect($kunjunganList->items())->groupBy('layanan_status')->map(fn($kunjungan) => $kunjungan->pluck('txn_no')->all());

        $query->where(function ($subQuery) use ($nomorPerLayanan, $kolomLayanan, $kolomNomor) {
            foreach ($nomorPerLayanan as $layanan => $nomorList) {
                $subQuery->orWhere(fn($jalur) => $jalur->where($kolomLayanan, $layanan)->whereIn($kolomNomor, $nomorList));
            }
        });
    }

    /**
     * Hasil lab per kunjungan — HANYA pemeriksaan berstatus 'H' (Selesai/divalidasi) dan item yang
     * sudah berhasil; yang masih proses tidak ditampilkan ke pasien. Status Tinggi/Rendah dari
     * lab_result_status (rentang normal), sama dengan display RM; ambang kritis tidak ditampilkan.
     */
    private function hasilLabHalaman($kunjunganList, string $regNo): array
    {
        if (empty($kunjunganList->items())) {
            return [];
        }

        $query = $this->queryHasilLab($regNo);
        $this->saringKunjunganHalaman($query, $kunjunganList, 'hd.status_rjri', 'hd.ref_no');

        $hasilPerKunjungan = [];
        foreach ($query->orderBy('hd.checkup_no')->orderBy('kl.app_seq')->orderBy('it.item_seq')->get() as $row) {
            $hasilPerKunjungan[$row->status_rjri . '-' . $row->ref_no][] = $this->barisHasilLab($row);
        }

        return $hasilPerKunjungan;
    }

    /** Item hasil lab pasien: hanya pemeriksaan Selesai (H) dan item yang sudah berhasil. */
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

    /** Pemeriksaan radiologi per kunjungan: nama pemeriksaan + apakah hasil bacaan sudah ada. */
    private function radiologiHalaman($kunjunganList, string $regNo): array
    {
        if (empty($kunjunganList->items())) {
            return [];
        }

        $query = DB::table('rsview_rads')
            ->select('rad_rjri', 'txn_no', 'txn_no_dtl', 'rad_desc', 'rad_upload_pdf', 'rad_upload_pdf_foto', DB::raw("to_char(rad_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"))
            ->where('reg_no', $regNo);
        $this->saringKunjunganHalaman($query, $kunjunganList, 'rad_rjri', 'txn_no');

        $radiologiPerKunjungan = [];
        foreach ($query->orderBy('rad_date')->get() as $row) {
            $radiologiPerKunjungan[$row->rad_rjri . '-' . $row->txn_no][] = $this->barisRadiologi($row);
        }

        return $radiologiPerKunjungan;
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

    /**
     * Ringkasan "Hasil Penunjang" lintas kunjungan (PENUNJANG_TERBARU terbaru per jenis), supaya
     * pasien tidak menelusuri kunjungan satu per satu. Detail lab dibuka lewat lihatHasilLab().
     */
    private function hasilPenunjangTerbaru(string $regNo): array
    {
        $labList = DB::table('lbtxn_checkuphdrs as hd')
            ->select('hd.checkup_no', 'hd.status_rjri', DB::raw("to_char(hd.checkup_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"))
            ->where('hd.reg_no', $regNo)
            ->where('hd.checkup_status', 'H')
            ->whereExists(fn($subQuery) => $subQuery->select(DB::raw(1))->from('lbtxn_checkupdtls as dt')
                ->whereColumn('dt.checkup_no', 'hd.checkup_no')->whereNotNull('dt.lab_result'))
            ->orderByDesc('hd.checkup_date')
            ->limit(self::PENUNJANG_TERBARU)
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

        $radiologiList = DB::table('rsview_rads')
            ->select('rad_rjri', 'txn_no', 'txn_no_dtl', 'rad_desc', 'rad_upload_pdf', 'rad_upload_pdf_foto', DB::raw("to_char(rad_date, 'dd/mm/yyyy hh24:mi') as tgl_periksa"))
            ->where('reg_no', $regNo)
            ->orderByDesc('rad_date')
            ->limit(self::PENUNJANG_TERBARU)
            ->get();

        return [
            'lab' => $labList->map(fn($row) => [
                'checkupNo' => (string) $row->checkup_no,
                'layanan' => (string) $row->status_rjri,
                'tglPeriksa' => $row->tgl_periksa,
                'kelompok' => (string) ($kelompokPerPemeriksaan[$row->checkup_no] ?? ''),
            ])->all(),
            'radiologi' => $radiologiList->map(fn($row) => $this->barisRadiologi($row))->all(),
        ];
    }

    public function pilihBagian(string $bagian): void
    {
        if (!array_key_exists($bagian, self::BAGIAN)) {
            return;
        }

        $this->bagian = $bagian;
        $this->resetPage();
    }

    /** Kunjungan terakhir pasien (tanpa CLOB) — dasar bagian Diagnosis & Obat. */
    private function kunjunganTerakhir(string $regNo, int $jumlah)
    {
        return DB::table('rsview_ermstatus')
            ->select('txn_no', 'layanan_status', 'poli', DB::raw("to_char(txn_date, 'dd/mm/yyyy hh24:mi') as tgl_kunjungan"))
            ->where('reg_no', $regNo)
            ->whereIn('layanan_status', ['RJ', 'UGD', 'RI'])
            ->orderByDesc('txn_date')
            ->orderByDesc('txn_no')
            ->limit($jumlah)
            ->get();
    }

    /** Rangkuman: CLOB HANYA kunjungan terakhir + hitungan ringan dari tabel penunjang. */
    private function rangkuman(string $regNo): array
    {
        $kunjunganAkhir = $this->kunjunganTerakhir($regNo, 1)->first();
        $ringkasanAkhir = [];

        if ($kunjunganAkhir) {
            $sumberJson = [
                'RJ' => ['rstxn_rjhdrs', 'rj_no', 'datadaftarpolirj_json'],
                'UGD' => ['rstxn_ugdhdrs', 'rj_no', 'datadaftarugd_json'],
                'RI' => ['rstxn_rihdrs', 'rihdr_no', 'datadaftarri_json'],
            ][$kunjunganAkhir->layanan_status] ?? null;

            if ($sumberJson !== null) {
                [$tabel, $kolomKunci, $kolomJson] = $sumberJson;
                $json = OracleLob::readMany($tabel, $kolomKunci, [$kunjunganAkhir->txn_no], $kolomJson)[$kunjunganAkhir->txn_no] ?? '';
                $dataDaftar = json_decode($json ?: '[]', true);
                $ringkasanAkhir = $this->ringkasanKunjungan($kunjunganAkhir->layanan_status, is_array($dataDaftar) ? $dataDaftar : []);
            }
        }

        return [
            'kunjunganAkhir' => $kunjunganAkhir,
            'ringkasanAkhir' => $ringkasanAkhir,
            'jumlahKunjungan' => DB::table('rsview_ermstatus')->where('reg_no', $regNo)->whereIn('layanan_status', ['RJ', 'UGD', 'RI'])->count(),
            'jumlahLab' => DB::table('lbtxn_checkuphdrs')->where('reg_no', $regNo)->where('checkup_status', 'H')->count(),
            'jumlahRadiologi' => DB::table('rsview_rads')->where('reg_no', $regNo)->count(),
        ];
    }

    /** Diagnosis ICD-10 per kunjungan dari tabel detail relasional (dual-write EMR), N kunjungan terakhir. */
    private function riwayatDiagnosis(string $regNo): array
    {
        $kunjunganList = $this->kunjunganTerakhir($regNo, self::KUNJUNGAN_TERAKHIR);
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
                'tglKunjungan' => $kunjungan->tgl_kunjungan,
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
        $bagian = array_key_exists($this->bagian, self::BAGIAN) ? $this->bagian : 'rangkuman';

        $pasien = DB::table('rsmst_pasiens')
            ->select('reg_no', 'reg_name', DB::raw("to_char(birth_date, 'dd/mm/yyyy') as tgl_lahir"))
            ->where('reg_no', $regNo)
            ->first();

        $data = [
            'keadaan' => $keadaan,
            'bagianAktif' => $bagian,
            'bagianList' => self::BAGIAN,
            'keteranganBagian' => self::KETERANGAN_BAGIAN[$bagian] ?? '',
            'namaTersamar' => AksesRekamMedisPasien::samarkanNama($pasien->reg_name ?? ''),
            'pasien' => $pasien,
            'panelTampil' => $this->panelTampil($regNo),
            'sisaDetik' => max(0, (int) AksesRekamMedisPasien::sekarang()->diffInSeconds(Carbon::parse($rowAkses->buka_batas_date, config('app.timezone')), false)),
        ];

        if ($bagian === 'rangkuman') {
            $data['rangkuman'] = $this->rangkuman($regNo);
        }

        if ($bagian === 'diagnosis') {
            $data['riwayatList'] = $this->riwayatDiagnosis($regNo);
        }


        if ($bagian === 'laboratorium' || $bagian === 'radiologi') {
            $data['hasilPenunjang'] = $this->hasilPenunjangTerbaru($regNo);
        }

        if ($bagian === 'akses') {
            $data['riwayatAksesList'] = $this->riwayatAkses($regNo);
        }

        if ($bagian === 'obat' || $bagian === 'kunjungan') {
            $kunjunganList = DB::table('rsview_ermstatus')
                ->select('txn_no', 'layanan_status', 'poli', DB::raw("to_char(txn_date, 'dd/mm/yyyy hh24:mi') as tgl_kunjungan"))
                ->where('reg_no', $regNo)
                ->whereIn('layanan_status', ['RJ', 'UGD', 'RI'])
                ->orderByDesc('txn_date')
                ->orderByDesc('txn_no')
                ->paginate(self::KUNJUNGAN_PER_HALAMAN);

            $data['kunjunganList'] = $kunjunganList;
        }

        if ($bagian === 'obat') {
            $data['eresepPerKunjungan'] = $this->eresepHalaman($data['kunjunganList']);
        }

        if ($bagian === 'kunjungan') {
            $kunjunganList = $data['kunjunganList'];
            $data['ringkasanPerKunjungan'] = $this->ringkasanHalaman($kunjunganList);
            $data['hasilLabPerKunjungan'] = $this->hasilLabHalaman($kunjunganList, $regNo);
            $data['radiologiPerKunjungan'] = $this->radiologiHalaman($kunjunganList, $regNo);
        }

        return $data;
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
            @endphp
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start">
                {{-- Kolom kiri menempel saat digulir: identitas (nama disamarkan, pola SSRME — layar bisa
                     terlihat/terfoto orang lain) + sisa waktu + menu bagian, supaya area isi di kanan
                     selebar & setinggi mungkin. Di HP jadi pita atas yang menempel. --}}
                <aside class="sticky top-0 z-20 space-y-2 lg:top-4 lg:w-72 xl:w-80 shrink-0">
                    <div class="items-center hidden gap-3 px-1 pb-2 lg:flex">
                        <img src="{{ asset('images/Logo Persegi.png') }}" alt="Logo rumah sakit" class="w-auto h-12 shrink-0">
                        <div>
                            <div class="text-xl font-bold leading-tight text-brand-green">Rekam Medis Saya</div>
                            <div class="mt-1 h-0.5 w-16 bg-brand-lime"></div>
                        </div>
                    </div>

                    <div class="p-3 space-y-1 border shadow-sm lg:p-4 bg-canvas border-hairline rounded-2xl">
                        <div class="text-base font-semibold tracking-wide break-words lg:text-lg text-ink">{{ $namaTersamar ?: '-' }}</div>
                        <div class="text-sm lg:text-base text-muted">
                            No RM <span class="font-mono">{{ $pasien->reg_no ?? '-' }}</span>
                        </div>
                        <div class="text-sm lg:text-base text-muted">Tgl lahir {{ $pasien->tgl_lahir ?? '-' }}</div>
                        {{-- Hitung mundur hanya tampilan; batas sebenarnya dicek server di setiap request. --}}
                        <div wire:key="hitung-mundur" x-data="{ sisa: {{ (int) $sisaDetik }} }"
                            x-init="const pewaktu = setInterval(() => { if (sisa > 0) { sisa--; } if (sisa === 0) { clearInterval(pewaktu); $wire.$refresh(); } }, 1000)"
                            class="flex items-center justify-between px-3 py-1.5 mt-2 text-sm lg:text-base font-semibold rounded-lg bg-amber-50 text-amber-800 border border-amber-200">
                            Sisa waktu
                            <span class="font-mono"
                                x-text="String(Math.floor(sisa / 60)).padStart(2, '0') + ':' + String(sisa % 60).padStart(2, '0')"></span>
                        </div>
                    </div>

                    {{-- Menu bagian: daftar di layar lebar, baris geser di HP. --}}
                    <nav class="flex overflow-x-auto border divide-x shadow-sm lg:overflow-hidden lg:flex-col lg:divide-x-0 lg:divide-y divide-hairline bg-canvas border-hairline rounded-2xl">
                        @foreach ($bagianList as $kodeBagian => $labelBagian)
                            <button type="button" wire:click="pilihBagian('{{ $kodeBagian }}')" wire:key="menu-{{ $kodeBagian }}"
                                @class([
                                    'px-4 py-2.5 text-sm lg:py-3 lg:text-base text-left whitespace-nowrap',
                                    'font-semibold bg-brand-green text-white' => $bagianAktif === $kodeBagian,
                                    'text-body hover:bg-surface-soft' => $bagianAktif !== $kodeBagian,
                                ])>
                                {{ $labelBagian }}
                            </button>
                        @endforeach
                    </nav>
                </aside>

                <div class="flex-1 min-w-0" wire:loading.class="opacity-50" wire:target="pilihBagian">
                    {{-- Judul bagian aktif; tinggi di layar lebar disamakan baris logo kiri supaya kartu sejajar. --}}
                    <div class="flex flex-col justify-end mb-4 lg:h-14 lg:mb-2">
                        <h2 class="text-xl font-bold leading-tight text-ink">{{ $bagianList[$bagianAktif] ?? '' }}</h2>
                        <div class="text-sm text-muted">{{ $keteranganBagian }}</div>
                    </div>
                    @if ($bagianAktif === 'rangkuman')
                        @php
                            $kunjunganAkhir = $rangkuman['kunjunganAkhir'];
                            $ringkasanAkhir = $rangkuman['ringkasanAkhir'];
                        @endphp
                        <div class="grid grid-cols-1 gap-4 text-sm lg:grid-cols-3">
                            <div class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <div class="text-xs font-semibold uppercase text-muted">Kunjungan</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $rangkuman['jumlahKunjungan'] }}</div>
                                <button type="button" wire:click="pilihBagian('kunjungan')" class="mt-1 font-semibold text-brand-green hover:underline">Lihat riwayat</button>
                            </div>
                            <div class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <div class="text-xs font-semibold uppercase text-muted">Hasil Laboratorium</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $rangkuman['jumlahLab'] }}</div>
                                <button type="button" wire:click="pilihBagian('laboratorium')" class="mt-1 font-semibold text-brand-green hover:underline">Lihat hasil</button>
                            </div>
                            <div class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <div class="text-xs font-semibold uppercase text-muted">Pemeriksaan Radiologi</div>
                                <div class="mt-1 text-2xl font-bold text-ink">{{ $rangkuman['jumlahRadiologi'] }}</div>
                                <button type="button" wire:click="pilihBagian('radiologi')" class="mt-1 font-semibold text-brand-green hover:underline">Lihat hasil</button>
                            </div>
                        </div>

                        @if ($kunjunganAkhir)
                            <div class="mt-4 text-sm p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <div class="flex flex-wrap items-center gap-2 mb-3">
                                    <span class="font-semibold text-ink">Kunjungan Terakhir</span>
                                    <x-badge variant="{{ $warnaLayananList[$kunjunganAkhir->layanan_status] ?? 'gray' }}">{{ $namaLayananList[$kunjunganAkhir->layanan_status] ?? $kunjunganAkhir->layanan_status }}</x-badge>
                                    <span class="font-mono text-muted">{{ $kunjunganAkhir->tgl_kunjungan }}</span>
                                    <span class="font-semibold text-ink">{{ $kunjunganAkhir->poli ?: '-' }}</span>
                                </div>
                                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                    <div>
                                        <div class="font-semibold text-ink">Alergi</div>
                                        <div class="whitespace-pre-line text-body">{{ ($ringkasanAkhir['alergi'] ?? '') ?: '-' }}</div>
                                    </div>
                                    <div>
                                        <div class="font-semibold text-ink">Diagnosis</div>
                                        @forelse ($ringkasanAkhir['diagnosisList'] ?? [] as $diagnosis)
                                            <div class="text-body"><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                        @empty
                                            <div class="whitespace-pre-line text-body">{{ ($ringkasanAkhir['diagnosisFreeText'] ?? '') ?: '-' }}</div>
                                        @endforelse
                                    </div>
                                    <div>
                                        <div class="font-semibold text-ink">Tanda Vital</div>
                                        <dl class="grid grid-cols-2 gap-x-4 gap-y-1 mt-1">
                                            @forelse ($ringkasanAkhir['tandaVitalList'] ?? [] as $labelTandaVital => $nilaiTandaVital)
                                                <div>
                                                    <dt class="text-xs text-muted">{{ $labelTandaVital }}</dt>
                                                    <dd class="font-mono text-body">{{ $nilaiTandaVital }}</dd>
                                                </div>
                                            @empty
                                                <div class="text-body">-</div>
                                            @endforelse
                                        </dl>
                                    </div>
                                </div>
                            </div>
                        @else
                            <div class="mt-4 text-sm text-center p-4 border shadow-sm bg-canvas border-hairline rounded-2xl text-muted">Belum ada data kunjungan.</div>
                        @endif
                    @elseif ($bagianAktif === 'diagnosis')
                        <div class="space-y-3 text-sm">
                            @forelse ($riwayatList as $kunjungan)
                                <div wire:key="{{ $bagianAktif }}-{{ $kunjungan['kunci'] }}" class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                    <div class="flex flex-wrap items-center gap-2 mb-2">
                                        <x-badge variant="{{ $warnaLayananList[$kunjungan['layanan']] ?? 'gray' }}">{{ $namaLayananList[$kunjungan['layanan']] ?? $kunjungan['layanan'] }}</x-badge>
                                        <span class="font-mono text-muted">{{ $kunjungan['tglKunjungan'] }}</span>
                                        <span class="font-semibold text-ink">{{ $kunjungan['poli'] ?: '-' }}</span>
                                    </div>
                                    @foreach ($kunjungan['isiList'] as $diagnosis)
                                        <div class="text-body"><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                    @endforeach
                                </div>
                            @empty
                                <div class="text-center p-4 border shadow-sm bg-canvas border-hairline rounded-2xl text-muted">Belum ada data.</div>
                            @endforelse
                            <div class="text-xs text-muted">Dari catatan diagnosis kunjungan terakhir.</div>
                        </div>
                    @elseif ($bagianAktif === 'obat')
                        {{-- E-resep dokter, 5 kunjungan per halaman (CLOB hanya halaman aktif). --}}
                        <div class="space-y-3 text-sm">
                            @forelse ($kunjunganList as $row)
                                @php
                                    $kunciKunjungan = $row->layanan_status . '-' . $row->txn_no;
                                    $lembarList = $eresepPerKunjungan[$kunciKunjungan] ?? [];
                                @endphp
                                <div wire:key="obat-{{ $kunciKunjungan }}" class="p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                    <div class="flex flex-wrap items-center gap-2 mb-2">
                                        <x-badge variant="{{ $warnaLayananList[$row->layanan_status] ?? 'gray' }}">{{ $namaLayananList[$row->layanan_status] ?? $row->layanan_status }}</x-badge>
                                        <span class="font-mono text-muted">{{ $row->tgl_kunjungan }}</span>
                                        <span class="font-semibold text-ink">{{ $row->poli ?: '-' }}</span>
                                    </div>
                                    @forelse ($lembarList as $lembar)
                                        <div @class(['pt-2 mt-2 border-t border-hairline' => !$loop->first])>
                                            @if ($lembar['tglResep'] !== '' && count($lembarList) > 1)
                                                <div class="mb-1 text-xs font-semibold text-muted">Resep {{ $lembar['tglResep'] }}</div>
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
                            <div class="text-xs text-muted">Resep yang ditulis dokter. Obat yang Anda terima dari apotek bisa berbeda merek atau jumlah.</div>
                            <div>{{ $kunjunganList->links() }}</div>
                        </div>
                    @elseif ($bagianAktif === 'laboratorium')
                        <div class="text-sm p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <ul class="divide-y divide-hairline">
                                    @forelse ($hasilPenunjang['lab'] as $lab)
                                        <li wire:key="penunjang-lab-{{ $lab['checkupNo'] }}" class="flex items-center gap-3 py-2">
                                            <div class="flex-1 min-w-0">
                                                <div class="font-mono text-xs text-muted">{{ $lab['tglPeriksa'] }}</div>
                                                <div class="text-body">{{ $lab['kelompok'] ?: 'Pemeriksaan laboratorium' }}</div>
                                            </div>
                                            <x-lihat-button wire:click="lihatHasilLab('{{ $lab['checkupNo'] }}')" label="Lihat Hasil" />
                                        </li>
                                    @empty
                                        <li class="py-2 text-muted">Belum ada hasil laboratorium.</li>
                                    @endforelse
                                </ul>
                        </div>
                    @elseif ($bagianAktif === 'radiologi')
                        <div class="text-sm p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
                                <ul class="divide-y divide-hairline">
                                    @forelse ($hasilPenunjang['radiologi'] as $radiologi)
                                        <li wire:key="penunjang-rad-{{ $radiologi['layanan'] }}-{{ $radiologi['txnNoDtl'] }}" class="flex flex-wrap items-center gap-2 py-2">
                                            <div class="flex-1 min-w-0">
                                                <div class="font-mono text-xs text-muted">{{ $radiologi['tglPeriksa'] }}</div>
                                                <div class="text-body">{{ $radiologi['pemeriksaan'] }}</div>
                                            </div>
                                            @if ($radiologi['hasilAda'])
                                                <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'bacaan')" label="Lihat Bacaan" />
                                            @else
                                                <x-badge variant="gray">Dalam proses</x-badge>
                                            @endif
                                            @if ($radiologi['fotoAda'])
                                                <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'foto')" label="Lihat Foto" />
                                            @endif
                                        </li>
                                    @empty
                                        <li class="py-2 text-muted">Belum ada pemeriksaan radiologi.</li>
                                    @endforelse
                                </ul>
                        </div>
                    @elseif ($bagianAktif === 'akses')
                        <div class="text-sm p-4 border shadow-sm bg-canvas border-hairline rounded-2xl">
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
                    @else
                        <div class="space-y-4">
                            @forelse ($kunjunganList as $row)
                                @php
                                    $kunciKunjungan = $row->layanan_status . '-' . $row->txn_no;
                                    $ringkasan = $ringkasanPerKunjungan[$kunciKunjungan] ?? [];
                                    $hasilLabList = $hasilLabPerKunjungan[$kunciKunjungan] ?? [];
                                    $radiologiList = $radiologiPerKunjungan[$kunciKunjungan] ?? [];
                                    $namaLayanan = match ($row->layanan_status) {
                                        'RJ' => 'Rawat Jalan',
                                        'UGD' => 'Gawat Darurat',
                                        'RI' => 'Rawat Inap',
                                        default => $row->layanan_status,
                                    };
                                @endphp
                                <div wire:key="kunjungan-{{ $kunciKunjungan }}"
                                    class="border shadow-sm bg-canvas border-hairline rounded-2xl">
                                    {{-- Kepala kunjungan: kolom poli dari rsview_ermstatus sudah memuat "dokter / poli". --}}
                                    <div class="flex flex-wrap items-center gap-2 px-4 py-3 border-b border-hairline">
                                        <x-badge variant="{{ $row->layanan_status === 'RI' ? 'purple' : ($row->layanan_status === 'UGD' ? 'danger' : 'info') }}">
                                            {{ $namaLayanan }}
                                        </x-badge>
                                        <span class="font-mono text-sm text-muted">{{ $row->tgl_kunjungan }}</span>
                                        <span class="text-sm font-semibold text-ink">{{ $row->poli ?: '-' }}</span>
                                    </div>

                                    <div class="grid grid-cols-1 gap-4 p-4 text-sm lg:grid-cols-3">
                                        {{-- Anamnesis & pemeriksaan --}}
                                        <div class="space-y-3">
                                            <div>
                                                <div class="font-semibold text-ink">Keluhan Utama</div>
                                                <div class="whitespace-pre-line text-body">{{ ($ringkasan['keluhanUtama'] ?? '') ?: '-' }}</div>
                                            </div>
                                            <div>
                                                <div class="font-semibold text-ink">Alergi</div>
                                                <div class="whitespace-pre-line text-body">{{ ($ringkasan['alergi'] ?? '') ?: '-' }}</div>
                                            </div>
                                            @if (!empty($ringkasan['tandaVitalList']))
                                                <div>
                                                    <div class="font-semibold text-ink">Tanda Vital</div>
                                                    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 mt-1">
                                                        @foreach ($ringkasan['tandaVitalList'] as $labelTandaVital => $nilaiTandaVital)
                                                            <div>
                                                                <dt class="text-xs text-muted">{{ $labelTandaVital }}</dt>
                                                                <dd class="font-mono text-body">{{ $nilaiTandaVital }}</dd>
                                                            </div>
                                                        @endforeach
                                                    </dl>
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Diagnosis & tindakan --}}
                                        <div class="space-y-3">
                                            <div>
                                                <div class="font-semibold text-ink">Diagnosis</div>
                                                <div class="text-body">
                                                    @forelse ($ringkasan['diagnosisList'] ?? [] as $diagnosis)
                                                        <div><span class="font-mono">{{ $diagnosis['kode'] }}</span> {{ $diagnosis['nama'] }}</div>
                                                    @empty
                                                        @if (blank($ringkasan['diagnosisFreeText'] ?? ''))
                                                            <span class="text-muted">-</span>
                                                        @endif
                                                    @endforelse
                                                    @if (filled($ringkasan['diagnosisFreeText'] ?? ''))
                                                        <div class="whitespace-pre-line">{{ $ringkasan['diagnosisFreeText'] }}</div>
                                                    @endif
                                                </div>
                                            </div>
                                            @if (!empty($ringkasan['tindakanList']))
                                                <div>
                                                    <div class="font-semibold text-ink">Tindakan</div>
                                                    <ul class="list-disc list-inside text-body">
                                                        @foreach ($ringkasan['tindakanList'] as $namaTindakan)
                                                            <li>{{ $namaTindakan }}</li>
                                                        @endforeach
                                                    </ul>
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Obat & tindak lanjut --}}
                                        <div class="space-y-3">
                                            @if ($row->layanan_status !== 'RI')
                                                <div>
                                                    <div class="font-semibold text-ink">Obat / Terapi</div>
                                                    <div class="break-words whitespace-pre-line text-body">{{ ($ringkasan['terapi'] ?? '') ?: '-' }}</div>
                                                </div>
                                            @endif
                                            <div>
                                                <div class="font-semibold text-ink">Tindak Lanjut</div>
                                                <div class="text-body">
                                                    {{ ($ringkasan['tindakLanjut'] ?? '') ?: '-' }}
                                                    @if (filled($ringkasan['tglPulang'] ?? ''))
                                                        <div class="text-muted">Pulang {{ $ringkasan['tglPulang'] }}</div>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    @if (filled($ringkasan['resumeMedis'] ?? ''))
                                        <div class="px-4 pb-4 text-sm">
                                            <div class="font-semibold text-ink">Resume Medis</div>
                                            <div class="p-3 mt-1 break-words whitespace-pre-line border rounded-lg text-body border-hairline bg-surface-soft">{{ $ringkasan['resumeMedis'] }}</div>
                                        </div>
                                    @endif

                                    @if (!empty($hasilLabList))
                                        <div class="px-4 pb-4 text-sm">
                                            <div class="mb-1 font-semibold text-ink">Hasil Laboratorium</div>
                                            <div class="overflow-x-auto border rounded-lg border-hairline">
                                                <table class="w-full min-w-[36rem]">
                                                    <thead class="text-xs text-left uppercase bg-surface-soft text-muted">
                                                        <tr>
                                                            <th class="px-3 py-2 w-[40%]">Pemeriksaan</th>
                                                            <th class="px-3 py-2 w-[20%]">Hasil</th>
                                                            <th class="px-3 py-2 w-[25%]">Nilai Rujukan</th>
                                                            <th class="px-3 py-2 w-[15%]">Keterangan</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-hairline">
                                                        @foreach (collect($hasilLabList)->groupBy('kelompok') as $namaKelompok => $hasilKelompokList)
                                                            <tr class="bg-surface-soft">
                                                                <td colspan="4" class="px-3 py-1.5 text-xs font-semibold uppercase text-body">
                                                                    {{ $namaKelompok }}
                                                                    <span class="font-normal normal-case text-muted">· {{ $hasilKelompokList->first()['tglPeriksa'] }}</span>
                                                                </td>
                                                            </tr>
                                                            @foreach ($hasilKelompokList as $hasilLab)
                                                                <tr>
                                                                    <td class="px-3 py-1.5 text-body">{{ $hasilLab['pemeriksaan'] }}</td>
                                                                    <td @class(['px-3 py-1.5 font-mono', 'font-bold text-red-700' => $hasilLab['diLuarNormal'], 'text-ink' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['hasil'] }}</td>
                                                                    <td class="px-3 py-1.5 text-muted">{{ $hasilLab['nilaiRujukan'] }}</td>
                                                                    <td @class(['px-3 py-1.5', 'font-semibold text-red-700' => $hasilLab['diLuarNormal'], 'text-body' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['keterangan'] }}</td>
                                                                </tr>
                                                            @endforeach
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                            <div class="mt-1 text-xs text-muted">Hanya hasil yang sudah selesai diperiksa. Konsultasikan arti hasil dengan dokter Anda.</div>
                                        </div>
                                    @endif

                                    @if (!empty($radiologiList))
                                        <div class="px-4 pb-4 text-sm">
                                            <div class="mb-1 font-semibold text-ink">Pemeriksaan Radiologi</div>
                                            <ul class="space-y-1">
                                                @foreach ($radiologiList as $radiologi)
                                                    <li class="flex flex-wrap items-center gap-2">
                                                        <span class="text-body">{{ $radiologi['pemeriksaan'] }}</span>
                                                        <span class="font-mono text-xs text-muted">{{ $radiologi['tglPeriksa'] }}</span>
                                                        @if ($radiologi['hasilAda'])
                                                            <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'bacaan')" label="Lihat Bacaan" />
                                                        @else
                                                            <x-badge variant="gray">Dalam proses</x-badge>
                                                        @endif
                                                        @if ($radiologi['fotoAda'])
                                                            <x-lihat-button wire:click="lihatBerkas('{{ $radiologi['layanan'] }}', '{{ $radiologi['txnNoDtl'] }}', 'foto')" label="Lihat Foto" />
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                </div>
                            @empty
                                <div class="p-6 text-sm text-center border bg-canvas border-hairline rounded-2xl text-muted">
                                    Belum ada data kunjungan.
                                </div>
                            @endforelse
                        </div>

                        <div class="mt-4">
                            {{ $kunjunganList->links() }}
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
                            <div class="p-4 text-sm">
                                <div class="overflow-x-auto border rounded-lg bg-canvas border-hairline">
                                    <table class="w-full min-w-[36rem]">
                                        <thead class="text-xs text-left uppercase bg-surface-soft text-muted">
                                            <tr>
                                                <th class="px-3 py-2 w-[40%]">Pemeriksaan</th>
                                                <th class="px-3 py-2 w-[20%]">Hasil</th>
                                                <th class="px-3 py-2 w-[25%]">Nilai Rujukan</th>
                                                <th class="px-3 py-2 w-[15%]">Keterangan</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-hairline">
                                            @foreach (collect($panelTampil['hasilList'])->groupBy('kelompok') as $namaKelompok => $hasilKelompokList)
                                                <tr class="bg-surface-soft">
                                                    <td colspan="4" class="px-3 py-1.5 text-xs font-semibold uppercase text-body">{{ $namaKelompok }}</td>
                                                </tr>
                                                @foreach ($hasilKelompokList as $hasilLab)
                                                    <tr>
                                                        <td class="px-3 py-1.5 text-body">{{ $hasilLab['pemeriksaan'] }}</td>
                                                        <td @class(['px-3 py-1.5 font-mono', 'font-bold text-red-700' => $hasilLab['diLuarNormal'], 'text-ink' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['hasil'] }}</td>
                                                        <td class="px-3 py-1.5 text-muted">{{ $hasilLab['nilaiRujukan'] }}</td>
                                                        <td @class(['px-3 py-1.5', 'font-semibold text-red-700' => $hasilLab['diLuarNormal'], 'text-body' => !$hasilLab['diLuarNormal']])>{{ $hasilLab['keterangan'] }}</td>
                                                    </tr>
                                                @endforeach
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="mt-2 text-xs text-muted">Konsultasikan arti hasil dengan dokter Anda.</div>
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
