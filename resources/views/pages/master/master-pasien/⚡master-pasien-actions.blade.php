<?php

namespace App\Http\Livewire\Pages\Master\MasterPasien;

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Gate;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use App\Support\CakupanIhsPasien;
use App\Support\IhsPasienSatuSehat;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;
use App\Http\Traits\Concerns\WithValidationToastTrait;
use App\Http\Traits\BPJS\VclaimTrait;
use Carbon\Carbon;

new class extends Component {
    use MasterPasienTrait, WithRenderVersioningTrait, WithValidationToastTrait, VclaimTrait;

    #[Locked]
    public string $formMode = 'create'; // create|edit
    #[Locked] // kunci record — tak boleh diubah dari klien (celah ID)
    public string $regNo = '';
    public array $renderVersions = [];

    // Data utama pasien
    public array $dataPasien = [];

    // Data LOV
    public array $jenisKelaminOptions = [];
    public array $agamaOptions = [];
    public array $statusPerkawinanOptions = [];
    public array $pendidikanOptions = [];
    public array $pekerjaanOptions = [];
    public array $golonganDarahOptions = [];
    public array $hubunganDgnPasienOptions = [];
    public array $statusOptions = [];

    public int $domisilSyncTick = 0;

    // Variabel untuk field tambahan di blade
    public string $bpjspasienCode = '';
    public string $pasienUuid = '';

    // Status kunci pasien (rsmst_pasiens.lockstatus): '' = bebas, 'RJ'/'UGD'/'RI' = terkunci di satu jalur
    public string $lockStatus = '';

    /** Hasil Cek BPJS (VClaim peserta by NIK / No Kartu) yang dipakai layar: identitas + status. */
    public array $pesertaBpjs = [];

    /** Perbedaan isi form vs BPJS: list of ['kunci', 'label', 'sirus', 'bpjs']. */
    public array $perbedaanBpjs = [];

    public function mount(): void
    {
        $this->registerAreas(['modal', 'alamat_identitas', 'alamat_domisil']);
        $this->initializeLOVOptions();
    }

    protected function initializeLOVOptions(): void
    {
        // JENIS KELAMIN - konsisten dengan trait
        $this->jenisKelaminOptions = [['id' => 0, 'desc' => 'Tidak diketahui'], ['id' => 1, 'desc' => 'Laki-laki'], ['id' => 2, 'desc' => 'Perempuan'], ['id' => 3, 'desc' => 'Tidak dapat ditentukan'], ['id' => 4, 'desc' => 'Tidak Mengisi']];

        // AGAMA - konsisten dengan trait
        $this->agamaOptions = [['id' => 1, 'desc' => 'Islam'], ['id' => 2, 'desc' => 'Kristen (Protestan)'], ['id' => 3, 'desc' => 'Katolik'], ['id' => 4, 'desc' => 'Hindu'], ['id' => 5, 'desc' => 'Budha'], ['id' => 6, 'desc' => 'Konghucu'], ['id' => 7, 'desc' => 'Penghayat'], ['id' => 8, 'desc' => 'Lain-lain']];

        // STATUS PERKAWINAN - konsisten dengan trait
        $this->statusPerkawinanOptions = [['id' => 1, 'desc' => 'Belum Kawin'], ['id' => 2, 'desc' => 'Kawin'], ['id' => 3, 'desc' => 'Cerai Hidup'], ['id' => 4, 'desc' => 'Cerai Mati']];

        // PENDIDIKAN - konsisten dengan trait
        $this->pendidikanOptions = [['id' => 0, 'desc' => 'Tidak Sekolah'], ['id' => 1, 'desc' => 'SD'], ['id' => 2, 'desc' => 'SLTP Sederajat'], ['id' => 3, 'desc' => 'SLTA Sederajat'], ['id' => 4, 'desc' => 'D1-D3'], ['id' => 5, 'desc' => 'D4'], ['id' => 6, 'desc' => 'S1'], ['id' => 7, 'desc' => 'S2'], ['id' => 8, 'desc' => 'S3']];

        // PEKERJAAN - konsisten dengan trait
        $this->pekerjaanOptions = [['id' => 0, 'desc' => 'Tidak Bekerja'], ['id' => 1, 'desc' => 'PNS'], ['id' => 2, 'desc' => 'TNI/POLRI'], ['id' => 3, 'desc' => 'BUMN'], ['id' => 4, 'desc' => 'Pegawai Swasta/ Wiraswasta'], ['id' => 5, 'desc' => 'Lain-Lain']];

        // GOLONGAN DARAH - UPDATE sesuai trait (lebih lengkap)
        $this->golonganDarahOptions = [['id' => 1, 'desc' => 'A'], ['id' => 2, 'desc' => 'B'], ['id' => 3, 'desc' => 'AB'], ['id' => 4, 'desc' => 'O'], ['id' => 5, 'desc' => 'A+'], ['id' => 6, 'desc' => 'A-'], ['id' => 7, 'desc' => 'B+'], ['id' => 8, 'desc' => 'B-'], ['id' => 9, 'desc' => 'AB+'], ['id' => 10, 'desc' => 'AB-'], ['id' => 11, 'desc' => 'O+'], ['id' => 12, 'desc' => 'O-'], ['id' => 13, 'desc' => 'Tidak Tahu'], ['id' => 14, 'desc' => 'O Rhesus'], ['id' => 15, 'desc' => '#']];

        // HUBUNGAN DENGAN PASIEN - konsisten dengan trait
        $this->hubunganDgnPasienOptions = [['id' => 1, 'desc' => 'Diri Sendiri'], ['id' => 2, 'desc' => 'Orang Tua'], ['id' => 3, 'desc' => 'Anak'], ['id' => 4, 'desc' => 'Suami / Istri'], ['id' => 5, 'desc' => 'Kerabat / Saudara'], ['id' => 6, 'desc' => 'Lain-lain']];

        // STATUS - konsisten dengan trait
        $this->statusOptions = [['id' => 0, 'desc' => 'Tidak Aktif / Batal'], ['id' => 1, 'desc' => 'Aktif / Hidup'], ['id' => 2, 'desc' => 'Meninggal']];
    }

    #[On('master.pasien.openCreate')]
    #[Authorize('master.pasien.tambah')]
    public function openCreate(): void
    {
        $this->resetFormFields();
        $this->formMode = 'create';

        // Isi data default dari template trait (regNo dikosongkan, di-generate saat save)
        $this->dataPasien = $this->getDefaultPasienTemplate();
        $this->dataPasien['pasien']['regNo'] = '';
        $this->regNo = '';
        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pasien-actions');
    }

    /** Generate regNo baru saat simpan (tidak bisa diinput manual) */
    protected function generateRegNo(): string
    {
        $maxRegNo = DB::table('rsmst_pasiens')->whereRaw("reg_no LIKE '%Z'")->whereRaw("REGEXP_LIKE(REPLACE(reg_no,'Z',''), '^\d+$')")->max(DB::raw("TO_NUMBER(REPLACE(reg_no,'Z',''))"));

        $nextNo = ($maxRegNo ?? 0) + 1;
        return sprintf('%07s', $nextNo) . 'Z';
    }

    #[On('master.pasien.openEdit')]
    #[Authorize('master.pasien.ubah')]
    public function openEdit(string $regNo): void
    {
        $this->resetFormFields();
        $this->formMode = 'edit';
        $this->regNo = $regNo;

        // Menggunakan trait untuk mendapatkan data pasien
        $this->dataPasien = $this->findDataMasterPasien($regNo);

        // Muat status kunci (lockstatus) langsung dari kolom DB — bukan dari JSON
        $this->lockStatus = strtoupper((string) (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->value('lockstatus') ?? ''));

        $this->incrementVersion('modal');
        $this->dispatch('open-modal', name: 'master-pasien-actions');
    }

    /**
     * Reset status kunci pasien → null (bebaskan).
     * Dipakai saat pasien "nyangkut" terkunci di satu jalur padahal tak ada kunjungan aktif,
     * sehingga tak bisa didaftarkan lagi. Hanya mode edit.
     */
    #[Authorize('master.pasien.ubah')]
    public function resetLockStatus(): void
    {
        if ($this->formMode !== 'edit' || empty($this->regNo)) {
            $this->dispatch('toast', type: 'error', message: 'Reset kunci hanya bisa dilakukan pada mode edit.');
            return;
        }

        try {
            DB::table('rsmst_pasiens')
                ->where('reg_no', $this->regNo)
                ->update(['lockstatus' => null]);

            $this->lockStatus = '';
            $this->dispatch('toast', type: 'success', message: 'Status kunci pasien berhasil di-reset (dibebaskan).');
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal reset status kunci: ' . $e->getMessage());
            \Log::error('Error resetLockStatus: ' . $e->getMessage());
        }
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'master-pasien-actions');
        $this->resetFormFields();
    }

    protected function resetFormFields(): void
    {
        $this->reset(['dataPasien', 'regNo', 'bpjspasienCode', 'pasienUuid', 'lockStatus', 'pesertaBpjs', 'perbedaanBpjs']);

        $this->resetValidation();
    }

    // Validation Rules - SUDAH BENAR
    protected function rules(): array
    {
        return [
            // regNo: di-generate otomatis saat create, tidak bisa diedit
            'dataPasien.pasien.regNo' => $this->formMode === 'edit' ? ['required', 'string'] : [],
            'dataPasien.pasien.regName' => ['required', 'string', 'min:3', 'max:200'],
            'dataPasien.pasien.tempatLahir' => ['required', 'string', 'max:100'],
            'dataPasien.pasien.tglLahir' => ['required', 'date_format:d/m/Y'],
            'dataPasien.pasien.jenisKelamin.jenisKelaminId' => ['required', 'numeric', 'in:1,2'],
            'dataPasien.pasien.agama.agamaId' => ['required', 'numeric'],
            'dataPasien.pasien.statusPerkawinan.statusPerkawinanId' => ['required', 'numeric'],
            'dataPasien.pasien.pendidikan.pendidikanId' => ['required', 'numeric'],
            'dataPasien.pasien.pekerjaan.pekerjaanId' => ['required', 'numeric'],
            'dataPasien.pasien.identitas.nik' => ['required', 'string', 'regex:/^\d{16}$/'],
            'dataPasien.pasien.bayi.nikIbu' => ['nullable', 'string', 'regex:/^\d{16}$/'],
            'dataPasien.pasien.bayi.urutanLahir' => ['nullable', 'integer', 'min:0', 'max:9'],
            'dataPasien.pasien.identitas.alamat' => ['required', 'string', 'max:500'],
            'dataPasien.pasien.identitas.rt' => ['required', 'string', 'max:10'],
            'dataPasien.pasien.identitas.rw' => ['required', 'string', 'max:10'],
            'dataPasien.pasien.identitas.desaId' => ['required', 'string'],
            'dataPasien.pasien.identitas.kotaId' => ['required', 'string'],
            'dataPasien.pasien.identitas.propinsiId' => ['required', 'string'],
            'dataPasien.pasien.kontak.nomerTelponSelulerPasien' => ['required', 'string', 'regex:/^[0-9]{6,15}$/'],
            'dataPasien.pasien.hubungan.namaPenanggungJawab' => ['nullable', 'string', 'max:200'],
            'dataPasien.pasien.hubungan.nomerTelponSelulerPenanggungJawab' => ['nullable', 'string', 'regex:/^[0-9]{6,15}$/'],
            'dataPasien.pasien.hubungan.namaAyah' => ['nullable', 'string', 'max:200'],
            'dataPasien.pasien.hubungan.nomerTelponSelulerAyah' => ['nullable', 'string', 'regex:/^[0-9]{6,15}$/'],
            'dataPasien.pasien.hubungan.namaIbu' => ['nullable', 'string', 'max:200'],
            'dataPasien.pasien.hubungan.nomerTelponSelulerIbu' => ['nullable', 'string', 'regex:/^[0-9]{6,15}$/'],
        ];
    }

    protected function messages(): array
    {
        return [
            // RegNo
            'dataPasien.pasien.regNo.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.regNo.unique' => ':attribute sudah digunakan, silakan gunakan ID lain.',
            'dataPasien.pasien.regNo.max' => ':attribute maksimal :max karakter.',

            // RegName
            'dataPasien.pasien.regName.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.regName.min' => ':attribute minimal :min karakter.',
            'dataPasien.pasien.regName.max' => ':attribute maksimal :max karakter.',

            // Tempat Lahir
            'dataPasien.pasien.tempatLahir.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.tempatLahir.max' => ':attribute maksimal :max karakter.',

            // Tanggal Lahir
            'dataPasien.pasien.tglLahir.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.tglLahir.date_format' => 'Format Tanggal Lahir harus dd/mm/yyyy.',

            // Jenis Kelamin
            'dataPasien.pasien.jenisKelamin.jenisKelaminId.required' => ':attribute wajib dipilih.',
            'dataPasien.pasien.jenisKelamin.jenisKelaminId.numeric' => ':attribute harus berupa angka.',
            'dataPasien.pasien.jenisKelamin.jenisKelaminId.in' => ':attribute harus Laki-laki atau Perempuan.',

            // Agama
            'dataPasien.pasien.agama.agamaId.required' => ':attribute wajib dipilih.',
            'dataPasien.pasien.agama.agamaId.numeric' => ':attribute harus berupa angka.',

            // Status Perkawinan
            'dataPasien.pasien.statusPerkawinan.statusPerkawinanId.required' => ':attribute wajib dipilih.',
            'dataPasien.pasien.statusPerkawinan.statusPerkawinanId.numeric' => ':attribute harus berupa angka.',

            // Pendidikan
            'dataPasien.pasien.pendidikan.pendidikanId.required' => ':attribute wajib dipilih.',
            'dataPasien.pasien.pendidikan.pendidikanId.numeric' => ':attribute harus berupa angka.',

            // Pekerjaan
            'dataPasien.pasien.pekerjaan.pekerjaanId.required' => ':attribute wajib dipilih.',
            'dataPasien.pasien.pekerjaan.pekerjaanId.numeric' => ':attribute harus berupa angka.',

            // Identitas - NIK
            'dataPasien.pasien.identitas.nik.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.bayi.nikIbu.regex' => ':attribute harus 16 digit.',
            'dataPasien.pasien.bayi.urutanLahir.integer' => ':attribute harus angka.',
            'dataPasien.pasien.bayi.urutanLahir.min' => ':attribute minimal :min.',
            'dataPasien.pasien.bayi.urutanLahir.max' => ':attribute maksimal :max.',
            'dataPasien.pasien.identitas.nik.regex' => ':attribute harus 16 digit angka.',

            // Identitas - Alamat
            'dataPasien.pasien.identitas.alamat.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.identitas.alamat.max' => ':attribute maksimal :max karakter.',

            // Identitas - RT
            'dataPasien.pasien.identitas.rt.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.identitas.rt.max' => ':attribute maksimal :max karakter.',

            // Identitas - RW
            'dataPasien.pasien.identitas.rw.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.identitas.rw.max' => ':attribute maksimal :max karakter.',

            // Identitas - Desa & Kota
            'dataPasien.pasien.identitas.desaId.required' => ':attribute wajib dipilih (cari nama desa, kecamatan, atau kota).',
            'dataPasien.pasien.identitas.kotaId.required' => ':attribute wajib diisi (otomatis dari pilihan desa).',
            'dataPasien.pasien.identitas.propinsiId.required' => ':attribute wajib diisi (otomatis dari pilihan desa).',

            // Kontak - No HP Pasien
            'dataPasien.pasien.kontak.nomerTelponSelulerPasien.required' => ':attribute wajib diisi.',
            'dataPasien.pasien.kontak.nomerTelponSelulerPasien.regex' => ':attribute harus 6-15 digit angka.',

            // Hubungan - Nama Penanggung Jawab
            'dataPasien.pasien.hubungan.namaPenanggungJawab.max' => ':attribute maksimal :max karakter.',

            // Hubungan - No HP Penanggung Jawab
            'dataPasien.pasien.hubungan.nomerTelponSelulerPenanggungJawab.regex' => ':attribute harus 6-15 digit angka.',

            // Hubungan - Nama Ayah
            'dataPasien.pasien.hubungan.namaAyah.max' => ':attribute maksimal :max karakter.',

            // Hubungan - No HP Ayah
            'dataPasien.pasien.hubungan.nomerTelponSelulerAyah.regex' => ':attribute harus 6-15 digit angka.',

            // Hubungan - Nama Ibu
            'dataPasien.pasien.hubungan.namaIbu.max' => ':attribute maksimal :max karakter.',

            // Hubungan - No HP Ibu
            'dataPasien.pasien.hubungan.nomerTelponSelulerIbu.regex' => ':attribute harus 6-15 digit angka.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'dataPasien.pasien.bayi.urutanLahir' => 'Urutan Lahir',
            'dataPasien.pasien.regNo' => 'ID Pasien',
            'dataPasien.pasien.regName' => 'Nama Pasien',
            'dataPasien.pasien.tempatLahir' => 'Tempat Lahir',
            'dataPasien.pasien.tglLahir' => 'Tanggal Lahir',
            'dataPasien.pasien.jenisKelamin.jenisKelaminId' => 'Jenis Kelamin',
            'dataPasien.pasien.agama.agamaId' => 'Agama',
            'dataPasien.pasien.statusPerkawinan.statusPerkawinanId' => 'Status Perkawinan',
            'dataPasien.pasien.pendidikan.pendidikanId' => 'Pendidikan',
            'dataPasien.pasien.pekerjaan.pekerjaanId' => 'Pekerjaan',
            'dataPasien.pasien.identitas.nik' => 'NIK',
            'dataPasien.pasien.bayi.nikIbu' => 'NIK Ibu',
            'dataPasien.pasien.identitas.alamat' => 'Alamat',
            'dataPasien.pasien.identitas.rt' => 'RT',
            'dataPasien.pasien.identitas.rw' => 'RW',
            'dataPasien.pasien.identitas.desaId' => 'Desa',
            'dataPasien.pasien.identitas.kotaId' => 'Kota/Kabupaten',
            'dataPasien.pasien.identitas.propinsiId' => 'Provinsi',
            'dataPasien.pasien.kontak.nomerTelponSelulerPasien' => 'No. HP Pasien',
            'dataPasien.pasien.hubungan.namaPenanggungJawab' => 'Nama Penanggung Jawab',
            'dataPasien.pasien.hubungan.nomerTelponSelulerPenanggungJawab' => 'No. HP Penanggung Jawab',
            'dataPasien.pasien.hubungan.namaAyah' => 'Nama Ayah',
            'dataPasien.pasien.hubungan.nomerTelponSelulerAyah' => 'No. HP Ayah',
            'dataPasien.pasien.hubungan.namaIbu' => 'Nama Ibu',
            'dataPasien.pasien.hubungan.nomerTelponSelulerIbu' => 'No. HP Ibu',
        ];
    }

    // Save Data - SUDAH DIPERBAIKI
    public function save(): void
    {
        Gate::authorize($this->formMode === 'create' ? 'master.pasien.tambah' : 'master.pasien.ubah');

        $this->validateWithToast();

        // update regDateStore -- akhir admisi
        if (empty($this->dataPasien['pasien']['regDateStore'])) {
            $this->dataPasien['pasien']['regDateStore'] = Carbon::now()->format('d/m/Y H:i:s');
        }

        $pasien = $this->dataPasien['pasien'] ?? [];
        $identitas = $pasien['identitas'] ?? [];
        $kontak = $pasien['kontak'] ?? [];

        // Untuk edit, regNo sudah ada
        $regNo = $pasien['regNo'] ?? null;
        if ($this->formMode !== 'create' && !$regNo) {
            $this->dispatch('toast', type: 'error', message: 'regNo kosong.');
            return;
        }

        $lockKey = 'lock:rsmst_pasiens:create';

        try {
            Cache::lock($lockKey, 15)->block(5, function () use ($pasien, $identitas, $kontak) {
                DB::transaction(function () use ($pasien, $identitas, $kontak) {
                    // Generate regNo di dalam lock+transaction untuk cegah race condition
                    if ($this->formMode === 'create') {
                        $regNo = $this->generateRegNo();
                        $this->dataPasien['pasien']['regNo'] = $regNo;
                        $this->regNo = $regNo;
                    } else {
                        $regNo = $pasien['regNo'];
                    }

                    $saveData = [
                        'reg_no' => $regNo,
                        'reg_name' => strtoupper($pasien['regName'] ?? ''),
                        'sex' => (int) ($pasien['jenisKelamin']['jenisKelaminId'] ?? 0) === 1 ? 'L' : ((int) ($pasien['jenisKelamin']['jenisKelaminId'] ?? 0) === 2 ? 'P' : null),
                        'birth_date' => !empty($pasien['tglLahir']) ? DB::raw("to_date('{$pasien['tglLahir']}', 'dd/mm/yyyy')") : null,
                        'birth_place' => strtoupper($pasien['tempatLahir'] ?? ''),
                        'nik_bpjs' => $identitas['nik'] ?? null,
                        'nokartu_bpjs' => $identitas['idbpjs'] ?? null,
                        'patient_uuid' => $identitas['patientUuid'] ?? null,
                        'blood' => $pasien['golonganDarah']['golonganDarahId'] ?? null,
                        'marital_status' => ($pasien['statusPerkawinan']['statusPerkawinanId'] ?? 1) == 1 ? 'S' : (($pasien['statusPerkawinan']['statusPerkawinanId'] ?? 1) == 2 ? 'M' : (($pasien['statusPerkawinan']['statusPerkawinanId'] ?? 1) == 3 ? 'D' : 'W')),
                        'rel_id' => $pasien['agama']['agamaId'] ?? '1',
                        'edu_id' => $pasien['pendidikan']['pendidikanId'] ?? '3',
                        'job_id' => $pasien['pekerjaan']['pekerjaanId'] ?? '4',
                        'kk' => strtoupper($pasien['hubungan']['namaPenanggungJawab'] ?? ''),
                        'nyonya' => strtoupper($pasien['hubungan']['namaIbu'] ?? ''),
                        'address' => $identitas['alamat'] ?? '',
                        'rt' => $identitas['rt'] ?? '',
                        'rw' => $identitas['rw'] ?? '',
                        'des_id' => $identitas['desaId'] ?? '',
                        'kec_id' => $identitas['kecamatanId'] ?? '',
                        'kab_id' => $identitas['kotaId'] ?? '3504',
                        'prop_id' => $identitas['propinsiId'] ?? '35',
                        'phone' => $kontak['nomerTelponSelulerPasien'] ?? '',
                    ];

                    if ($this->formMode === 'create') {
                        // Cek duplikat sebelum insert
                        if (DB::table('rsmst_pasiens')->where('reg_no', $regNo)->exists()) {
                            throw new \Exception("No RM {$regNo} sudah terpakai. Silakan ulangi proses pendaftaran.");
                        }
                        $saveData['reg_date'] = DB::raw('SYSDATE');
                        DB::table('rsmst_pasiens')->insert($saveData);
                    } else {
                        DB::table('rsmst_pasiens')->where('reg_no', $regNo)->update($saveData);
                    }

                    $pasienData = $this->findDataMasterPasien($regNo);

                    // ✅ incoming dari form tapi buang null/empty biar tidak hapus data lama
                    $incomingPasien = $this->dataPasien['pasien'] ?? [];

                    // ✅ (recommended) whitelist field master pasien saja
                    $allowed = ['regName', 'gelarDepan', 'gelarBelakang', 'namaPanggilan', 'tempatLahir', 'tglLahir', 'thn', 'bln', 'hari', 'jenisKelamin', 'agama', 'statusPerkawinan', 'pendidikan', 'pekerjaan', 'golonganDarah', 'kewarganegaraan', 'suku', 'bahasa', 'status', 'domisil', 'identitas', 'bayi', 'kontak', 'hubungan', 'regDate', 'pasientidakdikenal', 'regDateStore'];

                    $incomingPasien = array_intersect_key($incomingPasien, array_flip($allowed));
                    //khusus array [] checkbox
                    if (isset($incomingPasien['domisil']['samadgnidentitas'])) {
                        $pasienData['pasien']['domisil']['samadgnidentitas'] = $incomingPasien['domisil']['samadgnidentitas'];
                    }
                    // ✅ patch/merge (bukan overwrite total)
                    $pasienData['pasien'] = array_replace_recursive($pasienData['pasien'] ?? [], $incomingPasien);

                    // safety
                    $pasienData['pasien']['regNo'] = $regNo;

                    // Sinkronkan *Desc dengan *Id berdasarkan *Options — agar JSON tidak basi
                    // saat user ganti dropdown (sebelumnya hanya Id ter-update di Livewire state).
                    $this->syncOptionDescriptions($pasienData['pasien']);

                    $this->updateJsonMasterPasien($regNo, $pasienData);
                });
            });

            $this->dispatch('toast', type: 'success', message: $this->formMode === 'create' ? "Data pasien berhasil disimpan. No RM: {$this->regNo}" : 'Data pasien berhasil diupdate.');

            // Setelah create, switch ke mode edit agar user bisa lihat regNo & lanjut edit
            if ($this->formMode === 'create') {
                $this->formMode = 'edit';
            }

            CakupanIhsPasien::lupakan();
            $this->dispatch('master.pasien.saved');
        } catch (LockTimeoutException $e) {
            $this->dispatch('toast', type: 'error', message: 'Sistem sibuk, gagal memperoleh lock. Coba lagi.');
        } catch (\Exception $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menyimpan data: ' . $e->getMessage());
            \Log::error('Error saving pasien: ' . $e->getMessage());
        }
    }

    // Delete Handler
    #[On('master.pasien.requestDelete')]
    #[Authorize('master.pasien.hapus')]
    public function deleteFromGrid(string $regNo): void
    {
        try {
            // Cek apakah pasien sudah punya transaksi
            $isUsed = DB::table('rstxn_rjhdrs')->where('reg_no', $regNo)->exists() || DB::table('rstxn_ugdhdrs')->where('reg_no', $regNo)->exists() || DB::table('rstxn_rihdrs')->where('reg_no', $regNo)->exists();

            if ($isUsed) {
                $this->dispatch('toast', type: 'error', message: 'Pasien sudah dipakai pada transaksi, tidak bisa dihapus.');
                return;
            }

            $deleted = DB::table('rsmst_pasiens')->where('reg_no', $regNo)->delete();

            if ($deleted === 0) {
                $this->dispatch('toast', type: 'error', message: 'Data pasien tidak ditemukan.');
                return;
            }

            $this->dispatch('toast', type: 'success', message: 'Data pasien berhasil dihapus.');
            CakupanIhsPasien::lupakan();
            $this->dispatch('master.pasien.saved');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'ORA-02292')) {
                $this->dispatch('toast', type: 'error', message: 'Pasien tidak bisa dihapus karena masih dipakai di data lain.');
                return;
            }

            throw $e;
        }
    }

    public function updated($name, $value)
    {
        if ($name === 'dataPasien.pasien.tglLahir') {
            $this->syncUmurFromTglLahir($value);
        }

        // Sync *Desc real-time saat user ganti dropdown — kalau tidak, JSON snapshot
        // akan simpan Desc default ("Laki-laki", "Belum Kawin", dst) meski Id sudah diubah.
        static $optionFieldMap = [
            'dataPasien.pasien.jenisKelamin.jenisKelaminId' => ['jenisKelamin', 'jenisKelaminId', 'jenisKelaminDesc', 'jenisKelaminOptions'],
            'dataPasien.pasien.agama.agamaId' => ['agama', 'agamaId', 'agamaDesc', 'agamaOptions'],
            'dataPasien.pasien.statusPerkawinan.statusPerkawinanId' => ['statusPerkawinan', 'statusPerkawinanId', 'statusPerkawinanDesc', 'statusPerkawinanOptions'],
            'dataPasien.pasien.pendidikan.pendidikanId' => ['pendidikan', 'pendidikanId', 'pendidikanDesc', 'pendidikanOptions'],
            'dataPasien.pasien.pekerjaan.pekerjaanId' => ['pekerjaan', 'pekerjaanId', 'pekerjaanDesc', 'pekerjaanOptions'],
            'dataPasien.pasien.golonganDarah.golonganDarahId' => ['golonganDarah', 'golonganDarahId', 'golonganDarahDesc', 'golonganDarahOptions'],
            'dataPasien.pasien.status.statusId' => ['status', 'statusId', 'statusDesc', 'statusOptions'],
            'dataPasien.pasien.hubungan.hubunganDgnPasien.hubunganDgnPasienId' => null,
        ];
        if (array_key_exists($name, $optionFieldMap)) {
            $map = $optionFieldMap[$name];
            if ($map) {
                [$group, $idKey, $descKey, $optionsKey] = $map;
                $node = $this->dataPasien['pasien'][$group] ?? [];
                $desc = $this->lookupDescFromOptions($node[$optionsKey] ?? [], $value, $idKey, $descKey);
                if ($desc !== null) {
                    $this->dataPasien['pasien'][$group][$descKey] = $desc;
                }
            }
        }

        $this->domisilSyncTick++;

        if ($name === 'dataPasien.pasien.domisil.samadgnidentitas') {
            $checked = $value;
            $this->dataPasien['pasien']['domisil']['samadgnidentitas'] = $checked;

            if ($checked === 'Y') {
                $this->dataPasien['pasien']['domisil']['alamat'] = $this->dataPasien['pasien']['identitas']['alamat'] ?? '';
                $this->dataPasien['pasien']['domisil']['rt'] = $this->dataPasien['pasien']['identitas']['rt'] ?? '';
                $this->dataPasien['pasien']['domisil']['rw'] = $this->dataPasien['pasien']['identitas']['rw'] ?? '';
                $this->dataPasien['pasien']['domisil']['kodepos'] = $this->dataPasien['pasien']['identitas']['kodepos'] ?? '';

                // penting: kota dulu, baru desa (biar nggak ke-reset)
                $this->dataPasien['pasien']['domisil']['kotaId'] = $this->dataPasien['pasien']['identitas']['kotaId'] ?? '';
                $this->dataPasien['pasien']['domisil']['kotaName'] = $this->dataPasien['pasien']['identitas']['kotaName'] ?? '';
                $this->dataPasien['pasien']['domisil']['propinsiId'] = $this->dataPasien['pasien']['identitas']['propinsiId'] ?? '';
                $this->dataPasien['pasien']['domisil']['propinsiName'] = $this->dataPasien['pasien']['identitas']['propinsiName'] ?? '';

                $this->dataPasien['pasien']['domisil']['desaId'] = $this->dataPasien['pasien']['identitas']['desaId'] ?? '';
                $this->dataPasien['pasien']['domisil']['desaName'] = $this->dataPasien['pasien']['identitas']['desaName'] ?? '';
                $this->dataPasien['pasien']['domisil']['kecamatanid'] = $this->dataPasien['pasien']['identitas']['kecamatanid'] ?? '';
                $this->dataPasien['pasien']['domisil']['kecamatanName'] = $this->dataPasien['pasien']['identitas']['kecamatanName'] ?? '';

                $this->dataPasien['pasien']['domisil']['negara'] = $this->dataPasien['pasien']['identitas']['negara'] ?? '';
            } else {
                $this->dataPasien['pasien']['domisil']['alamat'] = '';
                $this->dataPasien['pasien']['domisil']['rt'] = '';
                $this->dataPasien['pasien']['domisil']['rw'] = '';
                $this->dataPasien['pasien']['domisil']['kodepos'] = '';
                $this->dataPasien['pasien']['domisil']['desaId'] = '';
                $this->dataPasien['pasien']['domisil']['desaName'] = '';
                $this->dataPasien['pasien']['domisil']['kecamatanid'] = '';
                $this->dataPasien['pasien']['domisil']['kecamatanName'] = '';
                $this->dataPasien['pasien']['domisil']['kotaId'] = '';
                $this->dataPasien['pasien']['domisil']['kotaName'] = '';
                $this->dataPasien['pasien']['domisil']['propinsiId'] = '';
                $this->dataPasien['pasien']['domisil']['propinsiName'] = '';
                $this->dataPasien['pasien']['domisil']['negara'] = '';
            }
        }
    }

    private function syncUmurFromTglLahir($value): void
    {
        if (blank($value)) {
            $this->resetUmur();
            $this->dataPasien = $this->dataPasien;
            return;
        }

        try {
            $dob = Carbon::createFromFormat('d/m/Y', $value)->startOfDay();

            if ($dob->isFuture()) {
                $this->resetUmur();
                $this->dataPasien = $this->dataPasien;
                return;
            }

            $diff = $dob->diff(Carbon::today());

            $this->dataPasien['pasien']['thn'] = (string) $diff->y;
            $this->dataPasien['pasien']['bln'] = (string) $diff->m;
            $this->dataPasien['pasien']['hari'] = (string) $diff->d;

            // ✅ penting
            $this->dataPasien = $this->dataPasien;
        } catch (\Throwable $e) {
            $this->resetUmur();
            $this->dataPasien = $this->dataPasien;
        }
    }

    private function resetUmur(): void
    {
        $this->dataPasien['pasien']['thn'] = '';
        $this->dataPasien['pasien']['bln'] = '';
        $this->dataPasien['pasien']['hari'] = '';
    }

    /**
     * Cari Desc dari array options berdasarkan Id.
     * Loose compare (== bukan ===) karena Id di JSON kadang string ("2"), kadang int (2).
     */
    private function lookupDescFromOptions(array $options, $id, string $idKey, string $descKey): ?string
    {
        foreach ($options as $opt) {
            if (isset($opt[$idKey]) && $opt[$idKey] == $id) {
                return $opt[$descKey] ?? null;
            }
        }
        return null;
    }

    /**
     * Sinkronkan semua *Desc dari *Id+*Options di JSON pasien — defensive sebelum simpan.
     * Diperlukan karena dropdown Livewire hanya update Id, Desc bisa tetap nilai default lama.
     */
    private function syncOptionDescriptions(array &$pasien): void
    {
        $groups = [
            ['jenisKelamin', 'jenisKelaminId', 'jenisKelaminDesc', 'jenisKelaminOptions'],
            ['agama', 'agamaId', 'agamaDesc', 'agamaOptions'],
            ['statusPerkawinan', 'statusPerkawinanId', 'statusPerkawinanDesc', 'statusPerkawinanOptions'],
            ['pendidikan', 'pendidikanId', 'pendidikanDesc', 'pendidikanOptions'],
            ['pekerjaan', 'pekerjaanId', 'pekerjaanDesc', 'pekerjaanOptions'],
            ['golonganDarah', 'golonganDarahId', 'golonganDarahDesc', 'golonganDarahOptions'],
            ['status', 'statusId', 'statusDesc', 'statusOptions'],
        ];
        foreach ($groups as [$group, $idKey, $descKey, $optionsKey]) {
            $node = $pasien[$group] ?? null;
            if (!is_array($node) || !isset($node[$idKey])) {
                continue;
            }
            $desc = $this->lookupDescFromOptions($node[$optionsKey] ?? [], $node[$idKey], $idKey, $descKey);
            if ($desc !== null) {
                $pasien[$group][$descKey] = $desc;
            }
        }

        // hubunganDgnPasien — nested di pasien.hubungan
        $hub = $pasien['hubungan']['hubunganDgnPasien'] ?? null;
        if (is_array($hub) && isset($hub['hubunganDgnPasienId'])) {
            $desc = $this->lookupDescFromOptions(
                $hub['hubunganDgnPasienOptions'] ?? [],
                $hub['hubunganDgnPasienId'],
                'hubunganDgnPasienId',
                'hubunganDgnPasienDesc',
            );
            if ($desc !== null) {
                $pasien['hubungan']['hubunganDgnPasien']['hubunganDgnPasienDesc'] = $desc;
            }
        }
    }

    #[On('lov.selected.desa_identitas')]
    public function desa_identitas(string $target, array $payload): void
    {
        $this->dataPasien['pasien']['identitas']['desaId'] = $payload['des_id'] ?? '';
        $this->dataPasien['pasien']['identitas']['desaName'] = $payload['des_name'] ?? '';
        $this->dataPasien['pasien']['identitas']['kecamatanId'] = $payload['kec_id'] ?? '';
        $this->dataPasien['pasien']['identitas']['kecamatanName'] = $payload['kec_name'] ?? '';
        // Auto-fill kota & provinsi dari desa
        $this->dataPasien['pasien']['identitas']['kotaId'] = $payload['kab_id'] ?? '';
        $this->dataPasien['pasien']['identitas']['kotaName'] = $payload['kab_name'] ?? '';
        $this->dataPasien['pasien']['identitas']['propinsiId'] = $payload['prop_id'] ?? '';
        $this->dataPasien['pasien']['identitas']['propinsiName'] = $payload['prop_name'] ?? '';
        $this->incrementVersion('alamat_identitas');
    }

    #[On('lov.selected.desa_domisil')]
    public function desa_domisil(string $target, array $payload): void
    {
        $this->dataPasien['pasien']['domisil']['desaId'] = $payload['des_id'] ?? '';
        $this->dataPasien['pasien']['domisil']['desaName'] = $payload['des_name'] ?? '';
        $this->dataPasien['pasien']['domisil']['kecamatanId'] = $payload['kec_id'] ?? '';
        $this->dataPasien['pasien']['domisil']['kecamatanName'] = $payload['kec_name'] ?? '';
        // Auto-fill kota & provinsi dari desa
        $this->dataPasien['pasien']['domisil']['kotaId'] = $payload['kab_id'] ?? '';
        $this->dataPasien['pasien']['domisil']['kotaName'] = $payload['kab_name'] ?? '';
        $this->dataPasien['pasien']['domisil']['propinsiId'] = $payload['prop_id'] ?? '';
        $this->dataPasien['pasien']['domisil']['propinsiName'] = $payload['prop_name'] ?? '';
        $this->incrementVersion('alamat_domisil');
    }


    /**
     * Ambil IHS dari SATUSEHAT memakai isi form saat ini (belum tersimpan pun ikut). Aturan pengaman ada
     * di App\Support\IhsPasienSatuSehat: bayi ditolak, NIK + nama + tanggal lahir harus cocok, dan
     * pendaftaran baru hanya bila NIK belum terdaftar sama sekali.
     */
    public function UpdatepatientUuid(string $nik = ''): void
    {
        // Bisa mendaftarkan pasien baru ke SATUSEHAT → ikut hak form yang sedang dibuka.
        Gate::authorize($this->formMode === 'create' ? 'master.pasien.tambah' : 'master.pasien.ubah');

        $pasien = $this->dataPasien['pasien'] ?? [];
        $identitas = $pasien['identitas'] ?? [];
        $uuidLama = trim((string) ($identitas['patientUuid'] ?? ''));

        $hasil = (new IhsPasienSatuSehat())->cari([
            'regNo' => $this->regNo,
            'nama' => $pasien['regName'] ?? '',
            'tanggalLahir' => $this->formatDateToYmd($pasien['tglLahir'] ?? ''),
            'nik' => $nik,
            'nikIbu' => $pasien['bayi']['nikIbu'] ?? '',
            'urutanLahir' => $pasien['bayi']['urutanLahir'] ?? 0,
            'jenisKelamin' => match ((int) ($pasien['jenisKelamin']['jenisKelaminId'] ?? 0)) {
                1 => 'L',
                2 => 'P',
                default => '',
            },
            'telepon' => $pasien['kontak']['nomerTelponSelulerPasien'] ?? '',
            'bpjs' => $identitas['idbpjs'] ?? null,
            'alamat' => $identitas['alamat'] ?? '',
            'rt' => $identitas['rt'] ?? '',
            'rw' => $identitas['rw'] ?? '',
            'desaId' => $identitas['desaId'] ?? '',
            'statusNikah' => $this->mapMaritalStatusToSatusehat((int) ($pasien['statusPerkawinan']['statusPerkawinanId'] ?? 0)),
        ]);

        if (blank($hasil['ihs'])) {
            $tipe = $hasil['status'] === IhsPasienSatuSehat::GAGAL ? 'error' : 'warning';
            $this->dispatch('toast', type: $tipe, message: $hasil['pesan']);

            return;
        }

        if ($uuidLama !== '' && $uuidLama !== $hasil['ihs']) {
            $this->dispatch('toast', type: 'warning', message: "IHS tersimpan ({$uuidLama}) berbeda dengan hasil SATUSEHAT ({$hasil['ihs']}). Tidak diganti otomatis, periksa dulu.");

            return;
        }

        $this->dataPasien['pasien']['identitas']['patientUuid'] = $hasil['ihs'];
        $this->pasienUuid = $hasil['ihs'];
        $this->dispatch('toast', type: 'success', message: "{$hasil['pesan']} IHS: {$hasil['ihs']}. Tekan Simpan untuk menyimpan.");
    }

    /**
     * Cek peserta BPJS (VClaim) dari NIK di form, atau No Kartu bila NIK kosong, lalu bandingkan dengan
     * isi form. Tidak mengubah apa pun: perbedaan ditampilkan dan baru diterapkan lewat perbaruiDariBpjs()
     * setelah dikonfirmasi, dan baru tersimpan saat user menekan Simpan.
     */
    public function cekBpjs(): void
    {
        $identitas = $this->dataPasien['pasien']['identitas'] ?? [];
        $nik = trim((string) ($identitas['nik'] ?? ''));
        $noKartu = trim((string) ($identitas['idbpjs'] ?? ''));
        $this->reset(['pesertaBpjs', 'perbedaanBpjs']);

        $tanggal = Carbon::now()->format('Y-m-d');
        if (!preg_match('/^\d{16}$/', $nik) && !preg_match('/^\d{13}$/', $noKartu)) {
            $this->dispatch('toast', type: 'warning', message: 'Isi NIK 16 digit atau ID BPJS 13 digit dulu sebelum Cek BPJS.');
            return;
        }

        // VClaim yang sedang gangguan bisa melempar error dari dalam trait; cukup tampilkan pesan.
        try {
            $response = preg_match('/^\d{16}$/', $nik)
                ? $this->peserta_nik($nik, $tanggal)
                : $this->peserta_nomorkartu($noKartu, $tanggal);
            $content = $response->getOriginalContent();
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal menghubungi BPJS (VClaim). Coba lagi beberapa saat.');
            return;
        }

        if ((int) ($content['metadata']['code'] ?? 500) !== 200 || empty($content['response']['peserta'])) {
            $this->dispatch('toast', type: 'error', message: 'BPJS: ' . ($content['metadata']['message'] ?? 'data peserta tidak ditemukan.'));
            return;
        }

        $this->terimaPesertaBpjs($content['response']['peserta']);
    }

    /** Dipisah dari cekBpjs() supaya perbandingan bisa diuji tanpa memanggil VClaim. */
    public function terimaPesertaBpjs(array $peserta): void
    {
        $this->pesertaBpjs = [
            'nama' => mb_strtoupper(trim((string) ($peserta['nama'] ?? ''))),
            'nik' => trim((string) ($peserta['nik'] ?? '')),
            'noKartu' => trim((string) ($peserta['noKartu'] ?? '')),
            'tglLahir' => $this->tanggalBpjsKeForm((string) ($peserta['tglLahir'] ?? '')),
            'sex' => mb_strtoupper(trim((string) ($peserta['sex'] ?? ''))),
            'telepon' => trim((string) ($peserta['mr']['noTelepon'] ?? '')),
            'status' => (string) ($peserta['statusPeserta']['keterangan'] ?? '-'),
            'jenisPeserta' => (string) ($peserta['jenisPeserta']['keterangan'] ?? '-'),
            'hakKelas' => (string) ($peserta['hakKelas']['keterangan'] ?? '-'),
        ];
        $this->perbedaanBpjs = $this->bandingkanDenganBpjs();

        $jumlah = count($this->perbedaanBpjs);
        $this->dispatch(
            'toast',
            type: $jumlah === 0 ? 'success' : 'warning',
            message: $jumlah === 0
                ? 'Data pasien sama dengan BPJS (status peserta: ' . $this->pesertaBpjs['status'] . ').'
                : "Ada {$jumlah} data yang berbeda dengan BPJS. Periksa tabel perbandingan di bawah NIK.",
        );
    }

    /** Terapkan nilai BPJS ke form untuk semua perbedaan. Belum tersimpan sampai Simpan ditekan. */
    public function perbaruiDariBpjs(): void
    {
        if ($this->pesertaBpjs === [] || $this->perbedaanBpjs === []) {
            return;
        }

        foreach ($this->perbedaanBpjs as $perbedaan) {
            $nilai = $this->pesertaBpjs[$perbedaan['kunci']] ?? '';
            match ($perbedaan['kunci']) {
                'nama' => $this->dataPasien['pasien']['regName'] = $nilai,
                'nik' => $this->dataPasien['pasien']['identitas']['nik'] = $nilai,
                'noKartu' => $this->dataPasien['pasien']['identitas']['idbpjs'] = $nilai,
                'telepon' => $this->dataPasien['pasien']['kontak']['nomerTelponSelulerPasien'] = $nilai,
                'tglLahir' => $this->terapkanTanggalLahir($nilai),
                'sex' => $this->terapkanJenisKelamin($nilai),
            };
        }

        $jumlah = count($this->perbedaanBpjs);
        $this->perbedaanBpjs = $this->bandingkanDenganBpjs();
        $this->dispatch('toast', type: 'success', message: "{$jumlah} data diperbarui dari BPJS. Tekan Simpan untuk menyimpan.");
    }

    /** @return list<array{kunci: string, label: string, sirus: string, bpjs: string}> */
    private function bandingkanDenganBpjs(): array
    {
        $pasien = $this->dataPasien['pasien'] ?? [];
        $jenisKelaminId = (int) ($pasien['jenisKelamin']['jenisKelaminId'] ?? 0);

        $daftar = [
            ['kunci' => 'nama', 'label' => 'Nama', 'sirus' => mb_strtoupper(trim((string) ($pasien['regName'] ?? '')))],
            ['kunci' => 'tglLahir', 'label' => 'Tanggal Lahir', 'sirus' => trim((string) ($pasien['tglLahir'] ?? ''))],
            ['kunci' => 'sex', 'label' => 'Jenis Kelamin', 'sirus' => match ($jenisKelaminId) { 1 => 'L', 2 => 'P', default => '' }],
            ['kunci' => 'nik', 'label' => 'NIK', 'sirus' => trim((string) ($pasien['identitas']['nik'] ?? ''))],
            ['kunci' => 'noKartu', 'label' => 'ID BPJS', 'sirus' => trim((string) ($pasien['identitas']['idbpjs'] ?? ''))],
            ['kunci' => 'telepon', 'label' => 'No. HP', 'sirus' => trim((string) ($pasien['kontak']['nomerTelponSelulerPasien'] ?? ''))],
        ];

        $perbedaan = [];
        foreach ($daftar as $isian) {
            $nilaiBpjs = (string) ($this->pesertaBpjs[$isian['kunci']] ?? '');
            // BPJS kosong tidak dianggap beda: tidak ada yang bisa dipakai untuk memperbarui.
            if ($nilaiBpjs !== '' && $nilaiBpjs !== $isian['sirus']) {
                $perbedaan[] = [...$isian, 'bpjs' => $nilaiBpjs];
            }
        }

        return $perbedaan;
    }

    private function terapkanTanggalLahir(string $tanggal): void
    {
        $this->dataPasien['pasien']['tglLahir'] = $tanggal;
        $this->syncUmurFromTglLahir($tanggal);
    }

    /** BPJS hanya L/P. Id dan Desc diisi bersamaan (lihat skill master-pasien: Desc tak boleh tertinggal). */
    private function terapkanJenisKelamin(string $sex): void
    {
        $jenisKelaminId = match ($sex) { 'L' => 1, 'P' => 2, default => null };
        if ($jenisKelaminId === null) {
            return;
        }

        $this->dataPasien['pasien']['jenisKelamin']['jenisKelaminId'] = $jenisKelaminId;
        $this->dataPasien['pasien']['jenisKelamin']['jenisKelaminDesc'] = $jenisKelaminId === 1 ? 'Laki-laki' : 'Perempuan';
    }

    /** VClaim tglLahir "YYYY-MM-DD" → format form "dd/mm/yyyy". */
    private function tanggalBpjsKeForm(string $tanggal): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($tanggal), $bagian) ? "{$bagian[3]}/{$bagian[2]}/{$bagian[1]}" : '';
    }

    /**
     * Format tanggal dari dd/mm/yyyy ke yyyy-mm-dd
     */
    private function formatDateToYmd(?string $date): ?string
    {
        if (empty($date)) {
            return null;
        }

        try {
            $parts = explode('/', $date);
            if (count($parts) === 3) {
                return $parts[2] . '-' . $parts[1] . '-' . $parts[0];
            }
        } catch (\Exception $e) {
            return null;
        }

        return null;
    }

    /**
     * Map status perkawinan ID ke kode SATUSEHAT
     */
    private function mapMaritalStatusToSatusehat(int $statusId): string
    {
        return match ($statusId) {
            1 => 'S', // Belum Kawin -> Never Married
            2 => 'M', // Kawin -> Married
            3 => 'D', // Cerai Hidup -> Divorced
            4 => 'W', // Cerai Mati -> Widowed
            default => 'U', // Unknown
        };
    }
};

?>


<div>
    <x-modal name="master-pasien-actions" size="full" height="full" focusable>
        <x-dirty-modal-content
            name="master-pasien-actions"
            event="master.pasien.saved"
            label="Pasien"
            :wireKey="$this->renderKey('modal', [$formMode, $regNo])">

            {{-- HEADER --}}
            @php
                $judulModal = !empty($dataPasien['pasien']['regName'])
                    ? strtoupper($dataPasien['pasien']['regName'])
                        . (!empty($dataPasien['pasien']['jenisKelamin']['jenisKelaminDesc'])
                            ? ' / (' . $dataPasien['pasien']['jenisKelamin']['jenisKelaminDesc'] . ')'
                            : '')
                    : 'Pasien Baru';
            @endphp
            <x-modul-dokumen.header
                :judul="$judulModal"
                ikon="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                tutupAlpine="tryClose()">
                @if (!empty($dataPasien['pasien']['regName']))
                    No. RM {{ $dataPasien['pasien']['regNo'] ?? '-' }}
                    · Tgl Lahir: {{ $dataPasien['pasien']['tglLahir'] ?? '-' }}
                    @if (isset($dataPasien['pasien']['thn']))
                        ({{ $dataPasien['pasien']['thn'] ?? 0 }} th {{ $dataPasien['pasien']['bln'] ?? 0 }} bln {{ $dataPasien['pasien']['hari'] ?? 0 }} hr)
                    @endif
                    @if (!empty($dataPasien['pasien']['identitas']['alamat']))
                        · {{ $dataPasien['pasien']['identitas']['alamat'] }}
                    @endif
                @else
                    Lengkapi informasi pasien untuk kebutuhan aplikasi.
                @endif
                <x-slot:badge>
                    <x-badge :variant="$formMode === 'edit' ? 'warning' : 'success'">
                        {{ $formMode === 'edit' ? 'Mode: Edit' : 'Mode: Tambah' }}
                    </x-badge>
                </x-slot:badge>
            </x-modul-dokumen.header>


            {{-- BODY — bertab (pola EMR: Alpine, instan tanpa reload) --}}
            <div class="flex-1 px-4 py-4 overflow-y-auto bg-surface-soft dark:bg-gray-950/20" x-enter-chain>
                <div class="w-full mx-auto" x-data="{ activeTab: 'data-pasien' }">

                    {{-- TAB NAV --}}
                    <x-tabs variant="underline" class="mb-4">
                        <x-tab active-expr="activeTab === 'data-pasien'" x-on:click="activeTab = 'data-pasien'">Data Pasien</x-tab>
                        <x-tab active-expr="activeTab === 'identitas-alamat'" x-on:click="activeTab = 'identitas-alamat'">Identitas &amp; Alamat</x-tab>
                        <x-tab active-expr="activeTab === 'kontak-keluarga'" x-on:click="activeTab = 'kontak-keluarga'">Kontak &amp; Keluarga</x-tab>
                        @if ($formMode === 'edit' && !empty($regNo))
                            <x-tab active-expr="activeTab === 'rekam-medis'" x-on:click="activeTab = 'rekam-medis'">Rekam Medis</x-tab>
                            <x-tab active-expr="activeTab === 'status-kunci'" x-on:click="activeTab = 'status-kunci'">Status Kunci</x-tab>
                        @endif
                    </x-tabs>

                    {{-- TAB: DATA PASIEN --}}
                    <div x-show="activeTab === 'data-pasien'" x-cloak x-transition.opacity.duration.200ms class="space-y-4">
                        {{-- DATA DASAR PASIEN --}}
                        @include('pages.master.master-pasien.master-pasien-actions-data-dasar-pasien')

                        {{-- DATA SOSIAL --}}
                        @include('pages.master.master-pasien.master-pasien-actions-data-sosial')

                        {{-- DATA BUDAYA --}}
                        @include('pages.master.master-pasien.master-pasien-actions-data-budaya')
                    </div>

                    {{-- TAB: IDENTITAS & ALAMAT --}}
                    <div x-show="activeTab === 'identitas-alamat'" x-cloak x-transition.opacity.duration.200ms class="space-y-4">
                        {{-- IDENTITAS --}}
                        @include('pages.master.master-pasien.master-pasien-actions-identitas')

                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            {{-- ALAMAT IDENTITAS --}}
                            @include('pages.master.master-pasien.master-pasien-actions-alamat-identitas')

                            {{-- ALAMAT DOMISILI --}}
                            @include('pages.master.master-pasien.master-pasien-actions-alamat-domisili')
                        </div>
                    </div>

                    {{-- TAB: KONTAK & KELUARGA --}}
                    <div x-show="activeTab === 'kontak-keluarga'" x-cloak x-transition.opacity.duration.200ms>
                        <div class="grid items-start grid-cols-1 gap-2 lg:grid-cols-2">
                            @include('pages.master.master-pasien.master-pasien-actions-kontak')
                            @include('pages.master.master-pasien.master-pasien-actions-hubungan-keluarga')
                        </div>
                    </div>

                    {{-- TAB: REKAM MEDIS — komponen yang sama dgn EMR RJ/UGD/RI (level pasien/regNo):
                         riwayat kunjungan + filter + tombol Resume Medis. Hanya mode edit. --}}
                    @if ($formMode === 'edit' && !empty($regNo))
                        <div x-show="activeTab === 'rekam-medis'" x-cloak x-transition.opacity.duration.200ms>
                            <livewire:pages::components.rekam-medis.rekam-medis-display.rekam-medis-display
                                :regNo="$regNo"
                                wire:key="master-pasien-rekam-medis-display-{{ $regNo }}" />
                        </div>

                        {{-- TAB: STATUS KUNCI — rsmst_pasiens.lockstatus + tombol reset ke null --}}
                        <div x-show="activeTab === 'status-kunci'" x-cloak x-transition.opacity.duration.200ms>
                            @include('pages.master.master-pasien.master-pasien-actions-status-kunci')
                        </div>
                    @endif

                </div>
            </div>

            {{-- FOOTER --}}
            @include('pages.master.master-pasien.master-pasien-actions-footer')

        </x-dirty-modal-content>
    </x-modal>
</div>
