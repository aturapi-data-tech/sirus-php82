<?php

use Carbon\Carbon;
use Livewire\Component;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Support\AnamnesaRi;
use App\Support\DetailKunjungan;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Txn\Ri\EmrCompletenessRITrait;

/**
 * Kelengkapan EMR RI — % EMR, isi tiap butir, dan detail rawat inap dalam dua tab (2026-12-24, pola RJ;
 * x-kelengkapan-emr.tab-medis-administrasi). Keduanya terlihat SEMUA yang membuka modal:
 *   - Medis: isi EMR per butir ('nilai' di collectChecklistRI) + rawat inap (masuk/pulang, kamar, Leveling Dokter),
 *     prosedur, kontrol pasca pulang;
 *   - Pendaftaran & Administrasi: data masuk, SPRI, SEP, status pulang & rincian biaya (rumus = kasir RI).
 * Dipasang di Pelayanan RI & Antrian Resep RI (Daftar RI tidak, sejak 2026-12-24).
 */
new class extends Component {
    use EmrRITrait, EmrCompletenessRITrait;

    public ?int $riHdrNo = null;
    public string $namaPasien = '';
    public array $pct = ['emr' => 0, 'sections' => ['s' => 0, 'o' => 0, 'a' => 0, 'p' => 0, 'n' => 0, 'c' => 0, 'k' => 0]];
    public array $checklist = [];
    public array $snomed = [];
    /** [kelompok => [judulBagian => [label => teks]]] — payload kecil, bukan JSON EMR utuh. */
    public array $detailKunjungan = [];
    /** Kartu ringkasan tab Pendaftaran & Administrasi (lihat props x-kelengkapan-emr.tab-medis-administrasi). */
    public array $ringkasan = [];

    #[On('open-info-kelengkapan-emr-ri')]
    public function open(int $riHdrNo): void
    {
        $this->riHdrNo = $riHdrNo;
        $dataDaftarRi = $this->findDataRI($riHdrNo) ?? [];
        $this->namaPasien = trim(($dataDaftarRi['regNo'] ?? '') . ' · ' . ($dataDaftarRi['regName'] ?? ''), ' ·');
        $this->pct = $this->calculateEmrPercentRI($dataDaftarRi);
        $this->checklist = $this->collectChecklistRI($dataDaftarRi);
        $this->snomed = $this->collectSnomedStatus($dataDaftarRi);

        $hdr = DB::table('rstxn_rihdrs')->where('rihdr_no', $riHdrNo)->first(['ri_status', 'status_pulang', 'ri_diskon']);
        $statusRawat = match ((string) ($hdr->ri_status ?? 'I')) {
            'P' => ['Keluar Rumah Sakit', 'success'],
            'F' => ['Batal', 'danger'],
            default => ['Dirawat', 'brand'],
        };
        $statusPulang = match ((string) ($hdr->status_pulang ?? '')) {
            'L' => ['Lunas', 'success'],
            'H' => ['Bon / Hutang', 'warning'],
            default => null,
        };
        $logAdministrasiTerakhir = collect($dataDaftarRi['AdministrasiRI']['userLogs'] ?? [])->filter(fn($log) => is_array($log))->last();
        $administrasi = $this->susunAdministrasi($riHdrNo, (int) ($hdr->ri_diskon ?? 0), $statusRawat, $statusPulang, $logAdministrasiTerakhir);

        $this->detailKunjungan = DetailKunjungan::buangNilaiKosong([
            'Di Luar Hitungan %' => $this->susunDiLuarHitungan($dataDaftarRi),
            'Pendaftaran' => $this->susunPendaftaran($dataDaftarRi),
            'Administrasi' => $administrasi['bagian'],
        ]);
        $this->ringkasan = [
            'judul' => DetailKunjungan::gabung([$dataDaftarRi['bangsalDesc'] ?? null, $dataDaftarRi['roomDesc'] ?? null, filled($dataDaftarRi['bedNo'] ?? null) ? 'Bed ' . $dataDaftarRi['bedNo'] : null]),
            'subjudul' => DetailKunjungan::gabung([$dataDaftarRi['entryDate'] ?? null, filled($dataDaftarRi['exitDate'] ?? null) ? 'pulang ' . $dataDaftarRi['exitDate'] : null], ' → '),
            'badgeList' => array_values(array_filter([
                filled($dataDaftarRi['klaimDesc'] ?? null) ? [$dataDaftarRi['klaimDesc'], ($dataDaftarRi['klaimStatus'] ?? '') === 'BPJS' ? 'success' : 'gray'] : null,
                filled($dataDaftarRi['entryDesc'] ?? null) ? [$dataDaftarRi['entryDesc'], 'info'] : null,
                $statusRawat,
                $statusPulang ? ['Kasir: ' . $statusPulang[0], $statusPulang[1]] : null,
            ])),
            'sisaTagihan' => $administrasi['sisa'],
        ];

        $this->dispatch('open-modal', name: 'info-kelengkapan-emr-ri');
    }

    /** Medis di luar hitungan %: rawat inap (lama rawat, kamar, Leveling Dokter), prosedur, kontrol pasca pulang. */
    private function susunDiLuarHitungan(array $dataDaftarRi): array
    {
        $kontrol = $dataDaftarRi['kontrol'] ?? [];
        $lamaRawat = null;
        try {
            if (filled($dataDaftarRi['entryDate'] ?? null)) {
                $masuk = Carbon::createFromFormat('d/m/Y H:i:s', $dataDaftarRi['entryDate'])->startOfDay();
                $akhir = filled($dataDaftarRi['exitDate'] ?? null) ? Carbon::createFromFormat('d/m/Y H:i:s', $dataDaftarRi['exitDate'])->startOfDay() : now()->startOfDay();
                $lamaRawat = max(1, (int) $masuk->diffInDays($akhir)) . ' hari' . (filled($dataDaftarRi['exitDate'] ?? null) ? '' : ' (masih dirawat)');
            }
        } catch (\Throwable) {
            $lamaRawat = null;
        }

        return [
            'Rawat Inap' => [
                'Masuk' => DetailKunjungan::gabung([$dataDaftarRi['entryDate'] ?? null, $dataDaftarRi['entryDesc'] ?? null]),
                'Pulang' => $dataDaftarRi['exitDate'] ?? null,
                'Lama Rawat' => $lamaRawat,
                'Kamar' => DetailKunjungan::gabung([$dataDaftarRi['bangsalDesc'] ?? null, $dataDaftarRi['roomDesc'] ?? null, filled($dataDaftarRi['bedNo'] ?? null) ? 'Bed ' . $dataDaftarRi['bedNo'] : null]),
                'Leveling Dokter' => collect($dataDaftarRi['pengkajianAwalPasienRawatInap']['levelingDokter'] ?? [])
                    ->filter(fn($levelingDokter) => is_array($levelingDokter) && filled($levelingDokter['drName'] ?? null))
                    ->map(fn($levelingDokter) => DetailKunjungan::gabung([$levelingDokter['levelDokter'] ?? null, $levelingDokter['drName'], $levelingDokter['tglEntry'] ?? null], ' — '))
                    ->implode("\n") ?: null,
            ],
            'Prosedur & Kontrol' => [
                'Prosedur' => DetailKunjungan::teksProsedur($dataDaftarRi),
                'Kontrol' => DetailKunjungan::gabung([
                    $kontrol['tglKontrol'] ?? null,
                    $kontrol['poliKontrolDesc'] ?? ($kontrol['poliKontrol'] ?? null),
                    $kontrol['drKontrolDesc'] ?? ($kontrol['drKontrol'] ?? null),
                ]),
                'No SKDP BPJS' => $kontrol['noSKDPBPJS'] ?? null,
            ],
        ];
    }

    /** Pendaftaran: data masuk, SPRI, SEP. */
    private function susunPendaftaran(array $dataDaftarRi): array
    {
        $spri = $dataDaftarRi['spri'] ?? [];
        $bagian = [
            'Data Masuk' => [
                'Masuk' => DetailKunjungan::gabung([$dataDaftarRi['entryDate'] ?? null, $dataDaftarRi['entryDesc'] ?? null]),
                'Dokter Perujuk' => $dataDaftarRi['drDesc'] ?? null,
                'Poli Asal' => $dataDaftarRi['poliDesc'] ?? null,
                'Klaim' => DetailKunjungan::gabung([$dataDaftarRi['klaimDesc'] ?? null, $dataDaftarRi['klaimStatus'] ?? null]),
                'No Referensi' => $dataDaftarRi['noReferensi'] ?? null,
            ],
            'SPRI' => [
                'No SPRI' => DetailKunjungan::gabung([$spri['noSPRIBPJS'] ?? null, $spri['tglKontrol'] ?? null]),
                'Dokter / Poli' => DetailKunjungan::gabung([$spri['drKontrolDesc'] ?? null, $spri['poliKontrolDesc'] ?? null], ' — '),
                'Catatan' => $spri['catatan'] ?? null,
            ],
        ];
        if (($dataDaftarRi['klaimStatus'] ?? '') === 'BPJS' || filled($dataDaftarRi['sep']['noSep'] ?? null)) {
            $bagian['SEP'] = DetailKunjungan::bagianSep($dataDaftarRi, $dataDaftarRi['entryDate'] ?? null);
        }

        return $bagian;
    }

    /**
     * Administrasi: status & rincian biaya. Total = rumus kasir RI hitungTotal() (semua komponen calculateRICosts
     * kecuali resepLunas, dikurangi retur obat). Sudah dibayar = pelunasan (kasir mengetik TOTAL termasuk titipan)
     * bila sudah diproses pulang, selain itu titipan/angsuran awal.
     *
     * @return array{bagian: array, sisa: int}
     */
    private function susunAdministrasi(int $riHdrNo, int $diskon, array $statusRawat, ?array $statusPulang, ?array $logAdministrasiTerakhir): array
    {
        $biaya = $this->calculateRICosts($riHdrNo);
        $biaya['kamar'] = $biaya['room'] + $biaya['commonService'] + $biaya['perawatan'];
        $totalBiaya = $biaya['ok'] + $biaya['lainLain'] + $biaya['rad'] + $biaya['visit'] + $biaya['konsul'] + $biaya['obatPinjam']
            + $biaya['jasaMedis'] + $biaya['jasaDokter'] + $biaya['lab'] + $biaya['kamar'] + $biaya['adminAge'] + $biaya['bonResep']
            + $biaya['adminStatus'] + $biaya['trfUgdRj'] - $biaya['rtnObat'];
        $titipan = (int) DB::table('rstxn_ripaymentdtls')->where('rihdr_no', $riHdrNo)->sum('ripay_bayar');
        $pelunasan = (int) DB::table('rstxn_ripaymentpdtls')->where('rihdr_no', $riHdrNo)->sum('ripay_bayar');

        // Label & urutan ikut kartu rincian Administrasi RI.
        $rincianBiaya = DetailKunjungan::rincianBiaya($biaya, [
            'visit' => 'Visit',
            'konsul' => 'Konsul',
            'jasaMedis' => 'Jasa Medis',
            'jasaDokter' => 'Jasa Dokter',
            'lab' => 'Laborat',
            'rad' => 'Radiologi',
            'kamar' => 'Kamar',
            'lainLain' => 'Lain-Lain',
            'ok' => 'Tindakan Operasi',
            'bonResep' => 'Bon Resep',
            'obatPinjam' => 'Obat Pinjam',
            'trfUgdRj' => 'Trf UGD/RJ',
            'adminStatus' => 'Admin RI',
            'adminAge' => 'Admin Usia 14+',
            'rtnObat' => 'Rtn Obat (-)',
        ], $totalBiaya, $diskon, $pelunasan > 0 ? $pelunasan : $titipan, $pelunasan > 0 ? 'Pelunasan' : 'Titipan');

        return [
            'bagian' => [
                'Status' => [
                    'Rawat' => $statusRawat[0],
                    'Kasir' => $statusPulang[0] ?? 'Belum diproses pulang',
                    'Titipan' => $titipan > 0 ? DetailKunjungan::rupiah($titipan) : null,
                    'Log Administrasi' => $logAdministrasiTerakhir
                        ? DetailKunjungan::gabung([$logAdministrasiTerakhir['userLogDesc'] ?? null, $logAdministrasiTerakhir['userLog'] ?? null, $logAdministrasiTerakhir['userLogDate'] ?? null])
                        : null,
                ],
                'Rincian Biaya' => $rincianBiaya['rincian'],
            ],
            'sisa' => $rincianBiaya['sisa'],
        ];
    }

    /**
     * Kesiapan Coding SATUSEHAT RI — kode di node akar kodingSatuSehat (layar Coding RI), teks dari
     * App\Support\AnamnesaRi (dokter dulu, cadangan perawat). Info saja, tidak masuk %.
     */
    private function collectSnomedStatus(array $json): array
    {
        $kodingKeluhan = AnamnesaRi::koding($json, 'keluhanUtama');
        $alergi = AnamnesaRi::alergi($json);
        $alergenList = (array) (AnamnesaRi::koding($json, 'alergi')['alergenList'] ?? []);
        $kodeAlergen = collect($alergenList)->pluck('kode')->filter()->implode(', ');
        $kodeAlergi = ($alergi['adaAlergi'] ?? '') === 'Ya' ? $kodeAlergen : (string) ($alergi['snomedCode'] ?? '');

        return [
            [
                'label' => 'Keluhan Utama',
                'value' => AnamnesaRi::keluhanUtama($json),
                'code' => (string) ($kodingKeluhan['snomedCode'] ?? ''),
                'displayId' => (string) ($kodingKeluhan['snomedDisplayId'] ?? ''),
                'terkode' => filled($kodingKeluhan['snomedCode'] ?? null),
            ],
            [
                'label' => 'Alergi',
                'value' => (string) ($alergi['alergi'] ?? ''),
                'code' => $kodeAlergi,
                'displayId' => ($alergi['adaAlergi'] ?? '') === 'Ya' ? '' : (string) ($alergi['snomedDisplayId'] ?? ''),
                'terkode' => $kodeAlergi !== '',
            ],
        ];
    }
};

?>

{{--
    Modal Kelengkapan EMR Rawat Inap = % EMR + isi tiap butir + detail rawat inap (dua tab).
    Dibuka via event `open-info-kelengkapan-emr-ri` dengan parameter riHdrNo.
    Sumber bobot & field WAJIB: App\Http\Traits\Txn\Ri\EmrCompletenessRITrait (isi butir = 'nilai').
    RI punya 2 section khas (C=CPPT, K=Askep) di luar S/O/A/P/N RJ/UGD.
--}}

<div>
    <x-modal name="info-kelengkapan-emr-ri" size="full" height="full" focusable>
        <div class="flex flex-col min-h-[calc(100vh-4rem)]">

            <x-modul-dokumen.header :judul="'Kelengkapan EMR — No. RI ' . ($riHdrNo ?? '-')" ikon="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                jalur="RI" namaModal="info-kelengkapan-emr-ri">
                {{ $namaPasien !== '' ? $namaPasien : 'Status pasien saat ini & panduan kriteria 100%.' }}
            </x-modul-dokumen.header>

            @if ($riHdrNo)
                <x-kelengkapan-emr.tab-medis-administrasi :pct="$pct" :checklist="$checklist" :snomed="$snomed"
                    :nama="['s' => 'Pengkajian Awal', 'o' => 'Tanda Vital', 'a' => 'Diagnosa', 'p' => 'Perencanaan', 'n' => 'Penilaian', 'c' => 'CPPT', 'k' => 'Asuhan Keperawatan']"
                    :detail="$detailKunjungan" :ringkasan="$ringkasan" namaModal="info-kelengkapan-emr-ri">
                    <x-slot:catatan>
                        <p><span class="font-semibold">Coding SATUSEHAT</span> tidak masuk perhitungan persentase, hanya info kesiapan kirim.</p>
                        <p><span class="font-semibold">Kondisi Saat Pulang</span> (Perencanaan) dinilai untuk pasien yang pulang mulai 28/10/2026.</p>
                        <p>Kolom bertanda <strong>opsional</strong> (keluhan penyerta, riwayat keluarga, status emosional, prognosis, diet, edukasi) tampil sebagai pengingat — <strong>tidak dihitung</strong> ke persentase. Modul observasi/SKDP/modul-dokumen bersifat opsional.</p>
                    </x-slot:catatan>
                </x-kelengkapan-emr.tab-medis-administrasi>
            @endif

            <div class="sticky bottom-0 z-10 flex justify-end px-6 py-2 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <x-secondary-button type="button" class="gap-1"
                    x-on:click="$dispatch('close-modal', { name: 'info-kelengkapan-emr-ri' })">
                    <x-ikon nama="setujui" />
                    Mengerti
                </x-secondary-button>
            </div>

        </div>
    </x-modal>
</div>
