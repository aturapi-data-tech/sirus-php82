<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Support\DetailKunjungan;
use App\Support\KelengkapanEmr;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Http\Traits\Txn\Rj\EmrCompletenessRJTrait;

/**
 * Kelengkapan EMR RJ — SATU layar untuk % EMR, isi tiap butir, dan detail kunjungan (sejak 2026-12-24).
 * Modal Detail Kunjungan RJ (⚡info-kunjungan-rj, Pelayanan RJ) digabung ke sini lalu dihapus. Dua tab
 * (x-kelengkapan-emr.tab-medis-administrasi), keduanya terlihat SEMUA yang membuka modal:
 *   - Medis: isi EMR per butir ('nilai' di collectChecklistRJ) + prosedur, kontrol, alur waktu pelayanan;
 *   - Pendaftaran & Administrasi: data daftar, masuk BPJS, SEP, status kasir & rincian biaya
 *     (dokter/perawat/apoteker ikut mengecek tindakan yang belum dimasukkan admin).
 * Dipasang di Pelayanan RJ & Antrian Apotek RJ (Daftar RJ tidak, sejak 2026-12-24).
 */
new class extends Component {
    use EmrRJTrait, EmrCompletenessRJTrait;

    public ?int $rjNo = null;
    public string $namaPasien = '';
    public array $pct = ['emr' => 0, 'sections' => ['s' => 0, 'o' => 0, 'a' => 0, 'p' => 0, 'n' => 0], 'koding' => null];
    public array $checklist = [];
    public array $snomed = [];
    /** [kelompok => [judulBagian => [label => teks]]] — payload kecil, bukan JSON EMR utuh. */
    public array $detailKunjungan = [];
    /** Kartu ringkasan tab Pendaftaran & Administrasi (lihat props x-kelengkapan-emr.tab-medis-administrasi). */
    public array $ringkasan = [];

    #[On('open-info-kelengkapan-emr-rj')]
    public function open(int $rjNo): void
    {
        $this->rjNo = $rjNo;
        $dataDaftarRj = $this->findDataRJ($rjNo) ?? [];
        $this->namaPasien = trim(($dataDaftarRj['regNo'] ?? '') . ' · ' . ($dataDaftarRj['regName'] ?? ''), ' ·');
        $this->pct = $this->calculateEmrPercentRJ($dataDaftarRj);
        $this->checklist = $this->collectChecklistRJ($dataDaftarRj);
        $this->snomed = KelengkapanEmr::kodingSatuSehat($dataDaftarRj['anamnesa'] ?? [])['items'];

        $isBpjs = ($dataDaftarRj['klaimStatus'] ?? '') === 'BPJS' || ($dataDaftarRj['klaimId'] ?? '') === 'JM';
        $jenisMasuk = $isBpjs ? match ((string) ($dataDaftarRj['kunjunganId'] ?? '')) {
            // Label sama dgn kunjunganOptions di daftar-rj-actions.
            '1' => 'Rujukan FKTP',
            '2' => 'Rujukan Internal',
            '3' => 'Kontrol',
            '4' => 'Rujukan Antar RS',
            default => null,
        } : null;
        $statusKasir = match ($dataDaftarRj['rjStatus'] ?? null) {
            'A' => ['Menunggu Pembayaran', 'warning'],
            'L' => ['Selesai Pembayaran', 'success'],
            'I' => ['Transfer UGD', 'info'],
            'F' => ['Batal', 'danger'],
            default => null,
        };
        $administrasi = $this->susunAdministrasi($rjNo, $dataDaftarRj, $statusKasir);

        $this->detailKunjungan = DetailKunjungan::buangNilaiKosong([
            'Di Luar Hitungan %' => $this->susunDiLuarHitungan($dataDaftarRj),
            'Pendaftaran' => $this->susunPendaftaran($dataDaftarRj, $isBpjs, $jenisMasuk),
            'Administrasi' => $administrasi['bagian'],
        ]);
        $this->ringkasan = [
            'judul' => DetailKunjungan::gabung([$dataDaftarRj['poliDesc'] ?? null, $dataDaftarRj['drDesc'] ?? null]),
            'subjudul' => $dataDaftarRj['rjDate'] ?? null,
            'badgeList' => array_values(array_filter([
                filled($dataDaftarRj['klaimStatus'] ?? null) ? [$dataDaftarRj['klaimStatus'], $dataDaftarRj['klaimStatus'] === 'BPJS' ? 'success' : 'gray'] : null,
                $jenisMasuk ? [$jenisMasuk, 'info'] : null,
                isset($dataDaftarRj['AdministrasiRj']) ? ['Administrasi ✓', 'success'] : ['Administrasi belum', 'gray'],
                $statusKasir ? ['Kasir: ' . $statusKasir[0], $statusKasir[1]] : null,
            ])),
            'sisaTagihan' => $administrasi['sisa'],
        ];

        $this->dispatch('open-modal', name: 'info-kelengkapan-emr-rj');
    }

    /** Medis di luar hitungan %: prosedur, kontrol, alur waktu pelayanan (label taskId = grid Pelayanan RJ). */
    private function susunDiLuarHitungan(array $dataDaftarRj): array
    {
        $kontrol = $dataDaftarRj['kontrol'] ?? [];
        $isKontrol = ($dataDaftarRj['perencanaan']['tindakLanjut']['tindakLanjut'] ?? null) === 'Kontrol';
        $taskId = $dataDaftarRj['taskIdPelayanan'] ?? [];
        $menit = fn(string $dari, string $sampai) => DetailKunjungan::menitAntara($taskId[$dari] ?? null, $taskId[$sampai] ?? null);

        return [
            'Prosedur & Kontrol' => [
                'Prosedur' => DetailKunjungan::teksProsedur($dataDaftarRj),
                'Kontrol' => $isKontrol
                    ? DetailKunjungan::gabung([
                        $kontrol['tglKontrol'] ?? null,
                        $kontrol['poliKontrolDesc'] ?? ($kontrol['poliKontrol'] ?? null),
                        $kontrol['drKontrolDesc'] ?? ($kontrol['drKontrol'] ?? null),
                    ])
                    : null,
                'No SKDP BPJS' => $kontrol['noSKDPBPJS'] ?? null,
            ],
            'Waktu Pelayanan' => [
                'Alur' => DetailKunjungan::alurWaktuPelayanan($taskId, [
                    'taskId3' => 'Daftar',
                    'taskId4' => 'Masuk Poli',
                    'taskId5' => 'Keluar Poli',
                    'taskId6' => 'Masuk Apotek',
                    'taskId7' => 'Keluar Apotek',
                ]),
                'Durasi' => DetailKunjungan::gabung([
                    ($tunggu = $menit('taskId3', 'taskId4')) !== null ? 'tunggu poli ' . DetailKunjungan::teksMenit($tunggu) : null,
                    ($layanan = $menit('taskId4', 'taskId5')) !== null ? 'di poli ' . DetailKunjungan::teksMenit($layanan) : null,
                    ($apotek = $menit('taskId6', 'taskId7')) !== null ? 'layanan apotek ' . DetailKunjungan::teksMenit($apotek) : null,
                    ($total = $menit('taskId3', filled($taskId['taskId7'] ?? null) ? 'taskId7' : 'taskId5')) !== null ? 'total ' . DetailKunjungan::teksMenit($total) : null,
                ]),
                'Batal' => $taskId['taskId99'] ?? null,
            ],
        ];
    }

    /** Pendaftaran: data daftar, masuk BPJS, SEP (dua terakhir hanya pasien BPJS / JKN Mobile). */
    private function susunPendaftaran(array $dataDaftarRj, bool $isBpjs, ?string $jenisMasuk): array
    {
        $bagian = [
            'Data Pendaftaran' => [
                'Kunjungan' => DetailKunjungan::gabung([
                    $dataDaftarRj['rjDate'] ?? null,
                    filled($dataDaftarRj['shift'] ?? null) ? 'Shift ' . $dataDaftarRj['shift'] : null,
                    filled($dataDaftarRj['noAntrian'] ?? null) ? 'Antrian ' . $dataDaftarRj['noAntrian'] : null,
                ]),
                'Poli' => DetailKunjungan::gabung([$dataDaftarRj['poliDesc'] ?? null, $dataDaftarRj['drDesc'] ?? null], ' — '),
                'Klaim' => $dataDaftarRj['klaimStatus'] ?? null,
            ],
        ];
        if (!$isBpjs) {
            return $bagian;
        }

        $bagian['Masuk BPJS'] = [
            'Jenis Masuk' => DetailKunjungan::gabung([
                $jenisMasuk,
                match ((string) ($dataDaftarRj['kunjunganId'] ?? '')) {
                    '2' => $dataDaftarRj['internal12Desc'] ?? null,
                    '3' => $dataDaftarRj['kontrol12Desc'] ?? null,
                    default => null,
                },
                !empty($dataDaftarRj['postInap']) ? 'Post Inap' : null,
            ]),
            'No Booking' => $dataDaftarRj['noBooking'] ?? null,
            'No Referensi' => $dataDaftarRj['noReferensi'] ?? null,
        ];
        $bagian['SEP'] = DetailKunjungan::bagianSep($dataDaftarRj, $dataDaftarRj['rjDate'] ?? null);

        return $bagian;
    }

    /**
     * Administrasi: status, resep, rincian biaya (query DB langsung, sama dgn kasir RJ).
     *
     * @return array{bagian: array, sisa: int}
     */
    private function susunAdministrasi(int $rjNo, array $dataDaftarRj, ?array $statusKasir): array
    {
        $statusResep = $dataDaftarRj['statusResep'] ?? [];
        $jumlahNonRacikan = count($dataDaftarRj['eresep'] ?? []);
        $jumlahRacikan = collect($dataDaftarRj['eresepRacikan'] ?? [])->pluck('noRacikan')->filter()->unique()->count();

        // Komponen biaya = calculateRJCosts (dipakai kasir & transfer RJ→UGD), urutan & label ikut layar Administrasi.
        $biaya = $this->calculateRJCosts($rjNo);
        $rincianBiaya = DetailKunjungan::rincianBiaya($biaya, [
            'rsAdmin' => 'Admin RS',
            'rjAdmin' => 'Admin RJ',
            'poliPrice' => 'Poli',
            'actdPrice' => 'Jasa Dokter',
            'actpPrice' => 'Jasa Medis',
            'actePrice' => 'Jasa Karyawan',
            'obat' => 'Obat',
            'lab' => 'Laboratorium',
            'rad' => 'Radiologi',
            'kamarOperasi' => 'Tindakan Operasi',
            'other' => 'Lain-lain',
        ], array_sum($biaya),
            (int) DB::table('rstxn_rjhdrs')->where('rj_no', $rjNo)->value('rj_diskon'),
            (int) DB::table('rstxn_rjcashins')->where('rj_no', $rjNo)->sum('rjc_nominal'));

        return [
            'bagian' => [
                'Status' => [
                    'Administrasi' => isset($dataDaftarRj['AdministrasiRj'])
                        ? DetailKunjungan::gabung([$dataDaftarRj['AdministrasiRj']['userLog'] ?? null, $dataDaftarRj['AdministrasiRj']['userLogDate'] ?? null])
                        : 'Belum diselesaikan',
                    'Kasir' => $statusKasir[0] ?? null,
                    'E-Resep' => $jumlahNonRacikan || $jumlahRacikan ? $jumlahNonRacikan . ' obat non-racikan · ' . $jumlahRacikan . ' racikan' : null,
                    'Status Resep' => DetailKunjungan::gabung([
                        match ($statusResep['status'] ?? null) {
                            'DITUNGGU' => 'Ditunggu',
                            'DITINGGAL' => 'Ditinggal',
                            default => null,
                        },
                        $statusResep['keterangan'] ?? null,
                        filled($statusResep['userLog'] ?? null) ? 'dicatat ' . DetailKunjungan::gabung([$statusResep['userLog'], $statusResep['userLogDate'] ?? null], ', ') : null,
                    ]),
                ],
                'Rincian Biaya' => $rincianBiaya['rincian'],
            ],
            'sisa' => $rincianBiaya['sisa'],
        ];
    }
};

?>

{{--
    Modal Kelengkapan EMR Rawat Jalan = % EMR + isi tiap butir + detail kunjungan (pengganti Detail Kunjungan RJ).
    Dibuka via event `open-info-kelengkapan-emr-rj` dengan parameter rjNo.
    Sumber bobot & field WAJIB: App\Http\Traits\Txn\Rj\EmrCompletenessRJTrait (isi butir = 'nilai').
--}}

<div>
    <x-modal name="info-kelengkapan-emr-rj" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-4rem)]">

            <x-modul-dokumen.header :judul="'Kelengkapan EMR — No. RJ ' . ($rjNo ?? '-')" ikon="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                jalur="RJ" namaModal="info-kelengkapan-emr-rj">
                {{ $namaPasien !== '' ? $namaPasien : 'Status pasien saat ini & panduan kriteria 100%.' }}
            </x-modul-dokumen.header>

            @if ($rjNo)
                <x-kelengkapan-emr.tab-medis-administrasi :pct="$pct" :checklist="$checklist" :snomed="$snomed"
                    :nama="['s' => 'Anamnesa', 'o' => 'Pemeriksaan', 'a' => 'Diagnosa', 'p' => 'Perencanaan', 'n' => 'Penilaian']"
                    :detail="$detailKunjungan" :ringkasan="$ringkasan" namaModal="info-kelengkapan-emr-rj">
                    <x-slot:catatan>
                        <p><span class="font-semibold">Kode SNOMED untuk Keluhan Utama</span> <strong>ikut dihitung</strong> di bagian Anamnesa. Kodenya diisi coder di layar Coding SATUSEHAT sesudah pelayanan. Kode Alergi <strong>belum</strong> ikut dihitung; blok Coding SATUSEHAT di atas hanya menunjukkan mana yang sudah dikode.</p>
                        <p><span class="font-semibold">Kondisi Saat Pulang</span> (Perencanaan) dinilai untuk kunjungan mulai 28/10/2026.</p>
                        <p>Kolom bertanda <strong>opsional</strong> (keluhan penyerta, riwayat keluarga/pengobatan, status psikologis, SpO2, GDA, prognosis) tampil sebagai pengingat — <strong>tidak dihitung</strong> ke persentase.</p>
                    </x-slot:catatan>
                </x-kelengkapan-emr.tab-medis-administrasi>
            @endif

            <div class="sticky bottom-0 z-10 flex justify-end px-6 py-2 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <x-secondary-button type="button" class="gap-1"
                    x-on:click="$dispatch('close-modal', { name: 'info-kelengkapan-emr-rj' })">
                    <x-ikon nama="setujui" />
                    Mengerti
                </x-secondary-button>
            </div>

        </div>
    </x-modal>
</div>
