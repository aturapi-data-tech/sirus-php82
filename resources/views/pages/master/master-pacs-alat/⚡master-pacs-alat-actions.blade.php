<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use App\Support\Pacs\AlatPacs;
use App\Support\Pacs\BerkasAlat;
use App\Support\Pacs\WorklistAlat;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

/*
 * Formulir Master Alat PACS. Alat penerima Pemeriksaan Alat punya detail pemeriksaan (RSMST_PACS_ALAT_PEMERIKSAANS): tabel di kartu,
 * isian lewat x-modal sendiri (pola modul dokumen). LOINC di-mapping seperti Master Radiologi dan dibaca saat kirim.
 */
new class extends Component {
    use WithRenderVersioningTrait;

    #[Locked]
    public string $formMode = 'create'; // create|edit
    public array $renderVersions = [];
    protected array $renderAreas = ['modal'];

    #[Locked]
    public ?int $alatId = null;
    public string $alatName = '';
    public string $caraKirim = 'DICOM';
    public string $folderFtp = '';
    public string $aeTitle = '';
    public string $ipAlat = '';
    public string $portAlat = '104';
    public string $modalitas = 'DX';
    public string $lokasi = 'RAD';
    public string $poliId = '';
    public string $activeStatus = '1';

    // Detail pemeriksaan (modal kedua). pemeriksaanId null = entri baru.
    public bool $modalPemeriksaanTerbuka = false;
    public int $versiPemeriksaan = 0;
    #[Locked]
    public ?int $pemeriksaanId = null;
    public string $pemeriksaanName = '';
    public string $templateBacaan = '';
    #[Locked]
    public string $loincCode = '';
    #[Locked]
    public string $loincDisplay = '';
    public string $statusPemeriksaan = '1';

    public function mount(): void
    {
        $this->registerAreas(['modal']);
    }

    #[On('master.pacs-alat.openCreate')]
    #[Authorize('master.pacs-alat.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pacs-alat-actions');
    }

    #[On('master.pacs-alat.openEdit')]
    #[Authorize('master.pacs-alat.ubah')]
    public function openEdit(int $alatId): void
    {
        $row = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Data alat tidak ditemukan.');
            return;
        }
        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->alatId = (int) $row->alat_id;
        $this->alatName = (string) $row->alat_name;
        $this->caraKirim = AlatPacs::kirimFtp($row) ? 'FTP' : 'DICOM';
        $this->folderFtp = (string) $row->folder_ftp;
        $this->aeTitle = (string) $row->ae_title;
        $this->ipAlat = (string) $row->ip_alat;
        $this->portAlat = (string) ($row->port_alat ?? '104');
        $this->modalitas = (string) $row->modalitas;
        // Nilai lama POLI (versi pertama) = Pemeriksaan Alat.
        $this->lokasi = AlatPacs::terimaPemeriksaanAlat($row) ? 'ALAT' : 'RAD';
        $this->poliId = (string) ($row->poli_id ?? '');
        $this->activeStatus = (string) $row->active_status;
        $this->resetValidation();
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pacs-alat-actions');
    }

    /** Pembungkus kedua modal sama-sama memanggil closeModal(); yang ditutup adalah modal teratas. */
    public function closeModal(): void
    {
        if ($this->modalPemeriksaanTerbuka) {
            $this->tutupModalPemeriksaan();
            return;
        }
        $this->resetValidation();
        $this->dispatch('close-modal', name: 'master-pacs-alat-actions');
    }

    protected function resetFormFields(): void
    {
        $this->reset(['alatId', 'alatName', 'caraKirim', 'folderFtp', 'aeTitle', 'ipAlat', 'portAlat', 'modalitas', 'lokasi', 'poliId', 'activeStatus']);
        $this->modalPemeriksaanTerbuka = false;
        $this->kosongkanPemeriksaan();
        $this->resetVersion();
    }

    /** FTP hanya untuk Pemeriksaan Alat: PDF dicocokkan lewat nomor A... di nama berkasnya. */
    public function updatedCaraKirim(): void
    {
        if ($this->caraKirim === 'FTP') {
            $this->lokasi = 'ALAT';
        }
        $this->resetValidation(['folderFtp', 'aeTitle', 'ipAlat', 'portAlat', 'lokasi']);
    }

    /** Pilihan poli untuk lokasi Poli. */
    public function poliList(): array
    {
        return DB::table('rsmst_polis')->orderBy('poli_desc')->pluck('poli_desc', 'poli_id')->all();
    }

    protected function rules(): array
    {
        $aeTitleUnik = Rule::unique('rsmst_pacs_alats', 'ae_title');

        $kirimFtp = $this->caraKirim === 'FTP';

        $folderFtpUnik = Rule::unique('rsmst_pacs_alats', 'folder_ftp');

        // Alat FTP cukup nama foldernya; alamat DICOM hanya diminta untuk alat DICOM.
        $aturanCaraKirim = $kirimFtp ? [
            'folderFtp' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_\-]+$/', Rule::notIn([BerkasAlat::FOLDER_ARSIP]),
                $this->formMode === 'edit' ? $folderFtpUnik->ignore($this->alatId, 'alat_id') : $folderFtpUnik],
        ] : [
            // AE Title DICOM: maksimal 16 karakter, tanpa garis miring terbalik / karakter kendali.
            'aeTitle' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9_.\- ]+$/', $this->formMode === 'edit' ? $aeTitleUnik->ignore($this->alatId, 'alat_id') : $aeTitleUnik],
            'ipAlat' => ['required', 'ip'],
            'portAlat' => ['required', 'integer', 'between:1,65535'],
        ];

        return $aturanCaraKirim + [
            'alatName' => ['required', 'string', 'max:100'],
            'caraKirim' => ['required', Rule::in(array_keys(AlatPacs::CARA_KIRIM))],
            'modalitas' => ['required', Rule::in(array_keys(AlatPacs::MODALITAS))],
            'lokasi' => ['required', Rule::in($kirimFtp ? ['ALAT'] : array_keys(AlatPacs::LOKASI))],
            // Hanya untuk Pemeriksaan Alat; kosong = pasien RJ semua poli.
            'poliId' => ['nullable', Rule::exists('rsmst_polis', 'poli_id')],
            'activeStatus' => ['required', Rule::in(['0', '1'])],
        ];
    }

    protected function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
            'aeTitle.regex' => ':attribute hanya huruf, angka, spasi, titik, garis bawah, dan tanda minus.',
            'aeTitle.unique' => ':attribute sudah dipakai alat lain.',
            'ipAlat.ip' => ':attribute tidak valid, contoh 172.8.8.51.',
            'portAlat.integer' => ':attribute harus angka.',
            'portAlat.between' => ':attribute antara 1 dan 65535.',
            'folderFtp.regex' => ':attribute hanya huruf, angka, garis bawah, dan tanda minus, tanpa garis miring.',
            'folderFtp.unique' => ':attribute sudah dipakai alat lain.',
            'folderFtp.not_in' => ':attribute itu dipakai SIRUS untuk arsip.',
            'lokasi.in' => ':attribute untuk FTP hanya Pemeriksaan Alat.',
            'poliId.exists' => ':attribute tidak ditemukan.',
            'in' => ':attribute tidak valid.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'alatName' => 'Nama Alat',
            'caraKirim' => 'Cara Kirim',
            'folderFtp' => 'Folder FTP',
            'aeTitle' => 'AE Title',
            'ipAlat' => 'IP Alat',
            'portAlat' => 'Port',
            'modalitas' => 'Modalitas',
            'lokasi' => 'Menerima Order',
            'poliId' => 'Poli RJ',
            'pemeriksaanName' => 'Nama Pemeriksaan',
            'templateBacaan' => 'Template Bacaan',
            'statusPemeriksaan' => 'Status',
            'activeStatus' => 'Status Aktif',
        ];
    }

    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.pacs-alat.tambah' : 'master.pacs-alat.ubah');
        $this->folderFtp = trim($this->folderFtp);
        $this->aeTitle = trim($this->aeTitle);
        $this->ipAlat = trim($this->ipAlat);
        $data = $this->validate();

        $kirimFtp = $data['caraKirim'] === 'FTP';

        $payload = [
            'alat_name' => trim($data['alatName']),
            'cara_kirim' => $data['caraKirim'],
            'folder_ftp' => $kirimFtp ? $data['folderFtp'] : null,
            'ae_title' => $kirimFtp ? null : $data['aeTitle'],
            'ip_alat' => $kirimFtp ? null : $data['ipAlat'],
            'port_alat' => $kirimFtp ? null : (int) $data['portAlat'],
            'modalitas' => $data['modalitas'],
            'lokasi' => $data['lokasi'],
            'poli_id' => $data['lokasi'] === 'ALAT' && filled($data['poliId']) ? $data['poliId'] : null,
            'active_status' => $data['activeStatus'],
        ];

        // Alamat alat yang sudah terdaftar berubah → dicabut dulu, petugas mendaftarkan ulang sesudah dicek.
        $lama = $this->formMode === 'edit' ? DB::table('rsmst_pacs_alats')->where('alat_id', $this->alatId)->first() : null;
        $perluCabut = $lama && (string) $lama->terdaftar_orthanc === '1' && ($data['activeStatus'] !== '1' || $kirimFtp
            || trim((string) $lama->ae_title) !== $data['aeTitle'] || trim((string) $lama->ip_alat) !== $data['ipAlat'] || (int) $lama->port_alat !== (int) $data['portAlat']);

        try {
            if ($this->formMode === 'create') {
                $alatIdBaru = (int) DB::table('rsmst_pacs_alats')->max('alat_id') + 1;
                DB::table('rsmst_pacs_alats')->insert(['alat_id' => $alatIdBaru, 'terdaftar_orthanc' => '0', ...$payload]);
            } else {
                DB::table('rsmst_pacs_alats')->where('alat_id', $this->alatId)->update($payload);
            }
        } catch (QueryException $e) {
            report($e);
            $this->dispatch('toast', type: 'error', message: 'Alat gagal disimpan: ' . (str_contains($e->getMessage(), 'ORA-00001') ? 'AE Title, folder FTP, atau nomor alat sudah dipakai, coba simpan lagi.' : 'kesalahan database.'));
            return;
        }

        // Alat baru yang butuh pemeriksaan: formulir tetap terbuka supaya pemeriksaannya langsung diisi.
        if ($this->formMode === 'create' && $data['lokasi'] === 'ALAT' && Gate::allows('master.pacs-alat.ubah')) {
            $this->selesai('Alat disimpan. Tambahkan pemeriksaannya di bawah, lalu ' . ($kirimFtp ? 'tekan Tes di daftar alat.' : 'Daftarkan di daftar alat.'));
            $this->openEdit($alatIdBaru);
            return;
        }

        $this->closeModal();
        if ($perluCabut) {
            $this->cabutDanLapor($this->alatId, $kirimFtp
                ? 'Alat disimpan sebagai FTP dan dicabut dari Orthanc. Tekan Tes untuk memastikan foldernya terbaca.'
                : 'Alat disimpan dan dicabut dari Orthanc karena alamat/statusnya berubah. Tekan Daftarkan setelah dicek.');
            return;
        }
        $this->selesai(match (true) {
            $kirimFtp => 'Alat disimpan. Tekan Tes untuk memastikan foldernya terbaca.',
            $this->formMode === 'create' => 'Alat disimpan, belum terdaftar di Orthanc. Tekan Daftarkan untuk memasangnya.',
            $lama && (string) $lama->terdaftar_orthanc === '1' => 'Alat disimpan, tetap terdaftar di Orthanc.',
            default => 'Alat disimpan, belum terdaftar di Orthanc.',
        });
    }

    #[On('master.pacs-alat.toggleActive')]
    #[Authorize('master.pacs-alat.ubah')]
    public function toggleActive(int $alatId): void
    {
        $alat = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->first();
        if (!$alat) {
            $this->dispatch('toast', type: 'error', message: 'Data alat tidak ditemukan.');
            return;
        }
        $statusBaru = (string) $alat->active_status === '1' ? '0' : '1';
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->update(['active_status' => $statusBaru]);
        if (AlatPacs::kirimFtp($alat)) {
            $this->selesai($statusBaru === '1' ? 'Alat diaktifkan.' : 'Alat dinonaktifkan. PDF di foldernya tidak diambil.');
            return;
        }
        $statusBaru === '1'
            ? $this->selesai('Alat diaktifkan. Tekan Daftarkan untuk memasangnya di Orthanc.')
            : $this->cabutDanLapor($alatId, 'Alat dinonaktifkan dan dicabut dari Orthanc.');
    }

    #[On('master.pacs-alat.requestDelete')]
    #[Authorize('master.pacs-alat.hapus')]
    public function deleteFromGrid(int $alatId): void
    {
        if (!DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->exists()) {
            $this->dispatch('toast', type: 'error', message: 'Data alat tidak ditemukan.');
            return;
        }
        $tercabut = app(WorklistAlat::class)->cabutAlat($alatId);
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->delete();
        $this->selesai($tercabut ? 'Alat dihapus dan dicabut dari Orthanc.' : 'Alat dihapus. Orthanc tidak bisa dihubungi; sisa pendaftarannya dicabut saat Pasang Ulang di Orthanc.', $tercabut ? 'success' : 'warning');
    }

    private function cabutDanLapor(int $alatId, string $pesan): void
    {
        $tercabut = app(WorklistAlat::class)->cabutAlat($alatId);
        $this->selesai($tercabut ? $pesan : 'Tersimpan, tetapi Orthanc tidak bisa dihubungi; alat dicabut saat Pasang Ulang di Orthanc.', $tercabut ? 'success' : 'warning');
    }

    /** Daftar di halaman disegarkan; worklist yang menyala ikut disamakan supaya order alat yang berubah langsung benar. */
    private function selesai(string $pesan, string $jenis = 'success'): void
    {
        $this->dispatch('master.pacs-alat.saved');
        if (WorklistAlat::aktif()) {
            try {
                app(WorklistAlat::class)->sinkron();
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->dispatch('toast', type: $jenis, message: $pesan);
    }

    /* ======================= PEMERIKSAAN (detail alat) ======================= */

    #[Computed]
    public function pemeriksaanList()
    {
        return $this->alatId && AlatPacs::pemeriksaanSiap()
            ? DB::table('rsmst_pacs_alat_pemeriksaans')->where('alat_id', $this->alatId)->orderBy('pemeriksaan_name')
                ->get(['pemeriksaan_id', 'pemeriksaan_name', 'loinc_code', 'loinc_display', 'active_status'])
            : collect();
    }

    private function kosongkanPemeriksaan(): void
    {
        $this->reset(['pemeriksaanId', 'pemeriksaanName', 'templateBacaan', 'loincCode', 'loincDisplay', 'statusPemeriksaan']);
        $this->resetValidation(['pemeriksaanName', 'templateBacaan', 'statusPemeriksaan']);
    }

    private function bukaModalPemeriksaan(): void
    {
        $this->versiPemeriksaan++;
        $this->modalPemeriksaanTerbuka = true;
        $this->dispatch('open-modal', name: 'master-pacs-alat-pemeriksaan');
    }

    private function tutupModalPemeriksaan(): void
    {
        $this->modalPemeriksaanTerbuka = false;
        $this->kosongkanPemeriksaan();
        $this->dispatch('pacs-alat-pemeriksaan-bersih');
        $this->dispatch('close-modal', name: 'master-pacs-alat-pemeriksaan');
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function addPemeriksaan(): void
    {
        if (!$this->alatId) {
            return;
        }
        if (!AlatPacs::pemeriksaanSiap()) {
            $this->dispatch('toast', type: 'error', message: 'Tabel pemeriksaan alat belum dipasang (docs/ddl-pacs-alat-pemeriksaan.sql).');
            return;
        }
        $this->kosongkanPemeriksaan();
        $this->bukaModalPemeriksaan();
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function editPemeriksaan(int $pemeriksaanId): void
    {
        $row = DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $pemeriksaanId)->where('alat_id', $this->alatId)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: 'Pemeriksaan tidak ditemukan.');
            return;
        }
        $this->kosongkanPemeriksaan();
        $this->pemeriksaanId = (int) $row->pemeriksaan_id;
        $this->pemeriksaanName = (string) $row->pemeriksaan_name;
        $this->templateBacaan = (string) $row->template_bacaan;
        $this->loincCode = (string) $row->loinc_code;
        $this->loincDisplay = (string) $row->loinc_display;
        $this->statusPemeriksaan = (string) $row->active_status;
        $this->bukaModalPemeriksaan();
    }

    #[On('simpan-pacs-alat-pemeriksaan')]
    #[Authorize('master.pacs-alat.ubah')]
    public function savePemeriksaan(): void
    {
        if (!$this->alatId || !$this->modalPemeriksaanTerbuka) {
            return;
        }
        $this->pemeriksaanName = trim($this->pemeriksaanName);
        $data = $this->validate([
            'pemeriksaanName' => ['required', 'string', 'max:100'],
            'templateBacaan' => ['nullable', 'string', 'max:4000'],
            'statusPemeriksaan' => ['required', Rule::in(['0', '1'])],
        ]);
        $sudahAda = DB::table('rsmst_pacs_alat_pemeriksaans')->where('alat_id', $this->alatId)
            ->whereRaw('UPPER(pemeriksaan_name) = ?', [mb_strtoupper($data['pemeriksaanName'])])
            ->when($this->pemeriksaanId, fn($query) => $query->where('pemeriksaan_id', '<>', $this->pemeriksaanId))->exists();
        if ($sudahAda) {
            $this->addError('pemeriksaanName', 'Nama Pemeriksaan sudah ada di alat ini.');
            return;
        }

        $payload = [
            'pemeriksaan_name' => $data['pemeriksaanName'],
            'template_bacaan' => $data['templateBacaan'] ?: null,
            'loinc_code' => $this->loincCode ?: null,
            'loinc_display' => $this->loincCode !== '' ? $this->loincDisplay : null,
            'active_status' => $data['statusPemeriksaan'],
        ];
        try {
            if ($this->pemeriksaanId) {
                DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $this->pemeriksaanId)->where('alat_id', $this->alatId)->update($payload);
            } else {
                DB::table('rsmst_pacs_alat_pemeriksaans')->insert([
                    'pemeriksaan_id' => (int) DB::table('rsmst_pacs_alat_pemeriksaans')->max('pemeriksaan_id') + 1, 'alat_id' => $this->alatId, ...$payload]);
            }
        } catch (QueryException $exception) {
            report($exception);
            $this->dispatch('toast', type: 'error', message: 'Pemeriksaan gagal disimpan. Coba simpan lagi.');
            return;
        }
        $this->tutupModalPemeriksaan();
        $this->pemeriksaanBerubah("Pemeriksaan {$data['pemeriksaanName']} disimpan.");
    }

    #[Authorize('master.pacs-alat.ubah')]
    public function removePemeriksaan(int $pemeriksaanId): void
    {
        DB::table('rsmst_pacs_alat_pemeriksaans')->where('pemeriksaan_id', $pemeriksaanId)->where('alat_id', $this->alatId)->delete();
        $this->pemeriksaanBerubah('Pemeriksaan dihapus. Nomor A... yang sudah dibuat tetap ada.');
    }

    /** Event tersendiri: master.pacs-alat.saved akan menghapus penanda isian alat yang belum disimpan. */
    private function pemeriksaanBerubah(string $pesan): void
    {
        unset($this->pemeriksaanList);
        $this->dispatch('master.pacs-alat.pemeriksaanSaved');
        $this->dispatch('toast', type: 'success', message: $pesan);
    }

    #[On('lov.selected.loincPacsAlat')]
    public function onLoincPacsAlatSelected(string $target, ?array $payload): void
    {
        $this->loincCode = (string) ($payload['loinc_code'] ?? '');
        $this->loincDisplay = mb_substr((string) ($payload['display'] ?? ''), 0, 200);
    }

    #[On('lov.cleared.loincPacsAlat')]
    public function onLoincPacsAlatCleared(string $target): void
    {
        $this->reset(['loincCode', 'loincDisplay']);
    }

    /** Cek ke daftar resmi SATUSEHAT (rsmst_loinc_codes); LOV juga mencari ke tx.fhir.org yang katalognya lebih luas. */
    public function cekLoincKeSatuSehat(): void
    {
        $row = DB::table('rsmst_loinc_codes')->where('loinc_code', $this->loincCode)->first();
        if (!$row) {
            $this->dispatch('toast', type: 'error', message: "Kode {$this->loincCode} tidak ada di daftar resmi SATUSEHAT — kemungkinan besar ditolak saat kirim.");
            return;
        }
        $nama = trim((string) $row->display_id) ?: trim((string) $row->display);
        $this->dispatch('toast', type: 'success', message: "Kode {$this->loincCode} terdaftar di SATUSEHAT: {$nama}");
    }
};
?>

<div>
    <x-modal name="master-pacs-alat-actions" size="full" height="full" focusable>
        <x-dirty-modal-content name="master-pacs-alat-actions" event="master.pacs-alat.saved" label="Alat PACS"
            wrapperClass="flex flex-col min-h-full"
            :wireKey="$this->renderKey('modal', [$formMode, $formMode === 'edit' ? $alatId : 'new'])">

            <x-modul-dokumen.header :judul="$formMode === 'edit' ? 'Ubah Alat PACS' : 'Tambah Alat PACS'"
                ikon="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"
                tutupAlpine="tryClose()">
                {{ $caraKirim === 'FTP' ? 'Alat tanpa DICOM: alat menaruh PDF di folder FTP, SIRUS mengambilnya dan menyimpannya ke PACS.'
                    : 'Data dari vendor alat. Simpan belum mendaftarkan alat di Orthanc; tekan Daftarkan di daftar alat sesudah dicek.' }}
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>

            <div class="flex-1 px-4 py-4 bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="max-w-4xl space-y-4">
                    <x-border-form title="Identitas Alat">
                        <div class="space-y-5">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <x-input-label value="Nama Alat" />
                                    <x-text-input wire:model="alatName" :error="$errors->has('alatName')" class="w-full mt-1"
                                        placeholder="Contoh: USG Poli Kandungan 1" />
                                    <x-input-error :messages="$errors->get('alatName')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Status" />
                                    <div class="mt-3">
                                        <x-toggle wire:model.live="activeStatus" trueValue="1" falseValue="0">
                                            {{ $activeStatus === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                        </x-toggle>
                                    </div>
                                    <x-input-error :messages="$errors->get('activeStatus')" class="mt-1" />
                                </div>
                            </div>

                            <div class="sm:w-1/2">
                                <x-input-label value="Cara Kirim" />
                                <x-select-input wire:model.live="caraKirim" :error="$errors->has('caraKirim')" class="w-full mt-1">
                                    @foreach (AlatPacs::CARA_KIRIM as $kode => $nama)
                                        <option value="{{ $kode }}">{{ $nama }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('caraKirim')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                    {{ $caraKirim === 'FTP' ? 'Alat belum mendukung DICOM, tetapi bisa mengirim PDF ke server FTP.' : 'Alat mengirim gambar sendiri ke server PACS (Orthanc).' }}
                                </p>
                            </div>

                            @if ($caraKirim === 'FTP')
                            <div class="sm:w-1/2">
                                <x-input-label value="Folder FTP" />
                                <x-text-input wire:model="folderFtp" :error="$errors->has('folderFtp')" class="w-full mt-1" maxlength="50"
                                    placeholder="Contoh: ecg_vk" />
                                <x-input-error :messages="$errors->get('folderFtp')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">Nama folder alat ini di server FTP, huruf besar/kecil berpengaruh.</p>
                            </div>
                            @else
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <div>
                                    <x-input-label value="AE Title" />
                                    <x-text-input wire:model="aeTitle" :error="$errors->has('aeTitle')" class="w-full mt-1" maxlength="16"
                                        placeholder="Contoh: USG_KDG1" />
                                    <x-input-error :messages="$errors->get('aeTitle')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Persis seperti di alat, huruf besar/kecil berpengaruh.</p>
                                </div>
                                <div>
                                    <x-input-label value="IP Alat" />
                                    <x-text-input wire:model="ipAlat" :error="$errors->has('ipAlat')" class="w-full mt-1" placeholder="172.8.8.51" />
                                    <x-input-error :messages="$errors->get('ipAlat')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label value="Port" />
                                    <x-text-input wire:model="portAlat" :error="$errors->has('portAlat')" class="w-full mt-1" inputmode="numeric" />
                                    <x-input-error :messages="$errors->get('portAlat')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Port DICOM alat, biasanya 104.</p>
                                </div>
                            </div>
                            @endif
                        </div>
                    </x-border-form>

                    <x-border-form :title="$caraKirim === 'FTP' ? 'Pemeriksaan yang Dilayani Alat' : 'Order yang Ditampilkan di Alat'">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label value="Modalitas" />
                                <x-select-input wire:model="modalitas" :error="$errors->has('modalitas')" class="w-full mt-1">
                                    @foreach (AlatPacs::MODALITAS as $kode => $nama)
                                        <option value="{{ $kode }}">{{ $nama }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('modalitas')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">DX dan CR sama-sama menerima order foto rontgen.</p>
                            </div>
                            <div>
                                <x-input-label value="Menerima Order" />
                                <x-select-input wire:model.live="lokasi" :error="$errors->has('lokasi')" class="w-full mt-1">
                                    @foreach ($caraKirim === 'FTP' ? ['ALAT' => AlatPacs::LOKASI['ALAT']] : AlatPacs::LOKASI as $kode => $nama)
                                        <option value="{{ $kode }}">{{ $nama }}</option>
                                    @endforeach
                                </x-select-input>
                                <x-input-error :messages="$errors->get('lokasi')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">
                                    {{ $lokasi === 'ALAT' ? 'Nomor A... yang dibuat dokter di EMR RJ, UGD, dan RI.' : 'Order radiologi dari RJ, UGD, dan RI.' }}
                                </p>
                            </div>
                            @if ($lokasi === 'ALAT')
                                <div>
                                    <x-input-label value="Poli RJ" />
                                    <x-select-input wire:model="poliId" :error="$errors->has('poliId')" class="w-full mt-1">
                                        <option value="">Semua poli</option>
                                        @foreach ($this->poliList() as $idPoli => $namaPoli)
                                            <option value="{{ $idPoli }}">{{ $namaPoli }}</option>
                                        @endforeach
                                    </x-select-input>
                                    <x-input-error :messages="$errors->get('poliId')" class="mt-1" />
                                    <p class="mt-1 text-xs text-muted dark:text-gray-400">Menyaring pasien RJ saja. Pasien UGD dan RI selalu ikut.</p>
                                </div>
                            @endif
                        </div>
                    </x-border-form>

                    @if ($lokasi === 'ALAT')
                        <x-modul-dokumen.kartu judul="Pemeriksaan" :jumlah="$this->pemeriksaanList->count()" satuan="pemeriksaan"
                            tombol="Tambah Pemeriksaan" buka="addPemeriksaan" :nonaktif="$formMode !== 'edit'">
                            <x-slot:deskripsi>{{ $formMode === 'edit' ? 'Dipilih dokter di EMR sesudah memilih alat ini.' : 'Simpan alat dulu, lalu tambahkan pemeriksaannya.' }}</x-slot:deskripsi>
                            <x-modul-dokumen.tabel-daftar kartu :kolom="['Pemeriksaan', 'LOINC', 'Status', 'Aksi' => 'text-center']">
                                @forelse ($this->pemeriksaanList as $row)
                                    <tbody class="border-b border-hairline dark:border-gray-700" wire:key="pemeriksaan-alat-{{ $row->pemeriksaan_id }}">
                                        <tr>
                                            <td class="px-4 py-3 text-base font-semibold text-ink dark:text-gray-100">{{ $row->pemeriksaan_name }}</td>
                                            <td class="px-4 py-3">
                                                @if (filled($row->loinc_code))
                                                    <div class="font-mono">{{ $row->loinc_code }}</div>
                                                    <div class="text-sm text-muted">{{ $row->loinc_display }}</div>
                                                @else
                                                    <x-badge variant="gray">Belum di-mapping</x-badge>
                                                @endif
                                            </td>
                                            <td class="px-4 py-3">
                                                <x-badge :variant="(string) $row->active_status === '1' ? 'success' : 'gray'">{{ (string) $row->active_status === '1' ? 'Aktif' : 'Tidak Aktif' }}</x-badge>
                                            </td>
                                            <td class="px-4 py-3">
                                                <div class="flex justify-center gap-2">
                                                    <x-action-edit wire:click="editPemeriksaan({{ $row->pemeriksaan_id }})" />
                                                    <x-action-delete :action="'removePemeriksaan(' . $row->pemeriksaan_id . ')'" title="Hapus Pemeriksaan"
                                                        :message="'Yakin hapus pemeriksaan ' . $row->pemeriksaan_name . ' dari alat ini?'" />
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                @empty
                                    <x-modul-dokumen.baris-kosong :kolom="4" pesan="Belum ada pemeriksaan di alat ini" />
                                @endforelse
                            </x-modul-dokumen.tabel-daftar>
                        </x-modul-dokumen.kartu>
                    @endif
                </div>
            </div>

            <div class="sticky bottom-0 z-10 px-6 py-4 mt-auto bg-surface-soft border-t border-hairline dark:bg-gray-900 dark:border-gray-700">
                <div class="flex items-center justify-between gap-3">
                    <div class="text-xs text-muted dark:text-gray-400">
                        {{ $caraKirim === 'FTP' ? 'Di alat, ketik nomor A... dari EMR sebagai ID pasien sampai ikut di nama berkas PDF.'
                            : 'Di alat, arahkan worklist dan kirim gambar ke AE SIPACS, IP server Orthanc, port 4242.' }}
                    </div>
                    <div class="flex justify-end gap-2">
                        <x-secondary-button type="button" x-on:click="tryClose()">
                            <x-ikon nama="batal" />
                            Batal
                        </x-secondary-button>
                        <x-primary-button type="button" wire:click="save" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2"><x-ikon nama="simpan" /> Simpan</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </x-primary-button>
                    </div>
                </div>
            </div>
        </x-dirty-modal-content>
    </x-modal>

    {{-- ══ MODAL PEMERIKSAAN — saudara modal alat, isinya hanya formulir (docs/modul-dokumen-ri-pattern.md §2b) ══ --}}
    <x-modal name="master-pacs-alat-pemeriksaan" size="full" height="full">
        <x-tabbed-dirty-modal-content name="master-pacs-alat-pemeriksaan" wireKey="master-pacs-alat-pemeriksaan-isi"
            :tabs="[['key' => 'formulir', 'label' => 'Pemeriksaan', 'saveEvent' => 'simpan-pacs-alat-pemeriksaan']]">
            {{-- Tersimpan → penanda "belum disimpan" dicabut. Ditutup lewat Esc / klik latar → server ikut tahu. --}}
            <div class="hidden" x-on:pacs-alat-pemeriksaan-bersih.window="markClean('formulir')"
                x-init="$watch('show', tampil => { if (!tampil) { markClean('formulir'); if ($wire.modalPemeriksaanTerbuka) $wire.set('modalPemeriksaanTerbuka', false) } })"></div>
            <div class="flex flex-col flex-1" x-on:input="markDirty('formulir')" x-on:change="markDirty('formulir')">
                <x-modul-dokumen.header tutupAlpine="tryClose()" :judul="'Pemeriksaan · ' . $alatName"
                    ikon="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                    Dipilih dokter di EMR sesudah memilih alat ini.
                    <x-slot:badge>
                        <x-badge class="shrink-0 whitespace-nowrap" :variant="$pemeriksaanId ? 'warning' : 'success'">{{ $pemeriksaanId ? 'Mode: Edit' : 'Mode: Tambah' }}</x-badge>
                    </x-slot:badge>
                </x-modul-dokumen.header>

                <div class="flex-1 px-4 py-4 bg-surface-soft/70 dark:bg-gray-950/20">
                    <div class="p-6 space-y-6 border shadow-sm sm:p-8 bg-canvas border-hairline rounded-2xl dark:bg-gray-900 dark:border-gray-700">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <x-input-label value="Nama Pemeriksaan" required />
                                <x-text-input wire:model="pemeriksaanName" :error="$errors->has('pemeriksaanName')" class="w-full mt-1" maxlength="100"
                                    placeholder="Contoh: EKG" />
                                <x-input-error :messages="$errors->get('pemeriksaanName')" class="mt-1" />
                                <p class="mt-1 text-xs text-muted dark:text-gray-400">Dipilih dokter dan tercetak di hasil.</p>
                            </div>
                            <div>
                                <x-input-label value="Status" />
                                <div class="mt-3">
                                    <x-toggle wire:model.live="statusPemeriksaan" trueValue="1" falseValue="0">
                                        {{ $statusPemeriksaan === '1' ? 'Aktif' : 'Tidak Aktif' }}
                                    </x-toggle>
                                </div>
                            </div>
                        </div>

                        <div>
                            <livewire:lov.loinc.lov-loinc target="loincPacsAlat" label="Kode LOINC (Satu Sehat)"
                                placeholder="Ketik nama pemeriksaan / kode LOINC..." :initialLoincCode="$loincCode ?: null"
                                :disabled="false" wire:key="lov-loinc-pacs-alat-{{ $versiPemeriksaan }}" />
                            <div class="flex flex-wrap items-center gap-2 mt-2">
                                <x-outline-button type="button" wire:click="cekLoincKeSatuSehat" :disabled="$loincCode === ''"
                                    wire:loading.attr="disabled" wire:target="cekLoincKeSatuSehat">
                                    <x-ikon nama="cari" /> Cek ke Satu Sehat
                                </x-outline-button>
                                @if ($loincCode !== '')
                                    <span class="text-sm text-muted">{{ $loincCode }} · {{ $loincDisplay }}</span>
                                @endif
                            </div>
                            <p class="mt-1 text-xs text-muted dark:text-gray-400">Boleh diisi belakangan. Selama kosong, hasilnya tersimpan di PACS dan belum dikirim ke SATUSEHAT.</p>
                        </div>

                        <div>
                            <x-input-label value="Template Bacaan" />
                            <x-tinymce-editor name="templateBacaan" placeholder="Isi awal Hasil Bacaan, boleh kosong" height="380"
                                modal-event="master-pacs-alat-pemeriksaan" flush-event="master-pacs-alat-pemeriksaan.flush"
                                content-style="body{font-size:16px} table{width:100%;border-collapse:collapse} td,th{border:1px solid #9ca3af;padding:6px 10px} td:first-child{font-weight:600}"
                                class="mt-1" />
                            <x-input-error :messages="$errors->get('templateBacaan')" class="mt-1" />
                            <p class="mt-1 text-xs text-muted dark:text-gray-400">Muncul saat dokter membuka bacaan yang masih kosong.</p>
                        </div>
                    </div>
                </div>

                <x-modul-dokumen.footer simpan="savePemeriksaan" :labelSimpan="$pemeriksaanId ? 'Simpan Perubahan' : 'Simpan Pemeriksaan'">
                    LOINC boleh diisi belakangan.
                </x-modul-dokumen.footer>
            </div>
        </x-tabbed-dirty-modal-content>
    </x-modal>
</div>
