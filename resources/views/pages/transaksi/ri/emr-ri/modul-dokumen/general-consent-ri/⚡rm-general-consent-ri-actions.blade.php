<?php
// resources/views/pages/transaksi/ri/emr-ri/modul-dokumen/general-consent-ri/rm-general-consent-ri-actions.blade.php

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\Clause\GeneralConsentClause;
use App\Support\TtdUser;
use App\Support\TtdPasien;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $riHdrNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    /**
     * IRISAN dokumen: hanya cabang `generalConsentPasienRI`.
     *
     * Dokumen `datadaftar*_json` utuh sengaja TIDAK disimpan di properti publik — properti
     * publik ikut snapshot Livewire dan dikirim bolak-balik tiap request, dan TTD pasien di
     * cabang ini berupa data-URL base64 yang membuat dokumen membengkak. Untuk MENYIMPAN,
     * dokumen utuh tetap dibaca ulang dari DB di dalam transaksi + lock.
     */
    public array $generalConsent = [];

    /** Nama pasien untuk isian awal Nama Pasien/Wali (dulu dibaca dari dokumen penuh). */
    public ?string $regName = null;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-general-consent-ri'];

    // ── Form fields top-level untuk wire:model ──
    public string $wali = '';
    public string $waliHubungan = ''; // HPK 4.2
    public string $agreement = '1';
    public string $signature = '';

    // HPK 1 EP-c — Pihak yg diberi akses info medis (max 5 baris).
    public array $pihakInfoMedis = [
        ['nama' => '', 'hubungan' => '', 'noHp' => ''],
    ];

    public array $agreementOptions = [['value' => '1', 'label' => 'Setuju'], ['value' => '0', 'label' => 'Tidak Setuju']];

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->generalConsent = $data['generalConsentPasienRI'] ?? $this->defaultConsent();
        $this->regName = $data['regName'] ?? null;
        $this->regNo = $data['regNo'] ?? null;
    }

    public array $waliHubunganOptions = [
        ['value' => 'pasien', 'label' => 'Pasien Sendiri'],
        ['value' => 'suami', 'label' => 'Suami'],
        ['value' => 'istri', 'label' => 'Istri'],
        ['value' => 'ayah', 'label' => 'Ayah'],
        ['value' => 'ibu', 'label' => 'Ibu'],
        ['value' => 'anak', 'label' => 'Anak'],
        ['value' => 'saudara', 'label' => 'Saudara'],
        ['value' => 'wali_hukum', 'label' => 'Wali Hukum'],
        ['value' => 'lainnya', 'label' => 'Lainnya'],
    ];

    public function mount(?string $riHdrNo = null, bool $disabled = false): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-general-consent-ri']);

        if ($this->riHdrNo) {
            $data = $this->findDataRI($this->riHdrNo);
            if ($data) {
                $this->muatDariDokumen($data);
                // Terkunci bila EMR terkunci, dinonaktifkan, ATAU sudah di-TTD petugas (final).
                $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $disabled
                    || !empty($data['generalConsentPasienRI']['petugasPemeriksa'] ?? '');
            }
        }
    }

    public function rendering(): void
    {
        $this->generalConsent = array_replace_recursive($this->defaultConsent(), $this->generalConsent);
    }

    /* ===============================
     | OPEN MODAL
     =============================== */
    public function openModal(): void
    {
        if (!$this->riHdrNo || $this->disabled) {
            return;
        }

        $this->resetValidation();

        $data = $this->findDataRI($this->riHdrNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data RI tidak ditemukan.');
            return;
        }

        $this->muatDariDokumen($data);

        $consent = $this->generalConsent;
        // Default Nama Pasien/Wali = nama pasien & hubungan = Pasien Sendiri bila belum diisi (pola penundaan)
        $this->wali = ($consent['wali'] ?? '') ?: ($this->regName ?? '');
        $this->waliHubungan = ($consent['waliHubungan'] ?? '') ?: 'pasien';
        $this->agreement = $consent['agreement'] ?? '1';
        $this->signature = $consent['signature'] ?? '';

        $loaded = $consent['pihakInfoMedis'] ?? [];
        $this->pihakInfoMedis = !empty($loaded) ? $loaded : [['nama' => '', 'hubungan' => '', 'noHp' => '']];

        $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled
            || !empty($consent['petugasPemeriksa'] ?? '');
        $this->incrementVersion('modal-general-consent-ri');

        $this->dispatch('open-modal', name: "rm-general-consent-ri-{$this->riHdrNo}");
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: "rm-general-consent-ri-{$this->riHdrNo}");
    }

    /* ===============================
     | VALIDATION
     =============================== */
    protected function rules(): array
    {
        return [
            'signature' => 'required|string',
            'wali' => 'required|string|max:200',
            'waliHubungan' => 'required|string|max:50',
            'agreement' => 'required|in:1',
            // Pihak yang Diberi Akses Info Medis: wajib minimal 1 entri ber-Nama
            'pihakInfoMedis' => [
                function ($attribute, $value, $fail) {
                    if (!collect($value)->contains(fn($p) => filled(trim($p['nama'] ?? '')))) {
                        $fail('Minimal 1 pihak yang diberi akses informasi medis wajib diisi (isi Nama).');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'agreement.in' => 'Persetujuan Pelayanan harus "Setuju" agar General Consent dapat diproses.',
            'agreement.required' => ':attribute wajib diisi.',
            'signature.required' => ':attribute wajib diisi.',
            'wali.required' => ':attribute wajib diisi.',
            'wali.max' => ':attribute maksimal :max karakter.',
            'waliHubungan.required' => ':attribute wajib diisi.',
            'waliHubungan.max' => ':attribute maksimal :max karakter.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'signature' => 'Tanda tangan pasien/wali',
            'wali' => 'Nama wali',
            'waliHubungan' => 'Hubungan wali',
            'agreement' => 'Persetujuan',
        ];
    }

    public function updated(string $name, mixed $value): void
    {
        $map = [
            'wali' => 'wali',
            'waliHubungan' => 'waliHubungan',
            'agreement' => 'agreement',
        ];
        if (isset($map[$name])) {
            $this->generalConsent[$map[$name]] = $value;
        }

        if (str_starts_with($name, 'pihakInfoMedis.')) {
            $this->generalConsent['pihakInfoMedis'] = $this->pihakInfoMedis;
        }

        if ($name === 'agreement') {
            $this->validateOnly('agreement');
        }
    }

    public function addPihakInfo(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        if (count($this->pihakInfoMedis) >= 5) {
            $this->dispatch('toast', type: 'warning', message: 'Maksimal 5 pihak.');
            return;
        }
        $this->pihakInfoMedis[] = ['nama' => '', 'hubungan' => '', 'noHp' => ''];
    }

    public function removePihakInfo(int $index): void
    {
        if ($this->isFormLocked) {
            return;
        }
        if (count($this->pihakInfoMedis) <= 1) {
            $this->pihakInfoMedis = [['nama' => '', 'hubungan' => '', 'noHp' => '']];
        } else {
            unset($this->pihakInfoMedis[$index]);
            $this->pihakInfoMedis = array_values($this->pihakInfoMedis);
        }
        $this->generalConsent['pihakInfoMedis'] = $this->pihakInfoMedis;
    }

    public function setSignature(string $dataUrl): void
    {
        if ($this->isFormLocked) {
            return;
        }
        // Gambarnya masuk RSTXN_TTDS SEKARANG; properti & JSON cukup memegang referensi "TTD:<no>"
        // supaya +-27.000 karakter base64 tidak ikut snapshot tiap request selama form terbuka.
        // Tabel belum terpasang / insert gagal -> simpan() mengembalikan data-URL-nya (perilaku lama).
        $nilaiTtd = TtdPasien::simpan($dataUrl, $this->regNo);
        $this->signature = $nilaiTtd;
        $this->generalConsent['signature'] = $nilaiTtd;
        $this->generalConsent['signatureDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    public function clearSignature(): void
    {
        if ($this->isFormLocked) {
            return;
        }
        $this->signature = '';
        $this->generalConsent['signature'] = '';
        $this->generalConsent['signatureDate'] = '';
        $this->incrementVersion('modal-general-consent-ri');
    }

    public function setPetugasPemeriksa(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        if (!empty($this->generalConsent['petugasPemeriksa'])) {
            $this->dispatch('toast', type: 'error', message: 'Tanda tangan petugas pemberi penjelasan sudah ada.');
            return;
        }

        // TTD petugas = finalize: wajib lengkap. Draft (tombol Simpan) boleh belum lengkap.
        $this->validateWithToast();

        $cleanPihak = collect($this->pihakInfoMedis)
            ->filter(fn($pihak) => !empty(trim($pihak['nama'] ?? '')) || !empty(trim($pihak['hubungan'] ?? '')) || !empty(trim($pihak['noHp'] ?? '')))
            ->values()
            ->toArray();
        $this->generalConsent['pihakInfoMedis'] = $cleanPihak;
        // Sync field prop top-level (pre-fill wali/hubungan/agreement tak ter-updated bila user tak mengedit)
        $this->generalConsent['wali'] = $this->wali;
        $this->generalConsent['waliHubungan'] = $this->waliHubungan;
        $this->generalConsent['agreement'] = $this->agreement;
        $this->generalConsent['petugasPemeriksa'] = auth()->user()->myuser_name ?? '';
        $this->generalConsent['petugasPemeriksaCode'] = auth()->user()->myuser_code ?? '';
        $this->generalConsent['petugasPemeriksaDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                // Simpan seluruh isian form (in-memory) sekaligus stempel TTD petugas → kunci.
                $fresh['generalConsentPasienRI'] = array_replace($fresh['generalConsentPasienRI'] ?? $this->defaultConsent(), (array) ($this->generalConsent ?? []));

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, 'TTD Petugas + kunci General Consent — TTD pasien ' . ($fresh['generalConsentPasienRI']['signatureDate'] ?? '-'), 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            $this->isFormLocked = true;
            $this->incrementVersion('modal-general-consent-ri');
            $this->dispatch('toast', type: 'success', message: 'General Consent tervalidasi, tersimpan, dan terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal: ' . $e->getMessage());
        }
    }

    /* ===============================
     | BUKA KUNCI (unlock) — hanya Admin / Manager keatas.
     | Mencabut TTD petugas pemeriksa (yang mengunci); TTD pasien DIPERTAHANKAN.
     | Form kembali dapat diedit lalu di-TTD & dikunci ulang.
     =============================== */
    private function bolehBukaKunci(): bool
    {
        return (bool) auth()->user()?->can('ri.dokumen.bukaKunci');
    }

    public function bukaKunci(): void
    {
        if (!$this->bolehBukaKunci()) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->checkEmrRIStatus($this->riHdrNo)) {
            $this->dispatch('toast', type: 'error', message: 'Pasien sudah pulang — tidak dapat membuka kunci.');
            return;
        }

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);
                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $gc = $fresh['generalConsentPasienRI'] ?? [];
                // Cabut kunci = hapus TTD petugas pemeriksa; TTD pasien tetap.
                $gc['petugasPemeriksa'] = '';
                $gc['petugasPemeriksaCode'] = '';
                $gc['petugasPemeriksaDate'] = '';
                $fresh['generalConsentPasienRI'] = $gc;
                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);
                $this->appendAdminLogRI((int) $this->riHdrNo, 'Buka kunci General Consent — TTD petugas dicabut (oleh ' . (auth()->user()->myuser_name ?? auth()->user()->name ?? '-') . ')', 'MR');
            });

            $this->isFormLocked = $this->checkEmrRIStatus($this->riHdrNo) || $this->disabled
                || !empty($this->generalConsent['petugasPemeriksa'] ?? '');
            $this->incrementVersion('modal-general-consent-ri');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD petugas dicabut. Silakan koreksi lalu TTD & kunci ulang.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $e->getMessage());
        }
    }

    public function save(): void
    {
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }

        // Draft: boleh simpan sebagian (nyicil). Validasi lengkap + kunci dilakukan saat TTD Petugas.

        $cleanPihak = collect($this->pihakInfoMedis)
            ->filter(fn($pihak) => !empty(trim($pihak['nama'] ?? '')) || !empty(trim($pihak['hubungan'] ?? '')) || !empty(trim($pihak['noHp'] ?? '')))
            ->values()
            ->toArray();
        $this->generalConsent['pihakInfoMedis'] = $cleanPihak;
        // Sync field prop top-level (pre-fill wali/hubungan/agreement tak ter-updated bila user tak mengedit)
        $this->generalConsent['wali'] = $this->wali;
        $this->generalConsent['waliHubungan'] = $this->waliHubungan;
        $this->generalConsent['agreement'] = $this->agreement;

        try {
            DB::transaction(function () {
                $this->lockRIRow($this->riHdrNo);

                $fresh = $this->findDataRI($this->riHdrNo) ?: [];
                $isBaru = empty($fresh['generalConsentPasienRI']['signatureDate']);
                $fresh['generalConsentPasienRI'] = array_replace($fresh['generalConsentPasienRI'] ?? $this->defaultConsent(), (array) ($this->generalConsent ?? []));

                $this->updateJsonRI((int) $this->riHdrNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogRI((int) $this->riHdrNo, ($isBaru ? 'Buat' : 'Update') . ' General Consent — TTD ' . ($fresh['generalConsentPasienRI']['signatureDate'] ?? '-'), 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ri-data', riHdrNo: $this->riHdrNo);

            $this->incrementVersion('modal-general-consent-ri');
            $this->dispatch('toast', type: 'success', message: 'General Consent berhasil disimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan: ' . $e->getMessage());
        }
    }

    public function cetak()
    {
        $consent = $this->generalConsent ?? null;
        if (!$consent || !is_array($consent) || empty($consent['signature'])) {
            $this->dispatch('toast', type: 'error', message: 'Data General Consent belum tersedia.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $pasienData = $this->findDataMasterPasien($this->regNo ?? '');
            $pasien = $pasienData['pasien'] ?? [];

            // Hitung umur
            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])->diff(Carbon::now(config('app.timezone')))->format('%y Thn, %m Bln %d Hr');
                } catch (\Throwable) {
                    $pasien['thn'] = '-';
                }
            }

            // TTD Petugas
            $ttdPetugasPath = null;
            $petugasCode = $consent['petugasPemeriksaCode'] ?? null;
            if ($petugasCode) {
                $ttdPath = DB::table('users')->where('myuser_code', $petugasCode)->value('myuser_ttd_image');
                if (!empty($ttdPath) && file_exists(TtdUser::pathBerkas($ttdPath))) {
                    $ttdPetugasPath = TtdUser::pathBerkas($ttdPath);
                }
            }

            $data = array_merge($pasien, [
                // Dokumen dibaca ULANG saat cetak, bukan disimpan di properti publik: cetak
                // adalah aksi jarang, dan nilainya justru paling segar.
                'dataRi' => $this->findDataRI($this->riHdrNo) ?: [],
                'consent' => $consent,
                'identitasRs' => $identitasRs,
                'ttdPetugasPath' => $ttdPetugasPath,
                'tglCetak' => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);

            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.general-consent.cetak-general-consent-ri-print', ['data' => $data])->setPaper('A4');

            $this->dispatch('toast', type: 'success', message: 'Berhasil mencetak General Consent.');
            return response()->streamDownload(fn() => print $pdf->output(), 'general-consent-ri-' . ($pasien['regNo'] ?? $this->riHdrNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }

    private function defaultConsent(): array
    {
        return [
            'signature' => '',
            'signatureDate' => '',
            'wali' => '',
            'waliHubungan' => '',
            'agreement' => '1',
            'pihakInfoMedis' => [],
            'petugasPemeriksa' => '',
            'petugasPemeriksaCode' => '',
            'petugasPemeriksaDate' => '',
            // Versi klausul yang berlaku saat record dibuat (stempel; utk cetak ulang sesuai redaksi saat TTD)
            'clauseVersion' => GeneralConsentClause::CURRENT,
        ];
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->generalConsent = [];
        $this->regName = null;
        $this->signature = '';
        $this->wali = '';
        $this->waliHubungan = '';
        $this->agreement = '1';
        $this->pihakInfoMedis = [['nama' => '', 'hubungan' => '', 'noHp' => '']];
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php
        $gc = $generalConsent ?? [];
        $gcSigned = !empty($gc['signature']);
    @endphp

    <x-modul-dokumen.kartu judul="General Consent"
        tombol="Buka General Consent"
        :nonaktif="$disabled || !$riHdrNo">
        <x-slot:deskripsi>Persetujuan umum pasien terhadap pelayanan rawat inap, hak & tanggung jawab, serta perlindungan data.</x-slot:deskripsi>
        <x-slot:badge>
            @if ($gcSigned)
                <x-badge class="shrink-0 whitespace-nowrap" variant="success">Sudah ditandatangani</x-badge>
            @else
                <x-badge class="shrink-0 whitespace-nowrap" variant="warning">Belum ditandatangani</x-badge>
            @endif
        </x-slot:badge>
        <x-slot:ringkasan>
            @if ($gcSigned)
                <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3 text-muted dark:text-gray-300">
                    <div>
                        <dt class="text-sm uppercase text-muted-soft">Wali</dt>
                        <dd class="font-medium">{{ $gc['wali'] ?? '-' }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm uppercase text-muted-soft">Persetujuan</dt>
                        <dd class="font-medium">
                            {{ ($gc['agreement'] ?? '1') === '1' ? 'Setuju' : 'Tidak Setuju' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-sm uppercase text-muted-soft">Tanggal TTD</dt>
                        <dd class="font-medium">{{ $gc['signatureDate'] ?? '-' }}</dd>
                    </div>
                </dl>
            @endif
        </x-slot:ringkasan>
    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="rm-general-consent-ri-{{ $riHdrNo ?? 'init' }}" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full"
            wire:key="{{ $this->renderKey('modal-general-consent-ri', [$riHdrNo ?? 'new']) }}">
            <x-modul-dokumen.header judul="General Consent"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                jalur="RI" :readOnly="$isFormLocked">
                Persetujuan umum pasien rawat inap — tampilan ini dapat diputar ke arah pasien
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ri.display-pasien-ri.display-pasien-ri :riHdrNo="$riHdrNo"
                    wire:key="gc-ri-display-pasien-{{ $riHdrNo ?? 'init' }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    {{-- Display Pasien --}}

                    {{-- Isi Persetujuan (partial reusable) — entry pihak akses dirender via slot,
                         langsung di bawah paragraf izin akses info medis --}}
                    <x-consent.general-consent-ri mode="screen"
                        :consent="['wali' => $wali, 'waliHubungan' => $waliHubungan, 'agreement' => $agreement, 'pihakInfoMedis' => $pihakInfoMedis]"
                        :version="$generalConsent['clauseVersion'] ?? null">

                        {{-- Tabel entry bergaris tipis — selaras tabel di cetakan (No/Nama/Hubungan/No. HP) --}}
                        <div class="overflow-hidden border border-hairline rounded-lg dark:border-gray-700">
                            <div class="grid grid-cols-12 gap-2 px-2 py-1.5 text-xs font-semibold uppercase tracking-wide text-muted bg-surface-soft border-b border-hairline dark:bg-gray-800 dark:border-gray-700 dark:text-gray-400">
                                <span class="col-span-1 text-center">#</span>
                                <span class="col-span-4">Nama</span>
                                <span class="col-span-4">Hubungan</span>
                                <span class="col-span-2">No. HP</span>
                                <span class="col-span-1"></span>
                            </div>

                            <div class="divide-y divide-hairline-soft dark:divide-gray-800">
                            @foreach ($pihakInfoMedis as $index => $pihak)
                                <div wire:key="pihak-info-ri-{{ $index }}"
                                    class="grid grid-cols-12 gap-2 items-start px-2 py-1.5">
                                    <span class="col-span-1 pt-2 text-sm text-center text-muted">
                                        {{ $index + 1 }}
                                    </span>
                                    {{-- Enter-chain ala e-resep ($refs antar field; baris baru via getElementById
                                         karena elemennya belum dirender saat Enter ditekan) --}}
                                    <x-text-input id="pihak-nama-ri-{{ $index }}"
                                        wire:model.live.debounce.500ms="pihakInfoMedis.{{ $index }}.nama"
                                        placeholder="Nama" :disabled="$isFormLocked"
                                        x-on:keydown.enter.prevent="$refs.pihakHub{{ $index }}.focus()"
                                        class="col-span-4 text-sm" />
                                    <x-text-input x-ref="pihakHub{{ $index }}"
                                        wire:model.live.debounce.500ms="pihakInfoMedis.{{ $index }}.hubungan"
                                        placeholder="Hubungan (cth: anak, istri)" :disabled="$isFormLocked"
                                        x-on:keydown.enter.prevent="$refs.pihakHp{{ $index }}.focus()"
                                        class="col-span-4 text-sm" />
                                    <x-text-input x-ref="pihakHp{{ $index }}"
                                        wire:model.live.debounce.500ms="pihakInfoMedis.{{ $index }}.noHp"
                                        placeholder="No. HP" :disabled="$isFormLocked"
                                        x-on:keydown.enter.prevent="$el.blur(); $wire.addPihakInfo().then(() => setTimeout(() => document.getElementById('pihak-nama-ri-{{ $index + 1 }}')?.focus(), 100))"
                                        class="col-span-2 text-sm" />
                                    @if (!$isFormLocked)
                                        <x-hapus-button wire:click="removePihakInfo({{ $index }})" confirm="Hapus item ini?" />
                                    @endif
                                </div>
                            @endforeach
                            </div>
                        </div>

                        <x-input-error :messages="$errors->get('pihakInfoMedis')" class="mt-1" />

                        @if (!$isFormLocked)
                            <div class="flex justify-end">
                                <x-primary-button type="button" wire:click="addPihakInfo"
                                    class="text-sm py-1 px-2">
                                    <x-ikon nama="tambah" />
                                    Tambah
                                </x-primary-button>
                            </div>
                        @endif
                    </x-consent.general-consent-ri>

                    <div
                        class="p-6 space-y-6 bg-canvas border border-hairline shadow-sm sm:p-8 rounded-2xl dark:bg-gray-900 dark:border-gray-700">

                        @if ($isFormLocked)
                            <x-modul-dokumen.banner jenis="terkunci" />
                        @endif

                        @if (!empty($generalConsent))
                            @php $consent = $generalConsent; @endphp

                            {{-- ══ DATA PERSETUJUAN ══ --}}
                            <section class="space-y-4">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                                    Data Persetujuan
                                </h3>

                                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                    <div>
                                        <x-input-label value="Persetujuan Pelayanan *" class="mb-1" />
                                        <x-select-input wire:model.live="agreement" :error="$errors->has('agreement')"
                                            :disabled="$isFormLocked" class="w-full">
                                            @foreach ($agreementOptions as $opt)
                                                <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                            @endforeach
                                        </x-select-input>
                                        <x-input-error :messages="$errors->get('agreement')" class="mt-1" />
                                    </div>

                                </div>

                                @if (($agreement ?? '1') === '1')
                                    <div
                                        class="flex items-start gap-3 px-4 py-3 text-sm border rounded-xl bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-900/20 dark:border-emerald-700 dark:text-emerald-200">
                                        <svg class="w-5 h-5 mt-0.5 shrink-0" fill="none" stroke="currentColor"
                                            viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                        <div>
                                            <p class="font-semibold">Pasien MENYETUJUI General Consent</p>
                                            <p class="mt-0.5">
                                                Persetujuan umum atas pelayanan rawat inap, hak &amp; tanggung jawab, serta
                                                perlindungan data. Tindakan medis spesifik tetap memerlukan
                                                <strong>Inform Consent</strong> tersendiri.
                                            </p>
                                        </div>
                                    </div>
                                @endif
                            </section>

                            {{-- ══ TANDA TANGAN ══ --}}
                            <section class="pt-6 space-y-4 border-t border-hairline dark:border-gray-700">
                                <h3 class="text-base font-semibold text-ink dark:text-gray-200">
                                    Tanda Tangan
                                </h3>

                                <x-input-error :messages="$errors->get('signature')" />

                                <div class="grid grid-cols-1 gap-6 md:grid-cols-2 items-stretch">
                                    {{-- Pasien / Wali --}}
                                    <div class="flex flex-col">
                                        <div
                                            class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                            Pasien / Wali
                                        </div>
                                        @if (!empty($consent['signature']))
                                            <x-signature.signature-result :signature="$consent['signature']"
                                                :disabled="$isFormLocked" wireMethod="clearSignature" />
                                        @elseif (!$isFormLocked)
                                            <x-signature.signature-pad wireMethod="setSignature" />
                                        @else
                                            <p class="py-8 text-sm italic text-center text-muted-soft">Belum
                                                ditandatangani.</p>
                                        @endif

                                        <div class="mt-3">
                                            <x-input-label value="Nama Pasien / Wali *" class="mb-1" />
                                            <x-text-input wire:model.live="wali"
                                                placeholder="Nama lengkap pasien atau wali..." :error="$errors->has('wali')"
                                                :disabled="$isFormLocked" class="w-full" />
                                            <x-input-error :messages="$errors->get('wali')" class="mt-1" />
                                        </div>

                                        <div class="mt-2">
                                            <x-input-label value="Hubungan dengan Pasien *" class="mb-1" />
                                            <x-select-input wire:model.live="waliHubungan"
                                                :error="$errors->has('waliHubungan')" :disabled="$isFormLocked"
                                                class="w-full">
                                                <option value="">— Pilih hubungan —</option>
                                                @foreach ($waliHubunganOptions as $opt)
                                                    <option value="{{ $opt['value'] }}">{{ $opt['label'] }}</option>
                                                @endforeach
                                            </x-select-input>
                                            <x-input-error :messages="$errors->get('waliHubungan')" class="mt-1" />
                                        </div>

                                        @if (!empty($consent['signature']))
                                            <p class="mt-2 text-sm"><span class="text-muted">Waktu TTD:</span>
                                                <span class="font-semibold text-ink dark:text-gray-200">{{ $consent['signatureDate'] ?? '-' }}</span></p>
                                        @endif
                                    </div>

                                    {{-- Petugas Pemberi Penjelasan --}}
                                    <div class="flex flex-col">
                                        <div
                                            class="mb-2 text-sm font-semibold tracking-wide text-center text-muted uppercase dark:text-gray-400">
                                            Petugas Pemberi Penjelasan
                                        </div>
                                        @if (empty($consent['petugasPemeriksa']) && !empty($consent['signature']))
                                            <div class="mb-2 text-center">
                                                <x-badge variant="warning">Menunggu TTD Petugas</x-badge>
                                            </div>
                                        @endif
                                        <x-signature.ttd-petugas :framed="false" :allowClear="false"
                                            :ttd="$consent['petugasPemeriksa'] ?? ''"
                                            :date="$consent['petugasPemeriksaDate'] ?? ''"
                                            :code="$consent['petugasPemeriksaCode'] ?? ''" :locked="$isFormLocked"
                                            sign="setPetugasPemeriksa" label="" signLabel="TTD sebagai Petugas" />
                                    </div>
                                </div>
                            </section>

                        @else
                            <div
                                class="flex flex-col items-center justify-center py-16 text-gray-300 dark:text-gray-600">
                                <svg class="w-10 h-10 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                        d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                <p class="text-sm font-medium">Data RI belum dimuat</p>
                            </div>
                        @endif

                    </div>
                </div>
            </div>

            {{-- FOOTER --}}
            <div
                class="sticky bottom-0 z-10 px-6 py-4 bg-canvas border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                {{-- Satu baris: Tutup · Cetak · Buka Kunci · Simpan (primary paling kanan) --}}
                <div class="flex flex-wrap items-center justify-end gap-3">
                    <x-secondary-button wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>

                    @if ($riHdrNo)
                        <x-cetak-button wire:click="cetak" label="Cetak" />

                        @if ($isFormLocked && !empty($consent['petugasPemeriksa']))
                            @can('ri.dokumen.bukaKunci')
                                <x-confirm-button variant="warning-soft" action="bukaKunci()"
                                    title="Buka Kunci General Consent"
                                    message="TTD petugas akan dicabut & form dapat diedit kembali. Lanjutkan?"
                                    confirmText="Ya, Buka Kunci"
                                    class="gap-1.5">
                                    <x-ikon nama="buka-kunci" ukuran="w-5 h-5" />
                                    Buka Kunci
                                </x-confirm-button>
                            @endcan
                        @endif

                        @if (!$isFormLocked)
                            <x-primary-button wire:click.prevent="save" wire:loading.attr="disabled"
                                wire:target="save" class="gap-2 min-w-[160px] justify-center">
                                <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan General Consent</span>
                                <span wire:loading wire:target="save"><x-loading class="w-4 h-4" />
                                    Menyimpan...</span>
                            </x-primary-button>
                        @endif
                    @endif
                </div>
            </div>

        </div>
    </x-modal>
</div>
