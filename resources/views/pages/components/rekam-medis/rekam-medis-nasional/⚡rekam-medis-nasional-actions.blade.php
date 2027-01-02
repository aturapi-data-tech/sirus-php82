<?php

/**
 * Rekam Medis Nasional — pintu masuk SATUSEHAT RME (SSRME) v2 dari footer EMR
 * RJ / UGD / RI. Satu komponen untuk tiga jalur; dipasang sekali di luar modal
 * EMR dan dibuka lewat event `rekam-medis-nasional.open` { jalur, nomor }.
 * Rujukan Masuk (pasien belum punya kunjungan di sini) memakai
 * `rekam-medis-nasional.open-ihs` { pasienIhs, namaPasien }.
 *
 * Alur (Petunjuk Teknis SSRME v2.0, 1 Sep 2026):
 *   1. "Buka Rekam Medis Nasional" → POST ssrme/v2/ntl/shl.
 *      Sukses → shlinkUrl dibuka di tab baru.
 *      403 CONSENT_REQUIRED → langkah persetujuan ditampilkan.
 *   2. Persetujuan pasien → POST ssrme/v2/ntl/chl → verificationUrl: halaman
 *      tempat petugas memasukkan KODE AKSES dari SATUSEHAT Mobile pasien.
 *      Akses darurat (type_medical_summary EMERGENCY) → form alasan + pengantar/wali
 *      di halaman yang sama, tanpa persetujuan pasien.
 *   3. Setelah persetujuan tercatat, langkah 1 diulang.
 *
 * Persetujuan melekat ke pasien + DOKTER; dokter yang dipakai = USER LOGIN ber-role
 * Dokter (users.myuser_code = rsmst_doctors.dr_id), karena dialah yang membuka
 * SHLink. User non-dokter ditolak. IHS dokter selalu dibaca ulang di server dari
 * auth — properti publik $dokterIhs hanya untuk tampilan (bisa diubah klien).
 * Ini hanya MELIHAT riwayat faskes lain — rekam medis RS sendiri tetap di siRUS.
 * Tautan tidak disimpan di DB (URL sensitif menurut juknis).
 */

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Http\Traits\SATUSEHAT\SatuSehatTrait;
use App\Http\Traits\SATUSEHAT\RekamMedisNasionalTrait;

new class extends Component {
    use SatuSehatTrait, RekamMedisNasionalTrait, MasterPasienTrait;

    public string $jalur = '';
    public string $nomorKunjungan = '';

    public string $namaPasien = '';
    public string $regNo = '';
    public string $pasienIhs = '';
    public string $namaDokter = '';
    public string $dokterIhs = '';

    /** Jalur Rujukan Masuk: semua pasien di master RS yang memakai IHS ini; null = gagal diperiksa. */
    #[Locked]
    public ?array $pasienLokalList = [];

    /** Diisi setelah SHLink/CHLink berhasil — tidak disimpan di mana pun. */
    public string $tautanRekamMedis = '';
    public string $tautanPersetujuan = '';
    public bool $persetujuanDarurat = false;
    public bool $perluPersetujuan = false;
    public string $pesan = '';

    #[On('rekam-medis-nasional.open')]
    #[Authorize('pintu.rekam-medis-nasional.open')]
    public function open(string $jalur, $nomor): void
    {
        $this->reset();

        // Whitelist: jalur di luar dugaan tidak boleh jatuh ke tabel mana pun.
        $sumberKunjungan = [
            'RJ' => ['rstxn_rjhdrs', 'rj_no'],
            'UGD' => ['rstxn_ugdhdrs', 'rj_no'],
            'RI' => ['rstxn_rihdrs', 'rihdr_no'],
        ];
        if (!isset($sumberKunjungan[$jalur])) {
            $this->dispatch('toast', type: 'error', message: 'Jalur kunjungan tidak dikenal.');
            return;
        }
        [$tabel, $kolomNomor] = $sumberKunjungan[$jalur];

        $dokter = $this->dokterLogin();
        if ($dokter === null) {
            $this->dispatch('toast', type: 'error', message: 'Akses Rekam Medis Nasional hanya untuk user ber-role Dokter.');
            return;
        }

        $kunjungan = DB::table($tabel)->select('reg_no')->where($kolomNomor, $nomor)->first();
        if (!$kunjungan) {
            $this->dispatch('toast', type: 'error', message: 'Data kunjungan tidak ditemukan.');
            return;
        }

        $pasien = DB::table('rsmst_pasiens')->select('reg_name', 'patient_uuid')->where('reg_no', $kunjungan->reg_no)->first();

        $this->jalur = $jalur;
        $this->nomorKunjungan = (string) $nomor;
        $this->regNo = (string) $kunjungan->reg_no;
        $this->namaPasien = (string) ($pasien->reg_name ?? '');
        $this->pasienIhs = trim((string) ($pasien->patient_uuid ?? ''));
        $this->namaDokter = $dokter['nama'];
        $this->dokterIhs = $dokter['ihs'];

        $this->dispatch('open-modal', name: 'rekam-medis-nasional');
    }

    /**
     * Pasien yang BELUM punya kunjungan di sini (Rujukan Masuk): cukup IHS dari permintaan rujukan.
     * Nama tidak selalu disertakan perujuk → dicari di master pasien lewat IHS; tetap tak ada = dikirim kosong,
     * SATUSEHAT yang memutuskan.
     *
     * No. RM dan nama dari master hanya dipakai bila IHS dipegang tepat satu No. RM: pada IHS ganda,
     * mengambil salah satunya berarti bisa mengirim nama orang lain ke SATUSEHAT.
     */
    #[On('rekam-medis-nasional.open-ihs')]
    #[Authorize('pintu.rekam-medis-nasional.open')]
    public function openDariIhs(string $pasienIhs, string $namaPasien = ''): void
    {
        $this->reset();

        $dokter = $this->dokterLogin();
        if ($dokter === null) {
            $this->dispatch('toast', type: 'error', message: 'Akses Rekam Medis Nasional hanya untuk user ber-role Dokter.');
            return;
        }

        $pasienIhs = trim($pasienIhs);
        if ($pasienIhs === '') {
            $this->dispatch('toast', type: 'error', message: 'No. IHS pasien tidak ada di permintaan rujukan ini.');
            return;
        }

        $pasienLokalPerIhs = $this->findPasienLokalPerIhs([$pasienIhs]);
        $this->pasienLokalList = $pasienLokalPerIhs === null ? null : ($pasienLokalPerIhs[$pasienIhs] ?? []);
        $pasienLokal = count($this->pasienLokalList ?? []) === 1 ? $this->pasienLokalList[0] : ['regNo' => '', 'regName' => ''];

        $this->regNo = $pasienLokal['regNo'];
        $this->namaPasien = trim($namaPasien) !== '' ? trim($namaPasien) : $pasienLokal['regName'];
        $this->pasienIhs = $pasienIhs;
        $this->namaDokter = $dokter['nama'];
        $this->dokterIhs = $dokter['ihs'];

        $this->dispatch('open-modal', name: 'rekam-medis-nasional');
    }

    /**
     * Dokter = user login ber-role Dokter; null bila bukan dokter.
     * Baris rsmst_doctors bisa tak ada (myuser_code belum dipetakan) → IHS kosong,
     * ditangkap prasyaratKurang().
     */
    private function dokterLogin(): ?array
    {
        $user = auth()->user();
        if (!$user || !$user->hasRole('Dokter')) {
            return null;
        }

        $kode = trim((string) ($user->myuser_code ?? ''));
        $baris = $kode !== '' ? DB::table('rsmst_doctors')->select('dr_name', 'dr_uuid')->where('dr_id', $kode)->first() : null;

        return [
            'nama' => (string) ($baris->dr_name ?? $user->myuser_name ?? ''),
            'ihs' => trim((string) ($baris->dr_uuid ?? '')),
        ];
    }

    public function prasyaratKurang(): array
    {
        $kurang = [];
        if ($this->pasienIhs === '') {
            $kurang[] = 'IHS pasien belum ada (kirim/cari Patient SATUSEHAT dulu di Master Pasien)';
        }
        if ($this->dokterIhs === '') {
            $kurang[] = 'IHS dokter (user login) belum ada (isi dr_uuid di Master Dokter untuk kode user ini)';
        }

        return $kurang;
    }

    private function identitas(): array
    {
        $dokter = $this->dokterLogin() ?? ['nama' => '', 'ihs' => ''];

        return [
            'patient_id' => $this->pasienIhs,
            'patient_name' => $this->namaPasien,
            'practitioner_id' => $dokter['ihs'],
            'practitioner_name' => $dokter['nama'],
        ];
    }

    public function bukaRekamMedis(): void
    {
        $this->tautanRekamMedis = '';
        if ($this->dokterLogin() === null) {
            $this->dispatch('toast', type: 'error', message: 'Akses Rekam Medis Nasional hanya untuk user ber-role Dokter.');
            return;
        }
        if (!empty($this->prasyaratKurang())) {
            $this->dispatch('toast', type: 'error', message: 'Data belum siap: ' . implode('; ', $this->prasyaratKurang()) . '.');
            return;
        }

        $hasil = $this->rekamMedisNasionalBukaTautan($this->identitas());

        if ($hasil['ok'] && !empty($hasil['data']['shlinkUrl'])) {
            $this->tautanRekamMedis = (string) $hasil['data']['shlinkUrl'];
            $this->perluPersetujuan = false;
            $this->pesan = !empty($hasil['data']['partial'])
                ? 'Sebagian data tidak berhasil dihimpun SATUSEHAT — riwayat mungkin belum lengkap.'
                : '';
            // Dibuka langsung; bila diblokir popup blocker, tombol tautan tetap tersedia.
            $this->js('window.open(' . json_encode($this->tautanRekamMedis) . ', "_blank", "noopener")');
            return;
        }

        if ($hasil['kodeError'] === 'CONSENT_REQUIRED' || $hasil['code'] === 403) {
            $this->perluPersetujuan = true;
            $this->pesan = 'Pasien belum memberi persetujuan untuk dokter ini. Minta persetujuan dulu.';
            return;
        }

        $this->pesan = '';
        $this->dispatch('toast', type: 'error', message: 'Gagal membuka rekam medis nasional [' . $hasil['code'] . '] ' . $hasil['pesan']);
    }

    public function mintaPersetujuan(bool $darurat = false): void
    {
        $this->tautanPersetujuan = '';
        if ($this->dokterLogin() === null) {
            $this->dispatch('toast', type: 'error', message: 'Akses Rekam Medis Nasional hanya untuk user ber-role Dokter.');
            return;
        }
        if (!empty($this->prasyaratKurang())) {
            $this->dispatch('toast', type: 'error', message: 'Data belum siap: ' . implode('; ', $this->prasyaratKurang()) . '.');
            return;
        }

        $hasil = $this->rekamMedisNasionalMintaPersetujuan($this->identitas(), $darurat);
        if (!$hasil['ok'] || empty($hasil['data']['verificationUrl'])) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuat halaman persetujuan [' . $hasil['code'] . '] ' . $hasil['pesan']);
            return;
        }

        $this->tautanPersetujuan = (string) $hasil['data']['verificationUrl'];
        $this->persetujuanDarurat = $darurat;
        $this->perluPersetujuan = true;
        $this->js('window.open(' . json_encode($this->tautanPersetujuan) . ', "_blank", "noopener")');
    }

    public function closeModal(): void
    {
        $this->reset();
        $this->dispatch('close-modal', name: 'rekam-medis-nasional');
    }
};
?>
<div>
    <x-modal name="rekam-medis-nasional" size="2xl" focusable>
        <x-modul-dokumen.header judul="Rekam Medis Nasional" :jalur="$jalur ?: null"
            ikon="M21 12a9 9 0 11-18 0 9 9 0 0118 0zM3.6 9h16.8M3.6 15h16.8M12 3a15 15 0 010 18M12 3a15 15 0 000 18">
            Riwayat pasien dari faskes lain di SATUSEHAT
        </x-modul-dokumen.header>

        <div class="p-6 space-y-4">
            <p class="text-sm text-muted dark:text-gray-400">Rekam medis RS sendiri tetap dibuka di siRUS.</p>

            <dl class="grid grid-cols-1 gap-3 p-3 text-sm border rounded-lg sm:grid-cols-2 bg-surface-soft border-hairline dark:bg-gray-800/40 dark:border-gray-700">
                <div>
                    <dt class="text-xs text-muted dark:text-gray-400">Pasien</dt>
                    <dd class="font-medium text-ink dark:text-gray-100">{{ $namaPasien ?: '-' }} <span class="font-normal text-muted dark:text-gray-400">({{ $regNo ?: 'No. RM belum diketahui' }})</span></dd>
                    @if ($pasienLokalList === null)
                        <dd class="my-1"><x-badge variant="gray">No. RM belum dapat diperiksa</x-badge></dd>
                    @elseif (count($pasienLokalList) > 1)
                        <dd class="my-1">
                            <x-badge variant="danger">IHS dipakai {{ count($pasienLokalList) }} No. RM</x-badge>
                            <span class="block mt-1 text-sm text-body dark:text-gray-200">No. RM {{ implode(', ', array_column($pasienLokalList, 'regNo')) }}.</span>
                        </dd>
                    @endif
                    <dd class="text-xs {{ $pasienIhs ? 'text-body dark:text-gray-300' : 'text-error-deep dark:text-red-300' }}">IHS: <span class="font-mono">{{ $pasienIhs ?: 'belum ada' }}</span></dd>
                </div>
                <div>
                    <dt class="text-xs text-muted dark:text-gray-400">Dokter (user login)</dt>
                    <dd class="font-medium text-ink dark:text-gray-100">{{ $namaDokter ?: '-' }}</dd>
                    <dd class="text-xs {{ $dokterIhs ? 'text-body dark:text-gray-300' : 'text-error-deep dark:text-red-300' }}">IHS: <span class="font-mono">{{ $dokterIhs ?: 'belum ada' }}</span></dd>
                </div>
            </dl>

            @if (!empty($this->prasyaratKurang()))
                <div class="p-3 text-sm border rounded-lg bg-error-tint text-error-deep border-error/30 dark:bg-red-900/20 dark:text-red-300 dark:border-red-800">
                    <p class="font-medium">Belum bisa dibuka:</p>
                    <ul class="ml-5 list-disc">
                        @foreach ($this->prasyaratKurang() as $kekurangan)
                            <li>{{ $kekurangan }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($pesan !== '')
                <div class="p-3 text-sm border rounded-lg bg-warning-tint text-warning-deep border-warning/30 dark:bg-amber-900/20 dark:text-amber-200 dark:border-amber-800">
                    {{ $pesan }}
                </div>
            @endif

            {{-- Langkah 1 — buka --}}
            <div class="flex flex-wrap items-center gap-3">
                <x-primary-button type="button" wire:click="bukaRekamMedis" wire:loading.attr="disabled" wire:target="bukaRekamMedis"
                    :disabled="!empty($this->prasyaratKurang())">
                    <span wire:loading.remove wire:target="bukaRekamMedis" class="inline-flex items-center gap-2"><x-ikon nama="dokumen" /> Buka Rekam Medis Nasional</span>
                    <span wire:loading wire:target="bukaRekamMedis" class="flex items-center gap-1"><x-loading /> Memuat...</span>
                </x-primary-button>
                @if ($tautanRekamMedis !== '')
                    <a href="{{ $tautanRekamMedis }}" target="_blank" rel="noopener noreferrer"
                        class="text-sm font-medium text-brand-green hover:underline dark:text-brand-lime">Tab tidak terbuka? Klik di sini</a>
                @endif
            </div>

            {{-- Langkah 2 — persetujuan (muncul bila SATUSEHAT meminta) --}}
            @if ($perluPersetujuan)
                <div class="p-4 space-y-3 border rounded-lg border-hairline dark:border-gray-700">
                    <p class="text-sm font-semibold text-ink dark:text-gray-100">Persetujuan akses</p>
                    <ol class="ml-5 space-y-1 text-sm list-decimal text-body dark:text-gray-300">
                        <li><b>Biasa:</b> minta pasien membuat kode akses di aplikasi SATUSEHAT Mobile, lalu masukkan kode itu di halaman persetujuan.</li>
                        <li><b>Darurat:</b> hanya bila kondisi pasien darurat — isi alasan dan data pengantar/wali di halaman persetujuan, tanpa kode akses pasien.</li>
                        <li>Setelah persetujuan tercatat, tekan lagi <b>Buka Rekam Medis Nasional</b>.</li>
                    </ol>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-secondary-button type="button" wire:click="mintaPersetujuan(false)" wire:loading.attr="disabled" wire:target="mintaPersetujuan">
                            <x-ikon nama="setujui" />
                            Persetujuan Pasien (Kode Akses)
                        </x-secondary-button>
                        <x-confirm-button variant="danger-soft" action="mintaPersetujuan(true)" title="Akses Darurat"
                            message="Akses darurat membuka rekam medis nasional TANPA persetujuan pasien dan tercatat sebagai akses darurat. Lanjutkan hanya bila kondisi pasien benar-benar darurat."
                            confirmText="Ya, darurat">
                            <x-ikon nama="buka-kunci" />
                            Akses Darurat
                        </x-confirm-button>
                    </div>
                    @if ($tautanPersetujuan !== '')
                        <a href="{{ $tautanPersetujuan }}" target="_blank" rel="noopener noreferrer"
                            class="inline-block text-sm font-medium text-brand-green hover:underline dark:text-brand-lime">
                            Buka halaman {{ $persetujuanDarurat ? 'akses darurat' : 'persetujuan pasien' }}
                        </a>
                    @endif
                </div>
            @endif
        </div>

        <div class="flex justify-end gap-2 px-6 py-3 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
            <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" /> Tutup</x-secondary-button>
        </div>
    </x-modal>
</div>
