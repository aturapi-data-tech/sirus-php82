<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/surat-kematian/rm-surat-kematian-actions.blade.php

use Livewire\Component;
use Livewire\Attributes\On;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Support\Clause\SuratKematianClause;
use App\Support\NomorSuratKematian;
use App\Support\Options\SmpkOptions;
use App\Services\SatuSehat\AntreanSatuSehat;

new class extends Component {
    use EmrUGDTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public ?int $rjNo = null;
    public bool $disabled = false;
    public bool $isFormLocked = false;
    /** EMR-nya yang terkunci (bukan suratnya): Buka Kunci & Hapus ikut tertutup. */
    public bool $emrTerkunci = false;

    /** Surat kematian = satu per kunjungan (pasien meninggal sekali), jadi single-entry. */
    public array $newForm = [];
    public bool $sudahAda = false;
    public bool $isFinal = false;

    /** Data screening — read-only, dipakai prefill pasien yang sudah meninggal saat datang. */
    public array $screening = [];

    /** Bagian SMPK bersyarat: Kematian Perempuan (P, 10–54 th) & Kematian Janin/Bayi (< 1 th saat meninggal). */
    public bool $tampilKematianPerempuan = false;
    public bool $tampilKematianBayi = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-surat-kematian-ugd'];

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?int $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-surat-kematian-ugd']);
        $this->newForm = $this->defaultForm();

        if ($rjNo) {
            $this->muatData();
        }
    }

    #[On('refresh-surat-kematian-ugd')]
    public function muatData(): void
    {
        $data = $this->findDataUGD($this->rjNo);
        if (empty($data)) {
            return;
        }

        $this->screening = $data['screening'] ?? [];
        [$this->tampilKematianPerempuan, $this->tampilKematianBayi] = SmpkOptions::bagianBersyarat((string) ($data['regNo'] ?? ''), (string) ($data['rjDate'] ?? ''));

        $tersimpan = $data['suratKematianUGD'] ?? [];
        $this->sudahAda = !empty($tersimpan);
        $this->isFinal = (bool) ($tersimpan['isFinal'] ?? false);

        // Record lama bisa kurang key — rapikan lewat default, jangan andalkan ?? di blade.
        $this->newForm = array_replace($this->defaultForm(), is_array($tersimpan) ? $tersimpan : []);

        $this->emrTerkunci = $this->checkEmrUGDStatus($this->rjNo) || $this->disabled;
        $this->isFormLocked = $this->emrTerkunci || $this->isFinal;

        // Prefill dari Screening — hanya untuk surat yang BELUM tersimpan, supaya tak
        // menimpa koreksi manual dokter pada surat yang sudah dibuat.
        if (!$this->sudahAda) {
            $this->newForm['tanggalMeninggal'] = $this->screening['waktuMeninggal'] ?? '';
            // Screening P0 = meninggal sebelum tiba (DoA).
            $this->newForm['deadOnArrival'] = ($this->screening['triaseSaran'] ?? '') === 'P0' ? 'ya' : '';
            $this->newForm['nomorSurat'] = NomorSuratKematian::generate();
        }
    }

    /* ===============================
     | MODAL
     =============================== */
    public function openModal(): void
    {
        $this->muatData();
        $this->resetValidation();
        $this->incrementVersion('modal-surat-kematian-ugd');
        $this->dispatch('open-modal', name: "rm-surat-kematian-ugd-{$this->rjNo}");
    }

    public function closeModal(): void
    {
        $this->resetValidation();
        $this->dispatch('close-modal', name: "rm-surat-kematian-ugd-{$this->rjNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'newForm.nomorSurat' => 'required|string|max:60',
            'newForm.tanggalMeninggal' => 'required|date_format:d/m/Y H:i:s',
            'newForm.tempatMeninggal' => 'required|string|max:120',
            'newForm.sebabKematian' => 'required|string|max:500',
        ] + SmpkOptions::aturanValidasi();
    }

    protected function messages(): array
    {
        return [
            'newForm.nomorSurat.required' => ':attribute wajib diisi.',
            'newForm.nomorSurat.max' => ':attribute maksimal :max karakter.',
            'newForm.tanggalMeninggal.required' => ':attribute wajib diisi.',
            'newForm.tanggalMeninggal.date_format' => ':attribute harus format dd/mm/yyyy hh:mm:ss.',
            'newForm.tempatMeninggal.required' => ':attribute wajib diisi.',
            'newForm.tempatMeninggal.max' => ':attribute maksimal :max karakter.',
            'newForm.sebabKematian.required' => ':attribute wajib diisi.',
            'newForm.sebabKematian.max' => ':attribute maksimal :max karakter.',
        ] + SmpkOptions::pesanValidasi();
    }

    protected function validationAttributes(): array
    {
        return [
            'newForm.nomorSurat' => 'Nomor Surat',
            'newForm.tanggalMeninggal' => 'Tanggal / Jam Meninggal',
            'newForm.tempatMeninggal' => 'Tempat Meninggal',
        ] + SmpkOptions::namaAtributValidasi();
    }

    /* ===============================
     | ACTIONS
     =============================== */
    public function setTanggalMeninggalSekarang(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        $this->newForm['tanggalMeninggal'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function saveDraft(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Surat sudah dikunci, tidak dapat diubah.');
            return;
        }

        $this->validateWithToast();
        $this->persist(false, 'Simpan draft');
    }

    /**
     * Finalize + kunci. Menerangkan kematian adalah kewenangan dokter — TTD-E menstempel
     * user yang login (bukan nama ketikan) supaya gambar TTD-nya bisa di-resolve saat cetak.
     */
    public function ttdDokter(): void
    {
        if ($this->isFormLocked) {
            return;
        }

        // validate() duluan — kalau guard role ditaruh di depan, field wajib tak jadi merah.
        $this->validateWithToast();

        if (!auth()->user()->hasAnyRole(['Dokter', 'Admin'])) {
            $this->dispatch('toast', type: 'error', message: 'Hanya dokter yang berwenang menandatangani surat kematian.');
            return;
        }

        $this->newForm['dokterPenerang'] = auth()->user()->myuser_name;
        $this->newForm['dokterPenerangCode'] = auth()->user()->myuser_code;
        $this->newForm['dokterPenerangDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $this->persist(true, 'Kunci (TTD Dokter)');

        // SATUSEHAT: SMPK ke antrean sesudah TTD — hanya bila surat benar tersimpan final & Encounter UGD sudah terkirim.
        $dataKunjunganUgd = $this->findDataUGD($this->rjNo) ?? [];
        if (!empty($dataKunjunganUgd['suratKematianUGD']['isFinal']) && !empty($dataKunjunganUgd['satusehat']['encounterId'])
            && !AntreanSatuSehat::jadwalkanKirimUgd((string) $this->rjNo, 'smpk', 60)) {
            $this->dispatch('toast', type: 'warning', message: 'Antrean SATUSEHAT tidak terjangkau — kirim SMPK lewat menu Kirim Satu Sehat UGD.');
        }
    }

    public function cetak(): void
    {
        if (!$this->sudahAda) {
            $this->dispatch('toast', type: 'error', message: 'Surat kematian belum tersimpan.');
            return;
        }

        $this->dispatch('cetak-surat-kematian-ugd.open', rjNo: $this->rjNo);
    }

    /* ===============================
     | BUKA KUNCI & HAPUS
     =============================== */
    /** Mencabut kunci + TTD dokter; surat kembali draft untuk dikoreksi, nomor suratnya tetap. */
    public function bukaKunci(string $createdAt): void
    {
        // Guard SERVER — guard blade saja bisa ditembus lewat wire:click.
        if (!auth()->user()?->can('ugd.dokumen.bukaKunci')) {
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
        if (!auth()->user()?->can('ugd.dokumen.hapus')) {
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
        if ($this->checkEmrUGDStatus($this->rjNo) || $this->disabled) {
            $this->dispatch('toast', type: 'error', message: 'EMR pasien terkunci, surat tidak dapat diubah.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt, $ubah, $aksi) {
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo) ?: [];
                $surat = $data['suratKematianUGD'] ?? [];
                if (empty($surat) || ($surat['createdAt'] ?? '') !== $createdAt) {
                    throw new \RuntimeException('Surat tidak ditemukan atau sudah diubah petugas lain. Muat ulang halaman.');
                }

                $suratBaru = $ubah($surat);
                if ($suratBaru === null) {
                    unset($data['suratKematianUGD']);
                } else {
                    $data['suratKematianUGD'] = $suratBaru;
                }
                $this->updateJsonUGD($this->rjNo, $data);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Surat Keterangan Kematian — ' . $aksi . ' (No. ' . (($surat['nomorSurat'] ?? '') ?: '-') . ') oleh ' . (auth()->user()->myuser_name ?? '-'), 'MR');
            });

            $this->muatData();
            $this->resetValidation();
            $this->incrementVersion('modal-surat-kematian-ugd');
            $this->dispatch('toast', type: 'success', message: $pesan);
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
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
                $this->lockUGDRow($this->rjNo);

                $data = $this->findDataUGD($this->rjNo);
                if (empty($data)) {
                    throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
                }

                // Surat ter-TTD = dokumen legal, tak boleh ditimpa diam-diam oleh request lain.
                if ($this->sudahAda && empty($data['suratKematianUGD'])) {
                    throw new \RuntimeException('Surat ini sudah dihapus petugas lain, simpan dibatalkan.');
                }
                if (!empty($data['suratKematianUGD']['isFinal'])) {
                    throw new \RuntimeException('Surat sudah ditandatangani dan dikunci.');
                }

                $entry = $this->newForm;
                if (!$final) {
                    // Draft tidak boleh membawa stempel TTD.
                    $entry = array_replace($entry, ['dokterPenerang' => '', 'dokterPenerangCode' => '', 'dokterPenerangDate' => '']);
                }
                $entry['isFinal'] = $final;
                $entry['createdAt'] = $data['suratKematianUGD']['createdAt'] ?? Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
                // Stempel versi klausul hanya sekali, saat record dibuat.
                $entry['clauseVersion'] = $data['suratKematianUGD']['clauseVersion'] ?? SuratKematianClause::CURRENT;

                $data['suratKematianUGD'] = $entry;

                $this->updateJsonUGD($this->rjNo, $data);
                $this->appendAdminLogUGD((int) $this->rjNo, 'Surat Keterangan Kematian — ' . $aksi . ' (No. ' . ($entry['nomorSurat'] ?: '-') . ')', 'MR');
            });

            $this->muatData();
            $this->incrementVersion('modal-surat-kematian-ugd');
            $this->dispatch('toast', type: 'success', message: $final ? 'Surat kematian ditandatangani & dikunci.' : 'Draft surat kematian tersimpan.');
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    /* ===============================
     | DEFAULT
     =============================== */
    private function defaultForm(): array
    {
        return [
            'nomorSurat' => '',
            'tanggalMeninggal' => '',
            'tempatMeninggal' => 'Instalasi Gawat Darurat',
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
        :nonaktif="$disabled || !$rjNo">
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
            Surat keterangan kematian pasien meninggal di IGD, berformat Sertifikat Medis Penyebab Kematian (SMPK)
            Kemenkes: penyebab a–d beserta selang waktunya, cara kematian, dan data medis lain. Sekali ditandatangani
            dokter, surat terkunci dan dikirim ke SATUSEHAT.
        </p>

        @if ($sudahAda && !empty($newForm['nomorSurat']))
            <div class="overflow-x-auto">
                <h4 class="mb-2 text-sm font-semibold text-body dark:text-gray-300">Surat Tersimpan</h4>
                <table class="min-w-full text-sm border rounded-lg border-hairline dark:border-gray-700">
                    <thead class="bg-surface-soft dark:bg-gray-800">
                        <tr>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">No. Surat</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Waktu Meninggal</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Dokter</th>
                            <th class="px-3 py-2 font-semibold text-left text-body dark:text-gray-300">Status</th>
                            <th class="px-3 py-2 font-semibold text-right text-body dark:text-gray-300">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-t border-hairline dark:border-gray-700">
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ $newForm['nomorSurat'] }}</td>
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ $newForm['tanggalMeninggal'] ?: '-' }}</td>
                            <td class="px-3 py-2 text-body dark:text-gray-300">{{ $newForm['dokterPenerang'] ?: '-' }}</td>
                            <td class="px-3 py-2">
                                @if ($isFinal)
                                    <x-badge variant="success">Ditandatangani</x-badge>
                                @else
                                    <x-badge variant="warning">Draft</x-badge>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                <x-modul-dokumen.aksi-entri jalur="ugd" :kunci="$newForm['createdAt']" :final="$isFinal" :terkunci="$emrTerkunci"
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
    <x-modal name="rm-surat-kematian-ugd-{{ $rjNo }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-surat-kematian-ugd', [$rjNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="Surat Keterangan Kematian"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="UGD" :readOnly="$isFormLocked">
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="sk-ugd-display-pasien-{{ $rjNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    {{-- Display Pasien — surat legal, identitas harus terlihat saat mengisi --}}

                    <div
                        class="p-6 space-y-4 border shadow-sm bg-canvas border-hairline sm:p-8 rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                        {{-- Ringkasan dari Screening (read-only), hanya bila pasien sudah meninggal saat datang --}}
                        @if (($screening['triaseSaran'] ?? '') === 'P0')
                        <div
                            class="px-3 py-2 text-base border rounded-lg bg-blue-50 border-blue-200 text-blue-800 dark:bg-blue-900/20 dark:border-blue-800 dark:text-blue-200">
                            Dasar surat ini: hasil Screening UGD <strong>P0 — Meninggal</strong>.
                            @if (!empty($screening['waktuMeninggal']))
                                Waktu meninggal tercatat <strong>{{ $screening['waktuMeninggal'] }}</strong>.
                            @endif
                            @if (!empty($screening['dokterPenyataMeninggal']))
                                Dinyatakan oleh <strong>{{ $screening['dokterPenyataMeninggal'] }}</strong>.
                            @endif
                        </div>
                        @endif

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <x-input-label value="Nomor Surat" />
                        <x-text-input :value="$newForm['nomorSurat'] ?? ''" disabled class="w-full mt-1" />
                        <p class="mt-1 text-sm text-muted dark:text-gray-400">
                            Dibuat otomatis (stempel waktu). Tetap sama setelah surat disimpan.
                        </p>
                        <x-input-error :messages="$errors->get('newForm.nomorSurat')" class="mt-1" />
                    </div>

                    <div>
                        <x-input-label value="Tanggal / Jam Meninggal" :required="true" />
                        <div class="flex items-center gap-2 mt-1">
                            <x-text-input wire:model.blur="newForm.tanggalMeninggal" placeholder="dd/mm/yyyy hh:mm:ss"
                                :disabled="$isFormLocked" :error="$errors->has('newForm.tanggalMeninggal')"
                                class="w-full" />
                            <x-now-button wire:click="setTanggalMeninggalSekarang" :disabled="$isFormLocked" />
                        </div>
                        <x-input-error :messages="$errors->get('newForm.tanggalMeninggal')" class="mt-1" />
                    </div>
                </div>

                <div>
                    <x-input-label value="Tempat Meninggal" :required="true" />
                    <x-text-input wire:model.blur="newForm.tempatMeninggal" :disabled="$isFormLocked"
                        :error="$errors->has('newForm.tempatMeninggal')" class="w-full mt-1" />
                    <x-input-error :messages="$errors->get('newForm.tempatMeninggal')" class="mt-1" />
                </div>

                <x-modul-dokumen.isian-smpk :newForm="$newForm" :isFormLocked="$isFormLocked" :idUnik="$rjNo"
                    :tampilKematianPerempuan="$tampilKematianPerempuan" :tampilKematianBayi="$tampilKematianBayi" />

                <div>
                    <x-input-label value="Keterangan Tambahan" />
                    <x-textarea wire:model.blur="newForm.keterangan" rows="2" placeholder="Opsional..."
                        :disabled="$isFormLocked" class="w-full mt-1" />
                </div>

                {{-- TTD Dokter --}}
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

            {{-- FOOTER --}}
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

    {{-- Opener cetak PDF --}}
    <livewire:pages::components.modul-dokumen.ugd.surat-kematian.cetak-surat-kematian
        wire:key="cetak-surat-kematian-ugd-{{ $rjNo ?? 'init' }}" />
</div>
