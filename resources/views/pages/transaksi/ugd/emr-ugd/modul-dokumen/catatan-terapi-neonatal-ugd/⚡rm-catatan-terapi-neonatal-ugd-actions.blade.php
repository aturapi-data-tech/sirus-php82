<?php
// resources/views/pages/transaksi/ugd/emr-ugd/modul-dokumen/catatan-terapi-neonatal-ugd/rm-catatan-terapi-neonatal-ugd-actions.blade.php
// Port dari RI (catatan-terapi-neonatal-ri) — blade cetak DIPAKAI BERSAMA RI (satu formulir satu kode RM).
// Ubah logika di RI = ubah juga salinan UGD ini.
// Dokumen VK/Kebidanan — Catatan Terapi & Perencanaan Keperawatan Neonatal (RM 08.c).
// Pola: multi-entri append-only (Draft + Lanjutkan Pengisian + TTD-Kunci + Lihat read-only + tabel expandable),
// disimpan ke datadaftarugd_json. Setiap entri = 1 baris catatan (Terapi Dokter atau Perencanaan Keperawatan).
// Kunci entri stabil = createdAt. TTD = stempel nama user login (ttdSaya = FINALIZE/kunci), tanpa TTD gambar.

use Livewire\Attributes\On;
use Livewire\Component;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\TtdUser;

new class extends Component {
    use EmrUGDTrait, MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait;

    public bool $isFormLocked = false;
    public ?string $rjNo = null;
    public ?string $regNo = null;
    public bool $disabled = false;

    public array $renderVersions = [];
    protected array $renderAreas = ['modal-catatan-terapi-neonatal-ugd'];

    /** Key penyimpanan di datadaftarugd_json */
    private string $jsonKey = 'catatanTerapiNeonatalUGD';

    public array $newForm = [
        'jenis'      => '',   // Terapi Dokter | Perencanaan Keperawatan
        'tglJam'     => '',
        'keterangan' => '',   // penatalaksanaan/terapi ATAU perencanaan & tindakan keperawatan
        'icd9'       => '',   // hanya relevan bila jenis Terapi Dokter
        'ttd'        => '',   // nama penanda-tangan (myuser_name)
        'ttdDate'    => '',   // tgl/jam TTD (d/m/Y H:i:s)
        'ttdCode'    => '',   // myuser_code penanda-tangan
    ];

    public array $entriList = [];

    public array $jenisOptions = ['Terapi Dokter', 'Perencanaan Keperawatan'];

    // Kunci entri yang sedang diedit (createdAt = kunci stabil, di-set saat entri pertama dibuat).
    // null = sedang membuat entri baru.
    public ?string $editingKey = null;

    /** Isi modal baru dirender sesudah dibuka, supaya membuka daftar dokumen tetap ringan. */
    public bool $modalTerbuka = false;

    // true = entri terkunci sedang ditampilkan di form dalam mode read-only (lihat saja, tak bisa edit).
    public bool $viewOnly = false;

    /** Dokumen dibaca sebagai variabel LOKAL; hanya irisan di bawah ini yang disimpan. */
    private function muatDariDokumen(array $data): void
    {
        $this->regNo = $data['regNo'] ?? null;
        $this->entriList = is_array($data[$this->jsonKey] ?? null) ? $data[$this->jsonKey] : [];
    }

    protected function rules(): array
    {
        return [];
    }

    /* ===============================
     | MOUNT
     =============================== */
    public function mount(?string $rjNo = null, bool $disabled = false): void
    {
        $this->rjNo = $rjNo ?: null;
        $this->disabled = $disabled;
        $this->registerAreas(['modal-catatan-terapi-neonatal-ugd']);

        if ($this->rjNo) {
            $data = $this->findDataUGD($this->rjNo);
            if ($data) {
                $this->muatDariDokumen($data);
                $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $disabled;
            }
        }
    }

    /* ===============================
     | OPEN / CLOSE MODAL
     =============================== */
    public function openModal(): void
    {
        if (!$this->rjNo || $this->disabled || !$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menambah entri.');
            return;
        }

        $this->cancelEdit();
        $this->bukaFormulir();
    }

    /** Daftar dibaca ulang dari DB: petugas lain bisa saja sudah menambah, mengubah, atau mengunci entri. */
    private function bacaUlangDokumen(): bool
    {
        $data = $this->findDataUGD($this->rjNo);
        if (!$data) {
            $this->dispatch('toast', type: 'error', message: 'Data UGD tidak ditemukan.');
            return false;
        }
        $this->muatDariDokumen($data);
        $this->isFormLocked = $this->checkEmrUGDStatus($this->rjNo) || $this->disabled;

        return true;
    }

    /** Menampilkan modal dengan isi formulir yang sudah disiapkan (kosong, lanjutan draft, atau hanya lihat). */
    private function bukaFormulir(): void
    {
        $this->modalTerbuka = true;
        $this->dispatch('open-modal', name: 'catatan-terapi-neonatal-ugd');
    }

    /** Dipanggil sesudah simpan/kunci, peringatan "belum disimpan" & tombol Tutup; isian tersisa sengaja dibuang. */
    public function closeModal(): void
    {
        $this->cancelEdit();
        $this->dispatch('catatan-terapi-neonatal-ugd-bersih');
        $this->dispatch('close-modal', name: 'catatan-terapi-neonatal-ugd');
    }

    /* ===============================
     | SET TANGGAL/JAM SEKARANG
     =============================== */
    public function setNow(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['tglJam'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');
    }

    /* ===============================
     | HELPER — status & bentuk entri
     =============================== */
    // Entri dianggap FINAL/terkunci bila flag finalized true; entri lama (tanpa flag) yang sudah
    // ada TTD (nama penanda) dianggap final (kompatibilitas data lama).
    public function entryIsFinal(array $entri): bool
    {
        return array_key_exists('finalized', $entri) ? (bool) $entri['finalized'] : !empty($entri['ttd']);
    }

    // Susun array entri dari state form. $key = createdAt (kunci stabil); $finalized = status kunci.
    private function buildEntry(string $key, bool $finalized): array
    {
        return [
            'jenis'      => $this->newForm['jenis'] ?? '',
            'tglJam'     => $this->newForm['tglJam'] ?? '',
            'keterangan' => $this->newForm['keterangan'] ?? '',
            'icd9'       => $this->newForm['icd9'] ?? '',
            'ttd'        => $this->newForm['ttd'] ?? '',
            'ttdCode'    => $this->newForm['ttdCode'] ?? '',
            'ttdDate'    => $this->newForm['ttdDate'] ?? '',
            'createdAt'  => $key,
            'finalized'  => $finalized,
        ];
    }

    // Cek: jenis catatan dipilih & keterangan terisi (inti minimal).
    private function adaCatatanInti(): bool
    {
        return filled($this->newForm['jenis'] ?? null) && filled($this->newForm['keterangan'] ?? null);
    }

    // Simpan entri (add/update by createdAt) dengan status $finalized. Dipakai draft & kunci.
    private function persistEntry(string $key, bool $finalized, string $logVerb): void
    {
        $entry = $this->buildEntry($key, $finalized);

        DB::transaction(function () use ($entry, $key, $logVerb) {
            $this->lockUGDRow($this->rjNo);

            $fresh = $this->findDataUGD($this->rjNo) ?: [];
            if (empty($fresh)) {
                throw new \RuntimeException('Data UGD tidak ditemukan, simpan dibatalkan.');
            }
            if (!isset($fresh[$this->jsonKey]) || !is_array($fresh[$this->jsonKey])) {
                $fresh[$this->jsonKey] = [];
            }

            $list = $fresh[$this->jsonKey];
            $idx = collect($list)->search(fn($it) => ($it['createdAt'] ?? '') === $key);
            if ($idx === false) {
                $list[] = $entry;
            } else {
                if ($this->entryIsFinal($list[$idx])) {
                    throw new \RuntimeException('Entri sudah terkunci, tidak dapat diubah.');
                }
                $list[$idx] = $entry;
            }
            $fresh[$this->jsonKey] = array_values($list);

            $this->updateJsonUGD((int) $this->rjNo, $fresh);
            $this->muatDariDokumen($fresh);

            $this->appendAdminLogUGD((int) $this->rjNo, $logVerb . ' Catatan Terapi Neonatal — ' . (($entry['jenis'] ?? '') ?: '-') . ' — ' . (($entry['tglJam'] ?? '') ?: '-') . ' (' . $key . ')', 'MR');
        });
        $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);
    }

    /* ===============================
     | SIMPAN DRAFT (nyicil, tanpa wajib TTD)
     =============================== */
    #[On('simpan-catatan-terapi-neonatal-ugd')]
    public function saveDraft(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menyimpan.');
            return;
        }
        if (!$this->adaCatatanInti()) {
            $this->dispatch('toast', type: 'error', message: 'Pilih jenis catatan dan isi keterangan.');
            return;
        }

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, false, 'Simpan draft');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Draft tersimpan.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan draft: ' . $e->getMessage());
        }
    }

    /* ===============================
     | TTD PETUGAS = FINALIZE (kunci entri)
     | Stempel nama user login + tgl/jam → kunci entri.
     =============================== */
    public function ttdSaya(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        if (!$this->adaCatatanInti()) {
            $this->dispatch('toast', type: 'error', message: 'Pilih jenis catatan dan isi keterangan sebelum TTD.');
            return;
        }

        // Stempel TTD petugas = user login.
        $this->newForm['ttd']     = auth()->user()->myuser_name ?? '';
        $this->newForm['ttdCode'] = auth()->user()->myuser_code ?? '';
        $this->newForm['ttdDate'] = Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        $key = $this->editingKey ?: Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s');

        try {
            $this->persistEntry($key, true, 'Kunci (TTD)');
            $this->closeModal();
            $this->dispatch('toast', type: 'success', message: 'Catatan ditandatangani & terkunci.');
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal mengunci: ' . $e->getMessage());
        }
    }

    /** Batalkan TTD pada form (saat draft/edit, sebelum finalize benar-benar tersimpan). */
    public function hapusTtd(): void
    {
        if ($this->isFormLocked || $this->viewOnly) {
            return;
        }
        $this->newForm['ttd']     = '';
        $this->newForm['ttdCode'] = '';
        $this->newForm['ttdDate'] = '';
    }

    /* ===============================
     | BUKA KUNCI (Gate ugd.dokumen.bukaKunci) — cabut TTD petugas, entri kembali Draft.
     =============================== */
    public function bukaKunci(string $createdAt): void
    {
        if (!auth()->user()?->can('ugd.dokumen.bukaKunci')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang membuka kunci.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $list = is_array($fresh[$this->jsonKey] ?? null) ? $fresh[$this->jsonKey] : [];
                $index = collect($list)->search(fn($item) => ($item['createdAt'] ?? '') === $createdAt);
                if ($index === false) {
                    throw new \RuntimeException('Entri tidak ditemukan.');
                }

                $jenisEntri = ($list[$index]['jenis'] ?? '') ?: '-';
                $list[$index]['finalized'] = false;
                $list[$index]['ttd'] = '';
                $list[$index]['ttdCode'] = '';
                $list[$index]['ttdDate'] = '';
                $fresh[$this->jsonKey] = array_values($list);

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $pembukaKunci = auth()->user()->myuser_name ?? '-';
                $this->appendAdminLogUGD((int) $this->rjNo, 'Buka kunci Catatan Terapi & Perencanaan Neonatal — ' . $jenisEntri . ' (' . $createdAt . ') oleh ' . $pembukaKunci . ' — TTD petugas dicabut', 'MR');
            });

            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }
            $this->incrementVersion('modal-catatan-terapi-neonatal-ugd');
            $this->dispatch('toast', type: 'success', message: 'Kunci dibuka — TTD petugas dicabut, entri kembali Draft.');
        } catch (\RuntimeException $exception) {
            $this->dispatch('toast', type: 'error', message: $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuka kunci: ' . $exception->getMessage());
        }
    }

    /* ===============================
     | EDIT / LIHAT / BATAL entri
     =============================== */
    // Muat 1 entri ke formulir (dipakai edit draft & lihat entri terkunci). TANPA TTD gambar.
    private function hydrateFormFromEntry(array $entry, string $key): void
    {
        foreach ($this->newForm as $k => $v) {
            $this->newForm[$k] = $entry[$k] ?? (is_array($v) ? [] : '');
        }
        $this->editingKey = $key;
        $this->resetValidation();
        $this->incrementVersion('modal-catatan-terapi-neonatal-ugd');
    }

    public function editEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only.');
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }
        if ($this->entryIsFinal($entry)) {
            $this->dispatch('toast', type: 'warning', message: 'Entri sudah terkunci, tidak dapat diedit.');
            return;
        }

        $this->viewOnly = false;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Draft dimuat untuk dilanjutkan.');
        $this->bukaFormulir();
    }

    // Lihat entri terkunci: muat ke formulir dalam mode read-only.
    public function viewEntry(string $key): void
    {
        if (!$this->bacaUlangDokumen()) {
            return;
        }
        $entry = collect($this->entriList)->firstWhere('createdAt', $key);
        if (!$entry) {
            $this->dispatch('toast', type: 'error', message: 'Entri tidak ditemukan.');
            return;
        }

        $this->viewOnly = true;
        $this->hydrateFormFromEntry($entry, $key);
        $this->dispatch('toast', type: 'info', message: 'Menampilkan entri terkunci (hanya lihat).');
        $this->bukaFormulir();
    }

    public function cancelEdit(): void
    {
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
        $this->resetValidation();
        $this->incrementVersion('modal-catatan-terapi-neonatal-ugd');
    }

    private function resetNewForm(): void
    {
        foreach ($this->newForm as $k => $v) {
            $this->newForm[$k] = is_array($v) ? [] : '';
        }
    }

    protected function resetForm(): void
    {
        $this->resetVersion();
        $this->isFormLocked = false;
        $this->entriList = [];
        $this->resetNewForm();
        $this->editingKey = null;
        $this->viewOnly = false;
    }

    /* ===============================
     | HAPUS entri (final atau draft)
     =============================== */
    public function hapus(string $createdAt): void
    {
        if (!auth()->user()?->can('ugd.dokumen.hapus')) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berwenang menghapus entri.');
            return;
        }
        if ($this->isFormLocked) {
            $this->dispatch('toast', type: 'error', message: 'Form read-only, tidak dapat menghapus.');
            return;
        }

        try {
            DB::transaction(function () use ($createdAt) {
                $this->lockUGDRow($this->rjNo);

                $fresh = $this->findDataUGD($this->rjNo) ?: [];
                $fresh[$this->jsonKey] = collect($fresh[$this->jsonKey] ?? [])
                    ->reject(fn($entri) => ($entri['createdAt'] ?? null) === $createdAt)
                    ->values()
                    ->all();

                $this->updateJsonUGD((int) $this->rjNo, $fresh);
                $this->muatDariDokumen($fresh);

                $this->appendAdminLogUGD((int) $this->rjNo, 'Hapus Catatan Terapi Neonatal — ' . $createdAt, 'MR');
            });
            $this->dispatch('refresh-modul-dokumen-ugd-data', rjNo: $this->rjNo);

            // Jika entri yang dihapus sedang di form, kosongkan form.
            if ($this->editingKey === $createdAt) {
                $this->cancelEdit();
            }

            $this->incrementVersion('modal-catatan-terapi-neonatal-ugd');
            $this->dispatch('toast', type: 'success', message: 'Entri dihapus.');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghapus: ' . $e->getMessage());
        }
    }

    /* ===============================
     | CETAK (semua catatan → 1 lembar, dipisah per jenis)
     =============================== */
    public function cetakSemua()
    {
        if (empty($this->entriList)) {
            $this->dispatch('toast', type: 'error', message: 'Belum ada catatan untuk dicetak.');
            return;
        }

        try {
            $identitasRs = DB::table('rsmst_identitases')
                ->select('int_name', 'int_phone1', 'int_phone2', 'int_fax', 'int_address', 'int_city')->first();
            $pasienData = $this->findDataMasterPasien($this->regNo ?? '');
            $pasien = $pasienData['pasien'] ?? [];

            if (!empty($pasien['tglLahir'])) {
                try {
                    $pasien['thn'] = Carbon::createFromFormat('d/m/Y', $pasien['tglLahir'])
                        ->diff(Carbon::now(config('app.timezone')))->format('%y Thn, %m Bln %d Hr');
                } catch (\Throwable) {
                    $pasien['thn'] = '-';
                }
            }

            $entri = collect($this->entriList);
            $terapiDokter = $entri->filter(fn($entri) => ($entri['jenis'] ?? '') === 'Terapi Dokter')->values()->all();
            $perencanaan = $entri->filter(fn($entri) => ($entri['jenis'] ?? '') === 'Perencanaan Keperawatan')->values()->all();

            // TTD (myuser_code -> myuser_ttd_image) untuk stempel di cetakan
            $ttdPath = null;
            $ttdCode = collect($this->entriList)->pluck('ttdCode')->filter()->last() ?? null;
            if ($ttdCode) {
                $ttdImg = DB::table('users')->where('myuser_code', $ttdCode)->value('myuser_ttd_image');
                if (!empty($ttdImg) && file_exists(TtdUser::pathBerkas($ttdImg))) {
                    $ttdPath = TtdUser::pathBerkas($ttdImg);
                }
            }

            $data = array_merge($pasien, [
                'ttdPath'      => $ttdPath,
                'dataRi'        => $this->findDataUGD($this->rjNo) ?: [],
                'terapiDokter'  => $terapiDokter,
                'perencanaan'   => $perencanaan,
                'identitasRs'   => $identitasRs,
                'tglCetak'      => Carbon::now(config('app.timezone'))->translatedFormat('d F Y'),
            ]);

            set_time_limit(300);
            $pdf = Pdf::loadView('pages.components.modul-dokumen.ri.catatan-terapi-neonatal-ri.cetak-catatan-terapi-neonatal-ri-print', ['data' => $data])->setPaper('A4');

            return response()->streamDownload(fn() => print $pdf->output(), 'catatan-terapi-neonatal-ugd-' . ($pasien['regNo'] ?? $this->rjNo) . '.pdf');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal cetak: ' . $e->getMessage());
        }
    }
};
?>

<div>
    {{-- ══ SUMMARY CARD (inline di tab) ══ --}}
    @php $ctnCount = count($entriList ?? []); @endphp
    <x-modul-dokumen.kartu judul="Catatan Terapi & Perencanaan Keperawatan Neonatal"
        :jumlah="$ctnCount"
        satuan="entri"
        tombol="Isi Formulir Baru" :nonaktif="$disabled || !$rjNo || $isFormLocked">
        <x-slot:deskripsi>Catatan terapi dokter (penatalaksanaan &amp; ICD 9 CM) dan perencanaan &amp; tindakan keperawatan untuk pasien neonatal (RM 08.c). Diisi Dokter dan Perawat/Bidan. Tiap entri = 1 baris catatan.</x-slot:deskripsi>
        <x-slot:tombolLain>
            @if ($ctnCount > 0)
                <x-cetak-button wire:click="cetakSemua" label="Cetak Catatan" />
            @endif
        </x-slot:tombolLain>

        <x-modul-dokumen.tabel-daftar kartu :kolom="['', 'Tgl / Jam', 'Jenis', 'Petugas (TTD)', 'Status' => 'text-center', 'Aksi' => 'text-center']">
            <x-slot:atas><x-cetak-button wire:click="cetakSemua" label="Cetak Catatan" /></x-slot:atas>
                        @forelse (collect($entriList)->sortByDesc(fn($entri) => strtotime(strtr(($entri['tanggal'] ?? '') ?: ($entri['createdAt'] ?? ''), '/', '-')))->sortBy(fn($entri) => $this->entryIsFinal($entri))->values()->all() as $entry)
                            @php
                                $isFinal = $this->entryIsFinal($entry);
                                $rowKey = $entry['createdAt'] ?? '';
                            @endphp
                            {{-- Semua baris mulai TERTUTUP: daftar dipakai untuk MEMILIH entri, bukan
                                 membacanya. Baris teratas yang terbuka sendiri bikin grid langsung panjang. --}}
                            <tbody wire:key="catatan-terapi-neonatal-ugd-entri-{{ $rowKey ?: $loop->index }}" x-data="{ open: false }" class="border-b border-hairline dark:border-gray-700">
                                <tr @click="open = !open"
                                    class="cursor-pointer hover:bg-surface-soft dark:hover:bg-gray-800 {{ $editingKey && $editingKey === $rowKey ? 'bg-brand-lime/10 dark:bg-brand-lime/5' : '' }}">
                                    <td class="px-2 py-3 text-center align-middle">
                                        <svg class="w-4 h-4 mx-auto transition-transform text-muted" :class="{ 'rotate-90': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                                        </svg>
                                    </td>
                                    <td class="px-4 py-3 font-semibold align-middle text-ink dark:text-gray-100">
                                        {{ ($entry['tglJam'] ?? '') ?: ($rowKey ?: '-') }}
                                    </td>
                                    <td class="px-4 py-3 align-middle">
                                        <x-badge :variant="($entry['jenis'] ?? '') === 'Terapi Dokter' ? 'info' : 'success'">{{ ($entry['jenis'] ?? '') ?: '-' }}</x-badge>
                                    </td>
                                    <td class="px-4 py-3 align-middle text-muted dark:text-gray-300">
                                        <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle">
                                        <x-modul-dokumen.status-entri :final="$isFinal" />
                                    </td>
                                    <td class="px-4 py-3 text-center align-middle whitespace-nowrap" @click.stop>
                                        <x-modul-dokumen.aksi-entri jalur="ugd" kunci="{{ $rowKey }}" :final="$isFinal" :terkunci="$isFormLocked"
                                            cetak=""
                                            judulLihat="Lihat detail (read-only)"
                                            judulBukaKunci="Buka Kunci Catatan Terapi & Perencanaan Neonatal"
                                            pesanBukaKunci="TTD petugas akan dicabut & entri kembali menjadi Draft — proses TTD diulang dari awal. Lanjutkan?"
                                            konfirmasiHapus="Yakin hapus catatan ini?" />
                                    </td>
                                </tr>

                                {{-- DETAIL (expand) --}}
                                <tr x-show="open" x-cloak>
                                    <td colspan="6" class="px-4 py-4 bg-surface-soft/60 dark:bg-gray-950/30">
                                        <dl class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-2">
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Tgl / Jam</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['tglJam'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Jenis Catatan</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ ($entry['jenis'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">ICD 9 CM</dt>
                                                <dd class="mt-0.5 text-ink dark:text-gray-200">{{ $entry['icd9'] ?: '-' }}</dd>
                                            </div>
                                            <div class="md:col-span-2">
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Keterangan</dt>
                                                <dd class="mt-0.5 whitespace-pre-line text-ink dark:text-gray-200">{{ ($entry['keterangan'] ?? '') ?: '-' }}</dd>
                                            </div>
                                            <div>
                                                <dt class="text-xs font-semibold tracking-wide uppercase text-muted-soft">Petugas (TTD)</dt>
                                                <dd class="mt-0.5">
                                                    <x-modul-dokumen.status-ttd :nama="$entry['ttd'] ?? ''" :waktu="$entry['ttdDate'] ?? '-'" gaya="biasa" />
                                                </dd>
                                            </div>
                                        </dl>
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <x-modul-dokumen.baris-kosong :kolom="6" />
                        @endforelse
        </x-modul-dokumen.tabel-daftar>

    </x-modul-dokumen.kartu>

    {{-- ══ MODAL FORM ══ --}}
    <x-modal name="catatan-terapi-neonatal-ugd" size="full" height="full">
        @if ($modalTerbuka)
        <x-tabbed-dirty-modal-content name="catatan-terapi-neonatal-ugd" wireKey="catatan-terapi-neonatal-ugd-isi" wrapperClass="flex flex-col min-h-full"
            :tabs="[['key' => 'formulir', 'label' => 'Catatan Terapi & Perencanaan Keperawatan Neonatal', 'saveEvent' => 'simpan-catatan-terapi-neonatal-ugd']]">
        {{-- Tersimpan / dikosongkan di server → penanda "belum disimpan" dicabut. Saat modal tampil, kursor ke isian pertama. --}}
        <div class="hidden" x-on:catatan-terapi-neonatal-ugd-bersih.window="markClean('formulir')"
            x-effect="if (show) setTimeout(() => [...$el.parentElement.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([disabled]):not([readonly]), select:not([disabled]), textarea:not([disabled])')].find(isian => isian.offsetParent && !isian.closest('fieldset[disabled]'))?.focus(), 150)"></div>
        <div class="flex flex-col flex-1"
             wire:key="{{ $this->renderKey('modal-catatan-terapi-neonatal-ugd', [$rjNo ?? 'new']) }}"
            x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
            <x-modul-dokumen.header tutupAlpine="tryClose()" judul="Catatan Terapi & Perencanaan Keperawatan Neonatal"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                :jumlah="count($entriList)" :readOnly="$isFormLocked">
                RM 08.c — neonatal (VK). Tiap entri = 1 baris catatan. Diisi Dokter &amp; Perawat/Bidan.
            </x-modul-dokumen.header>

            {{-- DISPLAY PASIEN — paling atas, mengikuti pola EMR --}}
            <div class="px-4 pt-2">
                <livewire:pages::transaksi.ugd.display-pasien-ugd.display-pasien-ugd :rjNo="$rjNo"
                    wire:key="catatan-neonatal-display-pasien-{{ $rjNo }}" />
            </div>

            {{-- BODY --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20">
                <div class="max-w-full mx-auto space-y-4">

                    @php $formReadOnly = $isFormLocked || $viewOnly; @endphp

                    @if ($isFormLocked)
                        <div class="flex items-center gap-2 px-4 py-2.5 text-sm font-medium border rounded-lg text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:border-amber-800 dark:text-amber-300">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Mode tampilan saja (read-only) — pasien sudah pulang / form terkunci.
                        </div>
                    @endif

                    @if ($viewOnly)
                        <x-modul-dokumen.banner jenis="lihat" />
                    @elseif ($editingKey && !$isFormLocked)
                        <x-modul-dokumen.banner jenis="lanjut" />
                    @endif

                    {{-- ── FORM ENTRI (1 catatan) ── --}}
                    <fieldset @disabled($formReadOnly) class="space-y-4">

                        <x-border-form title="Catatan">
                            <div class="space-y-4">
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    <div>
                                        <x-input-label value="Jenis Catatan" />
                                        <x-select-input wire:model.live="newForm.jenis" class="w-full mt-1">
                                            <option value="">—</option>
                                            @foreach ($jenisOptions as $opt)<option value="{{ $opt }}">{{ $opt }}</option>@endforeach
                                        </x-select-input>
                                    </div>
                                    <div>
                                        <x-input-label value="Tanggal / Jam" />
                                        <div class="flex gap-1 mt-1">
                                            <x-text-input wire:model="newForm.tglJam" class="w-full" placeholder="dd/mm/yyyy HH:mm:ss" />
                                            @if (!$formReadOnly)
                                                <x-now-button wire:click="setNow" />
                                            @endif
                                        </div>
                                    </div>
                                    <div>
                                        <x-input-label value="ICD 9 CM (khusus Terapi Dokter)" />
                                        <x-text-input wire:model="newForm.icd9" class="w-full mt-1" placeholder="Kode / prosedur"
                                            :disabled="$formReadOnly || ($newForm['jenis'] ?? '') !== 'Terapi Dokter'" />
                                    </div>
                                </div>
                                <div>
                                    <x-input-label value="Keterangan" />
                                    <x-textarea wire:model="newForm.keterangan" rows="3" class="w-full mt-1"
                                        placeholder="Penatalaksanaan / terapi (Terapi Dokter) atau perencanaan &amp; tindakan keperawatan (Perencanaan Keperawatan)" />
                                </div>
                            </div>
                        </x-border-form>

                        {{-- ══ TTD PETUGAS & KUNCI ══ --}}
                        <x-signature.ttd-petugas :ttd="$newForm['ttd']" :code="$newForm['ttdCode'] ?? ''"
                            :date="$newForm['ttdDate'] ?? ''" :locked="$formReadOnly" sign="ttdSaya" clear="hapusTtd"
                            title="Tanda Tangan Petugas"
                            nameLabel="Petugas (Dokter / Perawat / Bidan)" dateLabel="Waktu TTD"
                            signLabel="TTD Petugas & Kunci" clearLabel="Batal TTD" />
                        @if (!$formReadOnly)
                            <p class="-mt-2 text-xs text-center text-muted">Menandatangani = mengunci catatan ini.</p>
                        @endif
                    </fieldset>

                </div>
            </div>

            {{-- FOOTER --}}
            <x-modul-dokumen.footer :lihat="$viewOnly || $isFormLocked" :mengedit="$editingKey">
                Simpan draft dulu, lalu <strong>kunci</strong> lewat tombol <strong>TTD Petugas &amp; Kunci</strong>.
            </x-modul-dokumen.footer>

        </div>
        </x-tabbed-dirty-modal-content>
        @endif
    </x-modal>
</div>
