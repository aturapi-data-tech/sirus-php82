<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Support\DetailKunjungan;
use App\Support\KelengkapanEmr;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Txn\Ugd\EmrCompletenessUGDTrait;

/**
 * Kelengkapan EMR UGD — % EMR, isi tiap butir, dan detail kunjungan dalam dua tab (2026-12-24, pola RJ;
 * x-kelengkapan-emr.tab-medis-administrasi). Keduanya terlihat SEMUA yang membuka modal:
 *   - Medis: isi EMR per butir ('nilai' di collectChecklistUGD) + prosedur, alur waktu pelayanan;
 *   - Pendaftaran & Administrasi: data daftar, SEP, status kasir & rincian biaya (sama dgn kasir UGD).
 * Dipasang di Pelayanan UGD & Antrian Apotek UGD (Daftar UGD tidak, sejak 2026-12-24).
 */
new class extends Component {
    use EmrUGDTrait, EmrCompletenessUGDTrait;

    public ?int $rjNo = null;
    public string $namaPasien = '';
    public array $pct = ['emr' => 0, 'sections' => ['s' => 0, 'o' => 0, 'a' => 0, 'p' => 0, 'n' => 0, 't' => 0], 'koding' => null];
    public array $checklist = [];
    public array $snomed = [];
    /** [kelompok => [judulBagian => [label => teks]]] — payload kecil, bukan JSON EMR utuh. */
    public array $detailKunjungan = [];
    /** Kartu ringkasan tab Pendaftaran & Administrasi (lihat props x-kelengkapan-emr.tab-medis-administrasi). */
    public array $ringkasan = [];

    #[On('open-info-kelengkapan-emr-ugd')]
    public function open(int $rjNo): void
    {
        $this->rjNo = $rjNo;
        $dataDaftarUgd = $this->findDataUGD($rjNo) ?? [];
        $this->namaPasien = trim(($dataDaftarUgd['regNo'] ?? '') . ' · ' . ($dataDaftarUgd['regName'] ?? ''), ' ·');
        $this->pct = $this->calculateEmrPercentUGD($dataDaftarUgd);
        $this->checklist = $this->collectChecklistUGD($dataDaftarUgd);
        $this->snomed = KelengkapanEmr::kodingSatuSehat($dataDaftarUgd['anamnesa'] ?? [])['items'];

        // Label sama dgn kolom status Daftar UGD (role non dokter/perawat).
        $statusKasir = match ($dataDaftarUgd['rjStatus'] ?? null) {
            'A' => ['Menunggu Pembayaran', 'warning'],
            'L' => ['Selesai Pembayaran', 'success'],
            'I' => ['Transfer Inap', 'info'],
            'F' => ['Batal', 'danger'],
            default => null,
        };
        $logAdministrasiTerakhir = collect($dataDaftarUgd['AdministrasiUGD']['userLogs'] ?? [])->filter(fn($log) => is_array($log))->last();
        $administrasi = $this->susunAdministrasi($rjNo, $dataDaftarUgd, $statusKasir, $logAdministrasiTerakhir);

        $this->detailKunjungan = DetailKunjungan::buangNilaiKosong([
            'Di Luar Hitungan %' => $this->susunDiLuarHitungan($dataDaftarUgd),
            'Pendaftaran' => $this->susunPendaftaran($dataDaftarUgd),
            'Administrasi' => $administrasi['bagian'],
        ]);
        $this->ringkasan = [
            'judul' => DetailKunjungan::gabung([$dataDaftarUgd['poliDesc'] ?? null, $dataDaftarUgd['drDesc'] ?? null]),
            'subjudul' => $dataDaftarUgd['rjDate'] ?? null,
            'badgeList' => array_values(array_filter([
                filled($dataDaftarUgd['klaimStatus'] ?? null) ? [$dataDaftarUgd['klaimStatus'], $dataDaftarUgd['klaimStatus'] === 'BPJS' ? 'success' : 'gray'] : null,
                filled($dataDaftarUgd['entryDesc'] ?? null) ? [$dataDaftarUgd['entryDesc'], 'info'] : null,
                $logAdministrasiTerakhir ? ['Administrasi ✓', 'success'] : ['Administrasi belum', 'gray'],
                $statusKasir ? ['Kasir: ' . $statusKasir[0], $statusKasir[1]] : null,
            ])),
            'sisaTagihan' => $administrasi['sisa'],
        ];

        $this->dispatch('open-modal', name: 'info-kelengkapan-emr-ugd');
    }

    /** Medis di luar hitungan %: prosedur & alur waktu pelayanan (taskIdPelayanan, skill bpjs-antrean-task-id). */
    private function susunDiLuarHitungan(array $dataDaftarUgd): array
    {
        $taskId = $dataDaftarUgd['taskIdPelayanan'] ?? [];
        $menit = fn(string $dari, string $sampai) => DetailKunjungan::menitAntara($taskId[$dari] ?? null, $taskId[$sampai] ?? null);

        return [
            'Prosedur' => [
                'Prosedur' => DetailKunjungan::teksProsedur($dataDaftarUgd),
            ],
            'Waktu Pelayanan' => [
                'Alur' => DetailKunjungan::alurWaktuPelayanan($taskId, [
                    'taskId3' => 'Daftar',
                    'taskId4' => 'Mulai Dilayani',
                    'taskId5' => 'Selesai Dilayani',
                    'taskId6' => 'Masuk Apotek',
                    'taskId7' => 'Keluar Apotek',
                ]),
                'Durasi' => DetailKunjungan::gabung([
                    ($tunggu = $menit('taskId3', 'taskId4')) !== null ? 'tunggu dilayani ' . DetailKunjungan::teksMenit($tunggu) : null,
                    ($layanan = $menit('taskId4', 'taskId5')) !== null ? 'dilayani ' . DetailKunjungan::teksMenit($layanan) : null,
                    ($apotek = $menit('taskId6', 'taskId7')) !== null ? 'layanan apotek ' . DetailKunjungan::teksMenit($apotek) : null,
                ]),
                'Batal' => $taskId['taskId99'] ?? null,
            ],
        ];
    }

    /** Pendaftaran: data daftar + SEP (pasien BPJS). */
    private function susunPendaftaran(array $dataDaftarUgd): array
    {
        $bagian = [
            'Data Pendaftaran' => [
                'Kunjungan' => DetailKunjungan::gabung([
                    $dataDaftarUgd['rjDate'] ?? null,
                    filled($dataDaftarUgd['shift'] ?? null) ? 'Shift ' . $dataDaftarUgd['shift'] : null,
                    filled($dataDaftarUgd['noAntrian'] ?? null) ? 'Antrian ' . $dataDaftarUgd['noAntrian'] : null,
                ]),
                'Poli' => DetailKunjungan::gabung([$dataDaftarUgd['poliDesc'] ?? null, $dataDaftarUgd['drDesc'] ?? null], ' — '),
                'Cara Masuk' => $dataDaftarUgd['entryDesc'] ?? null,
                'Klaim' => $dataDaftarUgd['klaimStatus'] ?? null,
                'No Referensi' => $dataDaftarUgd['noReferensi'] ?? null,
            ],
        ];
        if (($dataDaftarUgd['klaimStatus'] ?? '') === 'BPJS' || filled($dataDaftarUgd['sep']['noSep'] ?? null)) {
            $bagian['SEP'] = DetailKunjungan::bagianSep($dataDaftarUgd, $dataDaftarUgd['rjDate'] ?? null);
        }

        return $bagian;
    }

    /**
     * Administrasi: status, resep, rincian biaya — total sama dgn kasir UGD (calculateUGDCosts + transfer RJ→UGD).
     *
     * @return array{bagian: array, sisa: int}
     */
    private function susunAdministrasi(int $rjNo, array $dataDaftarUgd, ?array $statusKasir, ?array $logAdministrasiTerakhir): array
    {
        $statusResep = $dataDaftarUgd['statusResep'] ?? [];
        $jumlahNonRacikan = count($dataDaftarUgd['eresep'] ?? []);
        $jumlahRacikan = collect($dataDaftarUgd['eresepRacikan'] ?? [])->pluck('noRacikan')->filter()->unique()->count();

        $biaya = $this->calculateUGDCosts($rjNo);
        // Biaya bawaan transfer RJ→UGD (pos "Transfer") — rumus sama dgn kasir-ugd hitungTotal().
        $biaya['transferRj'] = (int) DB::table('rstxn_ugdtempadmins')
            ->where('rj_no', $rjNo)
            ->selectRaw('nvl(sum(rj_admin + poli_price + acte_price + actp_price + actd_price + obat + lab + rad + other + rs_admin + nvl(ok,0)), 0) as total')
            ->value('total');
        $rincianBiaya = DetailKunjungan::rincianBiaya($biaya, [
            'rsAdmin' => 'RS Admin',
            'rjAdmin' => 'Admin OB',
            'poliPrice' => 'Uang Periksa',
            'actePrice' => 'Jasa Karyawan',
            'actdPrice' => 'Jasa Dokter',
            'actpPrice' => 'Jasa Medis',
            'obat' => 'Obat',
            'lab' => 'Laboratorium',
            'rad' => 'Radiologi',
            'kamarOperasi' => 'Tindakan Operasi',
            'other' => 'Lain-Lain',
            'transferRj' => 'Transfer',
        ], array_sum($biaya),
            (int) DB::table('rstxn_ugdhdrs')->where('rj_no', $rjNo)->value('rj_diskon'),
            (int) DB::table('rstxn_ugdcashins')->where('rj_no', $rjNo)->sum('rjc_nominal'));

        return [
            'bagian' => [
                'Status' => [
                    'Administrasi' => $logAdministrasiTerakhir
                        ? DetailKunjungan::gabung([$logAdministrasiTerakhir['userLogDesc'] ?? null, $logAdministrasiTerakhir['userLog'] ?? null, $logAdministrasiTerakhir['userLogDate'] ?? null])
                        : 'Belum ada catatan administrasi',
                    'Kasir' => $statusKasir[0] ?? null,
                    'E-Resep' => $jumlahNonRacikan || $jumlahRacikan ? $jumlahNonRacikan . ' obat non-racikan · ' . $jumlahRacikan . ' racikan' : null,
                    'Status Resep' => DetailKunjungan::gabung([
                        match ($statusResep['status'] ?? null) {
                            'DITUNGGU' => 'Ditunggu',
                            'DITINGGAL' => 'Ditinggal',
                            default => null,
                        },
                        $statusResep['keterangan'] ?? null,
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
    Modal Kelengkapan EMR UGD = % EMR + isi tiap butir + detail kunjungan (dua tab).
    Dibuka via event `open-info-kelengkapan-emr-ugd` dengan parameter rjNo.
    Sumber bobot & field WAJIB: App\Http\Traits\Txn\Ugd\EmrCompletenessUGDTrait (isi butir = 'nilai').
--}}

<div>
    <x-modal name="info-kelengkapan-emr-ugd" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-4rem)]">

            <x-modul-dokumen.header :judul="'Kelengkapan EMR — No. RJ ' . ($rjNo ?? '-')" ikon="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                jalur="UGD" namaModal="info-kelengkapan-emr-ugd">
                {{ $namaPasien !== '' ? $namaPasien : 'Status pasien saat ini & panduan kriteria 100%.' }}
            </x-modul-dokumen.header>

            @if ($rjNo)
                <x-kelengkapan-emr.tab-medis-administrasi :pct="$pct" :checklist="$checklist" :snomed="$snomed"
                    :nama="['s' => 'Anamnesa', 'o' => 'Pemeriksaan', 'a' => 'Diagnosa', 'p' => 'Perencanaan', 'n' => 'Penilaian', 't' => 'Triase']"
                    :detail="$detailKunjungan" :ringkasan="$ringkasan" namaModal="info-kelengkapan-emr-ugd">
                    <x-slot:catatan>
                        <p><span class="font-semibold">Coding SATUSEHAT</span> (Keluhan Utama &amp; Alergi) <strong>tidak</strong> masuk persentase EMR sejak 28/10/2026 — kode diisi coder di layar Coding SATUSEHAT sesudah pelayanan.</p>
                        <p><span class="font-semibold">Kondisi Saat Keluar</span> (Perencanaan) dinilai untuk kunjungan mulai 28/10/2026.</p>
                        <p>Kolom bertanda <strong>opsional</strong> (riwayat keluarga, status psikologis, kedatangan, SpO2, GDA) tampil sebagai pengingat — <strong>tidak dihitung</strong> ke persentase. Modul observasi/obat-cairan/rujukan/transfer bersifat opsional.</p>
                    </x-slot:catatan>
                </x-kelengkapan-emr.tab-medis-administrasi>
            @endif

            <div class="sticky bottom-0 z-10 flex justify-end px-6 py-2 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <x-secondary-button type="button" class="gap-1"
                    x-on:click="$dispatch('close-modal', { name: 'info-kelengkapan-emr-ugd' })">
                    <x-ikon nama="setujui" />
                    Mengerti
                </x-secondary-button>
            </div>

        </div>
    </x-modal>
</div>
