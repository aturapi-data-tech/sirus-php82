<?php

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Http\Traits\Concerns\WithRenderVersioningTrait;

/*
 * Resep Manual Rawat Inap — dokter menulis resep di kertas, pasien menebus ke apotek.
 *
 * Komponen ini HANYA membuat header transaksi apotek (imtxn_slshdrs, status 'A', rihdr_no terisi)
 * lalu membuka modal Administrasi Resep RI yang sudah ada untuk entri obat oleh petugas apotek.
 *
 * SENGAJA tidak menyentuh eresepHdr di datadaftarri_json: e-resep adalah dokumen dokter
 * (TTD dokter peresep). Petugas apotek yang menulis ke sana = menyalahi wewenang.
 * Akibatnya baris ini di Antrian Apotek RI tidak punya pasangan eresepHdr → tampil "Resep Manual",
 * tanpa Telaah (modal telaah membaca obat dari eresepHdr) & tanpa Cetak E-Resep.
 * Tagihannya tetap ikut kasir pulang RI karena dihitung dari imtxn_slshdrs.rihdr_no.
 *
 * Pemilihan pasien meniru Tambah Transaksi Kamar Operasi (daftar-kamar-operasi-tambah-actions),
 * hanya sumber Rawat Inap.
 */
new class extends Component {
    use WithRenderVersioningTrait;

    public array $renderVersions = [];
    protected array $renderAreas = ['ri-resep-manual-modal'];

    public string $searchPasien = '';
    public ?int $riHdrNo = null;
    public array $pasienTerpilih = [];
    public ?string $drId = null;

    public function mount(): void
    {
        $this->registerAreas($this->renderAreas);
    }

    #[On('ri-resep-manual.open')]
    #[Authorize('ri-resep.antrian.tambah')]
    public function open(): void
    {
        $this->resetForm();
        $this->incrementVersion('ri-resep-manual-modal');
        $this->dispatch('open-modal', name: 'ri-resep-manual');
    }

    public function closeModal(): void
    {
        $this->dispatch('close-modal', name: 'ri-resep-manual');
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset(['searchPasien', 'riHdrNo', 'pasienTerpilih', 'drId']);
        $this->resetValidation();
        unset($this->kandidatPasien);
    }

    /* -------------------------
     | Langkah 1 — pilih pasien RI yang masih dirawat
     * ------------------------- */
    #[Computed]
    public function kandidatPasien()
    {
        $query = DB::table('rstxn_rihdrs as h')
            ->join('rsmst_pasiens as p', 'p.reg_no', '=', 'h.reg_no')
            ->leftJoin('rsmst_rooms as r', 'r.room_id', '=', 'h.room_id')
            ->leftJoin('rsmst_doctors as d', 'd.dr_id', '=', 'h.dr_id')
            ->select(['h.rihdr_no', 'h.reg_no', 'p.reg_name', 'p.sex', DB::raw("to_char(p.birth_date,'dd/mm/yyyy') as birth_date"), 'p.address', 'h.dr_id', 'd.dr_name', 'r.room_name', DB::raw("to_char(h.entry_date,'dd/mm/yyyy hh24:mi') as masuk_date")])
            ->whereRaw("NVL(h.ri_status,'I') = 'I'")
            ->orderByDesc('h.rihdr_no');

        $keyword = trim($this->searchPasien);
        if ($keyword !== '' && mb_strlen($keyword) >= 2) {
            $upper = mb_strtoupper($keyword);
            $query->where(function ($subQuery) use ($keyword, $upper) {
                if (ctype_digit($keyword)) {
                    $subQuery->orWhere('h.rihdr_no', 'like', "%{$keyword}%");
                }
                $subQuery->orWhere(DB::raw('UPPER(p.reg_name)'), 'like', "%{$upper}%")->orWhere(DB::raw('UPPER(h.reg_no)'), 'like', "%{$upper}%");
            });
        }

        return $query->limit(25)->get();
    }

    public function pilihPasien(int $riHdrNo): void
    {
        $pasien = $this->kandidatPasien->firstWhere('rihdr_no', $riHdrNo);

        if (!$pasien) {
            $this->dispatch('toast', type: 'error', message: 'Pasien rawat inap tidak ditemukan atau sudah pulang.');
            return;
        }

        $this->riHdrNo = $riHdrNo;
        $this->pasienTerpilih = (array) $pasien;
        // Dokter usulan = DPJP rawat inap; petugas boleh mengganti sesuai nama di kertas resep.
        $this->drId = $pasien->dr_id ?: null;
        $this->resetValidation();
    }

    public function batalPilihPasien(): void
    {
        $this->reset(['riHdrNo', 'pasienTerpilih', 'drId']);
    }

    #[On('lov.selected.ri-resep-manual-dokter')]
    public function onDokterSelected(?array $payload): void
    {
        $this->drId = ($payload['dr_id'] ?? '') !== '' ? (string) $payload['dr_id'] : null;
        $this->resetValidation('drId');
    }

    #[On('lov.cleared.ri-resep-manual-dokter')]
    public function onDokterCleared(): void
    {
        $this->drId = null;
    }

    /* -------------------------
     | Validasi
     * ------------------------- */
    protected function rules(): array
    {
        return [
            'riHdrNo' => 'required|integer',
            'drId' => 'required|exists:rsmst_doctors,dr_id',
        ];
    }

    protected function messages(): array
    {
        return [
            'riHdrNo.required' => ':attribute wajib dipilih.',
            'riHdrNo.integer' => ':attribute harus angka bulat.',
            'drId.required' => ':attribute wajib dipilih.',
            'drId.exists' => 'Dokter tidak ditemukan di master.',
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'riHdrNo' => 'Pasien rawat inap',
            'drId' => 'Dokter penulis resep',
        ];
    }

    /* -------------------------
     | Simpan header → buka Administrasi
     * ------------------------- */
    #[Authorize('ri-resep.antrian.tambah')]
    public function simpan(): void
    {
        $this->validate();

        try {
            $slsNo = DB::transaction(function () {
                $riHdr = DB::table('rstxn_rihdrs')->where('rihdr_no', $this->riHdrNo)->lockForUpdate()->first();
                if (!$riHdr || strtoupper($riHdr->ri_status ?? 'I') !== 'I') {
                    throw new \RuntimeException('Pasien sudah tidak dirawat — resep manual tidak dapat ditambahkan.');
                }

                $sekarang = Carbon::now(config('app.timezone'));
                $shift = DB::table('rstxn_shiftctls')
                    ->select('shift')
                    ->whereRaw("'" . $sekarang->format('H:i:s') . "' between shift_start and shift_end")
                    ->value('shift') ?? 1;

                // Nomor sama polanya dengan kirim e-resep dokter (eresep-ri sendToApotek).
                $slsNoBaru = DB::table('imtxn_slshdrs')->select(DB::raw('nvl(max(sls_no)+1,1) as max_sls_no'))->first()->max_sls_no;

                DB::table('imtxn_slshdrs')->insert([
                    'sls_no' => $slsNoBaru,
                    'sls_date' => DB::raw('sysdate'),
                    'status' => 'A',
                    'dr_id' => $this->drId,
                    'reg_no' => $riHdr->reg_no,
                    'shift' => $shift,
                    'rihdr_no' => $riHdr->rihdr_no,
                    'emp_id' => auth()->user()->emp_id ?? '1',
                    'acte_price' => 3000,
                    'waktu_masuk_pelayanan' => DB::raw('sysdate'),
                ]);

                return (int) $slsNoBaru;
            });
        } catch (\RuntimeException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Gagal membuat resep manual: ' . $e->getMessage());
            return;
        }

        $this->dispatch('toast', type: 'success', message: 'Resep manual dibuat — lanjut entri obat.');
        $this->closeModal();
        $this->dispatch('ri-resep-refresh-after-antrian.saved');
        $this->dispatch('ri-resep-administrasi.open', slsNo: $slsNo, tab: 'obat');
    }
};
?>

<div>
    <x-modal name="ri-resep-manual" size="full" height="full" focusable>
        <div class="flex flex-col min-h-full" wire:key="{{ $this->renderKey('ri-resep-manual-modal', [$riHdrNo ?: 'kosong']) }}">

            {{-- HEADER --}}
            <x-modul-dokumen.header judul="Tambah Resep Manual Rawat Inap" ikon="M12 4v16m8-8H4" jalur="RI">
                Pilih pasien rawat inap, lalu dokter penulis resep
            </x-modul-dokumen.header>

            {{-- BODY — flex-1; footer saudaranya, sticky di dasar (docs/modul-dokumen-ri-pattern.md §2a) --}}
            <div class="flex-1 px-6 py-5 bg-surface-soft dark:bg-gray-950/20">
                <div class="w-full space-y-5">

                    @if (empty($pasienTerpilih))
                        {{-- LANGKAH 1 — pilih pasien --}}
                        <div>
                            <x-input-label value="Cari Pasien Rawat Inap Aktif" />
                            <x-text-input type="text" wire:model.live.debounce.300ms="searchPasien" class="block w-full mt-1"
                                placeholder="Ketik No Inap / No RM / Nama pasien..." />
                            <p class="mt-1 text-xs text-muted">Hanya pasien berstatus Dirawat yang bisa dipilih.</p>
                            <x-input-error :messages="$errors->get('riHdrNo')" class="mt-1" />
                        </div>

                        <div class="overflow-hidden border rounded-xl border-hairline dark:border-gray-700">
                            <div>
                                <table class="w-full text-sm text-left">
                                    <thead class="sticky top-0 text-xs font-semibold tracking-wide uppercase text-muted bg-surface-soft dark:bg-gray-800">
                                        <tr>
                                            <th class="px-4 py-2">No Inap</th>
                                            <th class="px-4 py-2">Pasien</th>
                                            <th class="px-4 py-2">Kamar</th>
                                            <th class="px-4 py-2">DPJP</th>
                                            <th class="px-4 py-2 text-center">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-hairline-soft dark:divide-gray-800">
                                        @forelse ($this->kandidatPasien as $pasien)
                                            <tr wire:key="ri-resep-manual-kandidat-{{ $pasien->rihdr_no }}" class="hover:bg-surface-soft dark:hover:bg-gray-800/40">
                                                <td class="px-4 py-2 font-mono text-muted">{{ $pasien->rihdr_no }}</td>
                                                <td class="px-4 py-2">
                                                    <x-list.identitas-pasien :regNo="$pasien->reg_no" :nama="$pasien->reg_name" :sex="$pasien->sex" :tglLahir="$pasien->birth_date" :alamat="$pasien->address" :collapseUmur="false" />
                                                </td>
                                                <td class="px-4 py-2 text-ink dark:text-gray-200">{{ $pasien->room_name ?? '-' }}</td>
                                                <td class="px-4 py-2 text-ink dark:text-gray-200">{{ $pasien->dr_name ?? '-' }}</td>
                                                <td class="px-4 py-2 text-center">
                                                    <x-primary-button type="button" wire:click="pilihPasien({{ $pasien->rihdr_no }})">
                                                        <x-ikon nama="setujui" />
                                                        Pilih
                                                    </x-primary-button>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5" class="px-4 py-8 text-center text-muted-soft">
                                                    Tidak ada pasien rawat inap aktif yang cocok
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @else
                        {{-- LANGKAH 2 — dokter --}}
                        <div class="p-4 border rounded-xl border-hairline dark:border-gray-700 bg-surface-soft dark:bg-gray-800/40">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <x-list.identitas-pasien :regNo="$pasienTerpilih['reg_no'] ?? null" :nama="$pasienTerpilih['reg_name'] ?? null" :sex="$pasienTerpilih['sex'] ?? null" :tglLahir="$pasienTerpilih['birth_date'] ?? null" :alamat="$pasienTerpilih['address'] ?? null" :collapseUmur="false" />
                                    <div class="mt-2 text-sm">
                                        <span class="text-muted">No Inap:</span>
                                        <span class="ml-1 font-mono text-ink dark:text-gray-200">{{ $pasienTerpilih['rihdr_no'] ?? '-' }}</span>
                                        <span class="ml-3 text-muted">Kamar:</span>
                                        <span class="ml-1 text-ink dark:text-gray-200">{{ $pasienTerpilih['room_name'] ?? '-' }}</span>
                                        <x-badge variant="gray" class="ml-3">Rawat Inap</x-badge>
                                    </div>
                                </div>
                                <x-secondary-button type="button" wire:click="batalPilihPasien" class="text-xs whitespace-nowrap">
                                    <x-ikon nama="ubah" ukuran="w-3.5 h-3.5" />
                                    Ganti Pasien
                                </x-secondary-button>
                            </div>
                        </div>

                        <div class="max-w-xl">
                            <livewire:lov.dokter.lov-dokter target="ri-resep-manual-dokter" label="Dokter Penulis Resep"
                                placeholder="Ketik kode/nama dokter..." :initialDrId="$drId"
                                wire:key="ri-resep-manual-lov-dokter-{{ $riHdrNo }}" />
                            <p class="mt-1 text-xs italic text-amber-700 dark:text-amber-400">Usulan = DPJP rawat inap. Ganti bila resep ditulis dokter lain.</p>
                            <x-input-error :messages="$errors->get('drId')" class="mt-1" />
                        </div>

                        <div class="p-3 text-xs border rounded-xl border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-200">
                            Resep manual dibuat dengan status <span class="font-semibold">Antrian</span> tanpa obat.
                            Setelah tersimpan, layar Administrasi terbuka di tab Obat — entri obat sesuai kertas resep.
                            E-resep dokter tidak diubah, jadi resep ini tidak memiliki Telaah dan Cetak E-Resep.
                        </div>
                    @endif

                </div>
            </div>

            {{-- FOOTER — layar formulir pakai x-modul-dokumen.footer; layar daftar pasien bergaya sama
                 (mode daftar komponen berisi teks "Isi Formulir Baru" yang tak berlaku di sini). --}}
            @if (!empty($pasienTerpilih))
                <x-modul-dokumen.footer :formulir="true" kembali="batalPilihPasien" simpan="simpan"
                    labelSimpan="Simpan & Lanjut Entri Obat">
                    Setelah tersimpan, layar Administrasi terbuka untuk entri obat.
                </x-modul-dokumen.footer>
            @else
                <div class="sticky bottom-0 z-10 px-6 py-4 border-t bg-canvas border-hairline dark:bg-gray-900 dark:border-gray-700">
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <p class="flex items-center gap-1.5 mr-auto text-sm text-muted dark:text-gray-400">
                            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                            <span>Pilih pasien rawat inap yang menebus resep kertas dokter.</span>
                        </p>
                        <x-secondary-button type="button" wire:click="closeModal"><x-ikon nama="batal" ukuran="w-5 h-5" /> Tutup</x-secondary-button>
                    </div>
                </div>
            @endif

        </div>
    </x-modal>
</div>
