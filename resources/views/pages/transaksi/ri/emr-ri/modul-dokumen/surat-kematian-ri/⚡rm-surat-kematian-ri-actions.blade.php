<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/surat-kematian-ri/rm-surat-kematian-ri-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Clause\SuratKematianClause;
use App\Support\TtdUser;
use App\Support\Options\SmpkOptions;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public ?string $riHdrNo = null;
    public bool $disabled = false;
    public bool $isFormLocked = false;
    /** EMR-nya yang terkunci (bukan suratnya): Buka Kunci & Hapus ikut tertutup. */
    public bool $emrTerkunci = false;

    /** Surat kematian = satu per kunjungan. */
    public array $newForm = [];
    public bool $sudahAda = false;
    public bool $isFinal = false;

    /** Slice tindakLanjut Perencanaan — sumber nomor surat & tanggal meninggal. */
    public array $tindakLanjut = [];

    /** Bagian SMPK bersyarat: Kematian Perempuan (P, 10–54 th) & Kematian Janin/Bayi (< 1 th saat masuk). */
    public bool $tampilKematianPerempuan = false;
    public bool $tampilKematianBayi = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-surat-kematian-ri'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-surat-kematian-ri']);
        $this->newForm = $this->defaultForm();

        if ($riHdrNo) {
            $this->muatData();
        }
    }

    #[On('refresh-surat-kematian-ri')]
    public function muatData(): void
    {
        $data = $this->findDataRI($this->riHdrNo);
        if (empty($data)) {
            return;
        }

        $this->tindakLanjut = $data['perencanaan']['tindakLanjut'] ?? [];
        [$this->tampilKematianPerempuan, $this->tampilKematianBayi] = SmpkOptions::bagianBersyarat((string) ($data['regNo'] ?? ''), (string) ($data['entryDate'] ?? ''));

        $tersimpan = $data['suratKematianRI'] ?? [];
        $this->sudahAda = !empty($tersimpan);
        $this->isFinal = (bool) ($tersimpan['isFinal'] ?? false);

        $this->newForm = array_replace($this->defaultForm(), is_array($tersimpan) ? $tersimpan : []);

        $this->emrTerkunci = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled;
        $this->isFormLocked = $this->emrTerkunci || $this->isFinal;
    }

    /* ===============================
     | SUMBER DATA PERENCANAAN
     =============================== */

    /**
     * Nomor surat TIDAK dibuat ulang di sini — Perencanaan sudah memilikinya
     * (`noSuratMeninggal`) dan nomor itulah yang dikirim ke BPJS saat update pulang SEP
     * (VclaimTrait: required_if statusPulang=4). Kalau modul ini bikin nomor sendiri,
     * nomor di kertas bisa beda dengan yang dilaporkan ke BPJS. Satu nomor, satu pemilik.
     */
    public function nomorSurat(): string
    {
        return trim((string) ($this->tindakLanjut['noSuratMeninggal'] ?? ''));
    }

    public function tanggalMeninggal(): string
    {
        return trim((string) ($this->tindakLanjut['tglMeninggal'] ?? ''));
    }

    public function perencanaanLengkap(): bool
    {
        return $this->nomorSurat() !== '' && $this->tanggalMeninggal() !== '';
    }

    /* ===============================
     | MODAL
     =============================== */
    public function openModal(): void
    {
        $this->muatData();
        $this->resetValidation();
        $this->incrementVersion('modal-surat-kematian-ri');
        $this->dispatch('open-modal', name: "rm-surat-kematian-ri-{$this->riHdrNo}");
    }

    public function closeModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: "rm-surat-kematian-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.jamMeninggal' => 'required|date_format:H:i',
            'newForm.tempatMeninggal' => 'required|string|max:120',
            'newForm.sebabKematian' => 'required|string|max:500',
        ] + SmpkOptions::aturanValidasi();
    }

    protected function messages(): array
    {
        return [
            'newForm.tempatMeninggal.required' => ':attribute wajib diisi.',
            'newForm.tempatMeninggal.max' => ':attribute maksimal :max karakter.',
            'newForm.sebabKematian.required' => ':attribute wajib diisi.',
            'newForm.sebabKematian.max' => ':attribute maksimal :max karakter.',
            'newForm.jamMeninggal.date_format' => ':attribute harus format jj:mm (24 jam).',
        ] + SmpkOptions::pesanValidasi();
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.jamMeninggal' => 'Jam Meninggal',
            'newForm.tempatMeninggal' => 'Tempat Meninggal',
        ] + SmpkOptions::namaAtributValidasi();
    }

    /* ===============================
     | ACTIONS
     =============================== */
    public function saveDraft(): void
    {
        if ($this->gateTertutup()) {
            return;
        }

        $this->validateWithToast();

        // Draft boleh disimpan walau Perencanaan belum diisi; kelengkapannya baru diperiksa saat TTD.
        $this->persist(false, 'Simpan draft');
    }

    public function ttdDokter(): void
    {
        if ($this->gateTertutup()) {
            return;
        }

        // validate() duluan — guard di depan bikin field wajib tak pernah memerah.
        // perencanaanBelumLengkap() sengaja SETELAH validate: ia sejenis cek kelengkapan,
        // jadi dokter melihat SEMUA yang kurang sekaligus (field merah + toast), bukan
        // satu per satu tiap klik.
        $this->validateWithToast();

        if ($this->perencanaanBelumLengkap()) {
            return;
        }

        if (!auth()->user()->hasAnyRole(['Dokter', 'Admin'])) {
            $this->dispatch('toast', type: 'error', message: 'Hanya dokter yang berwenang menandatangani surat kematian.');
            return;
        }

        $this->newForm['dokterPenerang'] = auth()->user()->myuser_name;
        $this->newForm['dokterPenerangCode'] = auth()->user()->myuser_code;
        $this->newForm['dokterPenerangDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $this->persist(true, 'Kunci (TTD Dokter)');

        // SATUSEHAT: SMPK ke antrean sesudah TTD — hanya bila surat benar tersimpan final & Encounter RI sudah terkirim.
        $dataKunjunganRi = $this->findDataRI($this->riHdrNo) ?? [];
        if (!empty($dataKunjunganRi['suratKematianRI']['isFinal']) && !empty($dataKunjunganRi['satusehat']['encounterId'])
            && !AntreanSatuSehat::jadwalkanKirimRi((string) $this->riHdrNo, 'smpk', 60)) {
            $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tidak terjangkau — kirim SMPK lewat menu Kirim Satu Sehat RI.');
        }
    }

    /**
     * Gerbang keras: kondisi di mana form ini seharusnya tak boleh disentuh sama sekali.
     * Boleh early-return sebelum validate() — memerahkan field tak ada gunanya kalau
     * masalahnya bukan isi form.
     */
    private function gateTertutup(): bool
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Surat sudah dikunci, tidak dapat diubah.');
            return true;
        }

        return false;
    }

    /** Cek kelengkapan data Perencanaan — dipanggil SETELAH validate(), lihat ttdDokter(). */
    private function perencanaanBelumLengkap(): bool
    {
        if ($this->perencanaanLengkap()) {
            return false;
        }

        $this->dispatch('toast', type: 'error', message: 'Lengkapi No. Surat Keterangan Meninggal & Tanggal Meninggal di Perencanaan terlebih dahulu.');
        return true;
    }

    /* ===============================
     | BUKA KUNCI & HAPUS
     =============================== */
    /** Mencabut kunci + TTD dokter; surat kembali draft untuk dikoreksi, nomor suratnya tetap. */
    public function bukaKunci(string $createdAt): void
    {
        // Guard SERVER — guard blade saja bisa ditembus lewat wire:click.
        if (!auth()->user()?->can('ri.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }

        $this->ubahSuratTersimpan(
            $createdAt,
            fn(array $surat) => array_replace($surat, ['isFinal' => false, 'dokterPenerang' => '', 'dokterPenerangCode' => '', 'dokterPenerangDate' => '']),
            'Buka kunci (TTD dokter dicabut)',
            'Kunci dibuka — surat kembali draft & TTD dokter dicabut.',
        );
    }

    /** Membatalkan surat yang keliru dibuat. Yang sudah di-TTD wajib dibuka kuncinya dulu. */
    public function hapus(string $createdAt): void
    {
        if (!auth()->user()?->can('ri.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus surat.');
            return;
        }

        $this->ubahSuratTersimpan(
            $createdAt,
            function (array $surat) {
                if (!empty($surat['isFinal'])) {
                    throw new \RuntimeException('Surat sudah ditandatangani. Buka kuncinya dulu sebelum menghapus.');
                }
                return null;
            },
            'Hapus',
            'Surat kematian dihapus.',
        );
    }

    /** $ubah menerima surat dari DB dan mengembalikan isi barunya; null = surat dihapus. */
    private function ubahSuratTersimpan(string $createdAt, callable $ubah, string $aksi, string $pesan): void
    {
        if ($this->checkEmrRIStatus($this->riHdrNo) || $this->disabled) {
            $this->dispatch('toast', type: 'error', message: 'EMR pasien terkunci, surat tidak dapat diubah.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt, $ubah, $aksi) {
                $this->lockRIRow($this->riHdrNo);

                $data = $this->findDataRI($this->riHdrNo) ?: [];
                $surat = $data['suratKematianRI'] ?? [];
                if (empty($surat) || ($surat['createdAt'] ?? '') !== $createdAt) {
                    throw new \RuntimeException('Surat tidak ditemukan atau sudah diubah petugas lain. Muat ulang halaman.');
                }

                $suratBaru = $ubah($surat);
                if ($suratBaru === null) {
                    unset($data['suratKematianRI']);
                } else {
                    $data['suratKematianRI'] = $suratBaru;
                }
                $this->updateJsonRI((int) $this->riHdrNo, $data);
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Surat Keterangan Kematian — ' . $aksi . ' (No. ' . ($this->nomorSurat() ?: '-') . ') oleh ' . (auth()->user()->myuser_name ?? '-'), 'MR');
            });

            $this->muatData();
            $this->resetValidation();
            $this->incrementVersion('modal-surat-kematian-ri');
            $this->dispatch('toast', type: 'success', message: $pesan);
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | PERSIST
     =============================== */
    private function persist(bool $final, string $aksi): void
    {
        try {
            DB::transaction(function () use ($final, $aksi) {
                $this->lockRIRow($this->riHdrNo);

                $data = $this->findDataRI($this->riHdrNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data RI tidak ditemukan, simpan dibatalkan.');
                }

                if ($this->sudahAda && empty($data['suratKematianRI'])) {
                    throw new \RuntimeException('Surat ini sudah dihapus petugas lain, simpan dibatalkan.');
                }
                if (!empty($data['suratKematianRI']['isFinal'])) {
                    throw new \RuntimeException('Surat sudah ditandatangani dan dikunci.');
                }

                $entry = $this->newForm;
                if (!$final) {
                    // Draft tidak boleh membawa stempel TTD.
                    $entry = array_replace($entry, ['dokterPenerang' => '', 'dokterPenerangCode' => '', 'dokterPenerangDate' => '']);
                }
                $entry['isFinal'] = $final;
                $entry['createdAt'] = $data['suratKematianRI']['createdAt'] ?? Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
                $entry['clauseVersion'] = $data['suratKematianRI']['clauseVersion'] ?? SuratKematianClause::CURRENT;

                $data['suratKematianRI'] = $entry;

                $this->updateJsonRI((int) $this->riHdrNo, $data);
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Surat Keterangan Kematian — ' . $aksi . ' (No. ' . ($this->nomorSurat() ?: '-') . ')', 'MR');
            });

            $this->muatData();
            $this->incrementVersion('modal-surat-kematian-ri');
            $this->dispatch('toast', type: 'success', message: $final ? 'Surat kematian ditandatangani & dikunci.' : 'Draft surat kematian tersimpan.');
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK (inline — pola cetak inline dokumen RI)
     =============================== */
    public function cetak(): mixed
    {
        $dataRI = $this->findDataRI($this->riHdrNo);
        $form = $dataRI['suratKematianRI'] ?? null;
        if (empty($form)) {
            $this->dispatch('toast', type: 'error', message: 'Surat kematian belum tersimpan.');
            return null;
        }

        $pasienData = $this->findDataMasterPasien($dataRI['regNo'] ?? '');
        if (empty($pasienData)) {
            $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
            return null;
        }

        $pasien = $pasienData['pasien'];
        if (!empty($pasien['tglLahir'])) {
            try {
                $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                    ->diff(Carbon::now(config('app.timezone')))
                    ->format('%y Thn, %m Bln %d Hr');
            } catch (\Throwable) {
                $pasien['thn'] = '-';
            }
        }

        $tindak = $dataRI['perencanaan']['tindakLanjut'] ?? [];

        // Nomor & tanggal ikut Perencanaan (sumber BPJS), bukan salinan di record surat.
        $form['nomorSurat'] = $tindak['noSuratMeninggal'] ?? '';
        $form['tanggalMeninggal'] = trim(($tindak['tglMeninggal'] ?? '') . ' ' . ($form['jamMeninggal'] ?? ''));

        $ttdDokterPath = null;
        if (!empty($form['dokterPenerangCode'])) {
            $ttdPath = DB::table('users')->where('myuser_code', $form['dokterPenerangCode'])->value('myuser_ttd_image');
            if (!empty($ttdPath) && file_exists(TtdUser::pathBerkas($ttdPath))) {
                $ttdDokterPath = TtdUser::pathBerkas($ttdPath);
            }
        }

        $data = array_merge($pasien, [
            'dataRI' => $dataRI,
            'form' => $form,
            'identitasRs' => DB::table('rsmst_identitases')->select('int_name', 'int_address', 'int_city')->first(),
            'ttdDokterPath' => $ttdDokterPath,
            'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
        ]);

        set_time_limit(300);

        $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.surat-kematian-ri.cetak-surat-kematian-ri-print', ['data' => $data])->setPaper('A4');

        return response()->streamDownload(fn() => print $pdf->output(), 'surat-kematian-ri-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
    }

    /* ===============================
     | DEFAULT
     =============================== */
    private function defaultForm(): array
    {
        return [
            // Tanggal meninggal milik Perencanaan (hanya tanggal) — jamnya dicatat di sini, wajib untuk SMPK.
            'jamMeninggal' => '',
            'tempatMeninggal' => 'Ruang Rawat Inap',
            // SMPK (Lampiran 1). sebabKematian = baris a "penyebab langsung" (key lama dipertahankan).
            'sebabKematian' => '',
            'keterangan' => '',
            'dokterPenerang' => '',
            'dokterPenerangCode' => '',
            'dokterPenerangDate' => '',
            'isFinal' => false,
            'createdAt' => '',
            'clauseVersion' => SuratKematianClause::CURRENT,
        ] + SmpkOptions::isianKosong();
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline) ══ --}}
    <x-modul-dokumen.kartu judul="Surat Keterangan Kematian"
        :nonaktif="$disabled || !$riHdrNo">
        <x-slot:badge>
            @if (!$sudahAda)
                <x-badge class="shrink-0 whitespace-nowrap" variant="warning">Belum ada</x-badge>
            @elseif ($isFinal)
                <x-badge class="shrink-0 whitespace-nowrap" variant="success">Ditandatangani</x-badge>
            @else
                <x-badge class="shrink-0 whitespace-nowrap" variant="warning">Draft</x-badge>
            @endif
        </x-slot:badge>
        <x-slot:tombolLain>
            @if ($sudahAda)
                <x-cetak-button wire:click="cetak" label="Cetak" />
            @endif
        </x-slot:tombolLain>
        <p class="text-base text-muted dark:text-gray-400">
            Surat keterangan kematian yang diterbitkan rumah sakit untuk pasien meninggal saat rawat inap.
            Nomor surat &amp; tanggal meninggal mengikuti <strong>Perencanaan</strong> (nomor yang sama dikirim
            ke BPJS). Berformat Sertifikat Medis Penyebab Kematian (SMPK) Kemenkes: penyebab a–d beserta selang
            waktunya, cara kematian, dan data medis lain. Sekali ditandatangani dokter, surat terkunci dan dikirim ke SATUSEHAT.
        </p>

        @if (!$this->perencanaanLengkap())
            <div
                class="flex items-start gap-2.5 px-3 py-2.5 text-base border rounded-lg bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-200">
                <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                    stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <span>
                    <strong>No. Surat Keterangan Meninggal</strong> dan/atau <strong>Tanggal Meninggal</strong>
                    belum diisi di <strong>Perencanaan</strong>. Keduanya dipakai surat ini dan dikirim ke BPJS,
                    jadi harus diisi di sana sebelum surat ditandatangani.
                </span>
            </div>
        @endif

        @if ($sudahAda)
            <div class="overflow-x-auto">
                <h4 class="mb-2 text-sm font-semibold text-body dark:text-gray-300">Surat Tersimpan</h4>
                <table class="min-w-full text-sm border rounded-lg border-hairline dark:border-gray-700">
                    <thead class="bg-surface-soft dark:bg-gray-800">
                        <tr>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">No. Surat</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Tgl. Meninggal</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Dokter</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Status</th>
                            <th class="px-3 py-2 font-semibold text-right text-body dark:text-gray-300">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-t border-hairline dark:border-gray-700">
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ $this->nomorSurat() ?: '-' }}</td>
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ trim($this->tanggalMeninggal() . ' ' . ($newForm['jamMeninggal'] ?? '')) ?: '-' }}</td>
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ $newForm['dokterPenerang'] ?: '-' }}</td>
                            <td class="px-3 py-2">
                                @if ($isFinal)
                                    <x-badge variant="success">Ditandatangani</x-badge>
                                @else
                                    <x-badge variant="warning">Draft</x-badge>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                <x-modul-dokumen.aksi-entri jalur="ri" :kunci="$newForm['createdAt']" :final="$isFinal" :terkunci="$emrTerkunci"
                                    lanjut="" lihat="" cetak="" :hapusHanyaDraft="true" judulBukaKunci="Buka Kunci Surat Kematian"
                                    pesanBukaKunci="TTD dokter akan dicabut & surat kembali menjadi draft untuk dikoreksi. Lanjutkan?"
                                    konfirmasiHapus="Yakin hapus surat kematian ini?" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        @endif
    </x-modul-dokumen.kartu>

    {{-- MODAL FORM --}}
    <x-modal name="rm-surat-kematian-ri-{{ $riHdrNo }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-surat-kematian-ri', [$riHdrNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Surat Keterangan Kematian"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RI" :readOnly="$isFormLocked">
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="sk-ri-display-pasien-{{ $riHdrNo ?? 'init' }}" />
            </div>

            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    {{-- Display Pasien — surat legal, identitas harus terlihat saat mengisi --}}

                    <div
                        class="p-6 space-y-4 border shadow-sm bg-canvas border-hairline sm:p-8 rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                {{-- Nomor & tanggal: milik Perencanaan, read-only di sini --}}
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    <div>
                        <x-input-label value="Nomor Surat" />
                        <x-text-input :value="$this->nomorSurat() ?: '—'" disabled class="w-full mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Tanggal Meninggal" />
                        <x-text-input :value="$this->tanggalMeninggal() ?: '—'" disabled class="w-full mt-1" />
                    </div>
                    <div>
                        <x-input-label value="Jam Meninggal" :required="true" />
                        <x-text-input wire:model.blur="newForm.jamMeninggal" placeholder="jj:mm" :disabled="$isFormLocked"
                            :error="$errors->has('newForm.jamMeninggal')" class="w-full mt-1" />
                        <x-input-error :messages="$errors->get('newForm.jamMeninggal')" class="mt-1" />
                    </div>
                </div>
                <p class="text-sm text-muted dark:text-gray-400">
                    Nomor surat &amp; tanggal meninggal diambil dari <strong>Perencanaan</strong> — nomor yang sama
                    dikirim ke BPJS saat update pulang SEP. Ubah di Perencanaan bila keliru.
                </p>

                <div>
                    <x-input-label value="Tempat Meninggal" :required="true" />
                    <x-text-input wire:model.blur="newForm.tempatMeninggal" :disabled="$isFormLocked"
                        :error="$errors->has('newForm.tempatMeninggal')" class="w-full mt-1" />
                    <x-input-error :messages="$errors->get('newForm.tempatMeninggal')" class="mt-1" />
                </div>

                <x-modul-dokumen.isian-smpk :newForm="$newForm" :isFormLocked="$isFormLocked" :idUnik="$riHdrNo"
                    :tampilKematianPerempuan="$tampilKematianPerempuan" :tampilKematianBayi="$tampilKematianBayi" />

                <div>
                    <x-input-label value="Keterangan Tambahan" />
                    <x-textarea wire:model.blur="newForm.keterangan" rows="2" placeholder="Opsional..."
                        :disabled="$isFormLocked" class="w-full mt-1" />
                </div>

                {{-- TTD dokter — standar tata letak TTD: judul kolom → kotak TTD (ttd-petugas) --}}
                <div class="pt-4 border-t border-hairline dark:border-gray-700">
                    <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                        <div class="flex flex-col">
                            <div class="mb-2 text-sm font-semibold tracking-wide text-center uppercase text-muted dark:text-gray-400">Dokter yang Menerangkan</div>
                            @if (!empty($newForm['dokterPenerang']))
                                <x-signature.ttd-petugas :framed="false" :locked="true" :ttd="$newForm['dokterPenerang']"
                                    :code="$newForm['dokterPenerangCode'] ?? ''" :date="$newForm['dokterPenerangDate'] ?? ''"
                                    nameLabel="Nama Dokter" />
                            @else
                                <p class="py-8 text-base italic text-center text-muted-soft">
                                    Belum ditandatangani. Menandatangani akan <strong>mengunci</strong> surat ini.
                                </p>
                            @endif
                        </div>
                    </div>
                </div>

                    </div>
                </div>
            </div>

            <div
                class="sticky bottom-0 z-10 flex justify-end gap-3 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                <x-secondary-button wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
                @if (!$isFormLocked)
                    <x-secondary-button wire:click="saveDraft" wire:loading.attr="disabled"><x-ikon nama="simpan" /> Simpan
                        Draft</x-secondary-button>
                    <x-primary-button wire:click="ttdDokter" wire:loading.attr="disabled"><x-ikon nama="ttd" /> TTD-E Dokter &
                        Kunci</x-primary-button>
                @endif
                @if ($sudahAda)
                    <x-cetak-button wire:click="cetak" label="Cetak" />
                @endif
            </div>

        </div>
    </x-modal>
</div>
