<?php
// ╔══════════════════════════════════════════════════════════════════════╗
// ║  KELOLA KAMAR: APLICARES · SIRS · SATUSEHAT                        ║
// ║  master-kamar/kelola-kamar/⚡kelola-kamar.blade.php                 ║
// ╚══════════════════════════════════════════════════════════════════════╝
//
// ┌─────────────────────────────────────────────────────────────────────┐
// │  APA ITU APLICARES & SIRS?                                         │
// ├─────────────────────────────────────────────────────────────────────┤
// │                                                                     │
// │  1. APLICARES (Aplikasi Komunikasi Antar Rumah Sakit)               │
// │     Sistem milik BPJS Kesehatan untuk mengelola ketersediaan        │
// │     tempat tidur RS secara real-time. RS wajib mendaftarkan         │
// │     setiap kamar + kode kelas agar BPJS bisa memonitor             │
// │     ketersediaan bed untuk pasien rujukan.                          │
// │     API Trait: AplicaresTrait                                       │
// │                                                                     │
// │  2. SIRS (Sistem Informasi Rumah Sakit) Kemenkes                    │
// │     Sistem milik Kementerian Kesehatan RI untuk pelaporan           │
// │     data tempat tidur RS. Setiap kamar didaftarkan dengan           │
// │     tipe TT (id_tt) agar masuk pelaporan nasional.                  │
// │     API Trait: SirsTrait                                            │
// │                                                                     │
// └─────────────────────────────────────────────────────────────────────┘
//
// ┌─────────────────────────────────────────────────────────────────────┐
// │  STRUKTUR FOLDER kelola-kamar/                                       │
// ├─────────────────────────────────────────────────────────────────────┤
// │                                                                     │
// │  ⚡kelola-kamar.blade.php  ← FILE INI (cangkang)                     │
// │     Modal "kelola-aplicares-sirs": header + bar tab saja.           │
// │     Isi tab dipasang setelah modal pertama kali dibuka.             │
// │                                                                     │
// │  aplicares/⚡tab-aplicares.blade.php  tab BPJS Aplicares            │
// │  sirs/⚡tab-sirs.blade.php            tab SIRS Kemenkes             │
// │     masing-masing: status, Pemetaan dua arah, Sinkronkan dari      │
// │     Master Kamar (rencana → jalankan), Data Terdaftar online       │
// │  satusehat/⚡tab-satusehat.blade.php  tab Location SATUSEHAT        │
// │     tarik Location + Pemetaan dua arah + Nonaktifkan/Aktifkan      │
// │                                                                     │
// │  pemetaan-kamar.blade.php                                           │
// │     Shared partial — tabel pemetaan (App\Support\Kamar\PemetaanKamar).    │
// │                                                                     │
// │  rencana-sinkron.blade.php                                          │
// │     Shared partial — Sinkronkan dari Master Kamar (Aplicares, SIRS):│
// │     Susun Rencana → centang → Jalankan (App\Support\Kamar\...).    │
// │                                                                     │
// └─────────────────────────────────────────────────────────────────────┘
//
// ┌─────────────────────────────────────────────────────────────────────┐
// │  CARA KERJA                                                         │
// ├─────────────────────────────────────────────────────────────────────┤
// │                                                                     │
// │  Tombol [Kelola Aplicares & SIRS] di HEADER master-bangsal.blade.php│
// │  → Alpine $dispatch('registrasi.openKelolaAplicaresSirs')           │
// │  → #[On] cangkang buka modal; tiap tab #[On] buang rencana lama    │
// │                                                                     │
// │  Alur per tab di dalam modal:                                       │
// │   1. User buka tab (Aplicares / SIRS)                               │
// │   2. Section 1 tampilkan rekap lokal vs online (lazy computed)       │
// │   3. User klik "Ambil Data" di Section 3 → tarik dari API online    │
// │      → toast feedback (success/info/error) + error box persistent   │
// │   4. Sinkronkan: Susun Rencana (tambah/perbarui/hapus/lewati,     │
// │      master kamar = acuan) → centang → Jalankan. SIRS per kamar.    │
// │   5. Section 3 tabel daftar ruangan + aksi:                          │
// │      - Hapus (dari sisi online)                                     │
// │      - Samakan Kapasitas (khusus Aplicares, kalau ada mismatch)     │
// │                                                                     │
// └─────────────────────────────────────────────────────────────────────┘
//
// ┌─────────────────────────────────────────────────────────────────────┐
// │  KOLOM DATABASE TERKAIT (di tabel rsmst_rooms)                     │
// ├─────────────────────────────────────────────────────────────────────┤
// │                                                                     │
// │  aplic_kodekelas  → Kode kelas Aplicares (mapping dari class_id)   │
// │  sirs_id_tt       → ID tipe tempat tidur SIRS                      │
// │  sirs_id_t_tt     → ID transaksi TT SIRS (didapat setelah POST)   │
// │                                                                     │
// └─────────────────────────────────────────────────────────────────────┘

use Livewire\Component;
use Livewire\Attributes\On;

new class extends Component {
    /** Tab baru dipasang setelah modal pertama kali dibuka — halaman Master Kamar tak ikut menanggung query tab. */
    public bool $sudahDibuka = false;

    /* --- Buka modal (tombol di header master-bangsal). Tiap tab ikut mendengar event ini untuk membuang rencana lama. --- */
    #[On('registrasi.openKelolaAplicaresSirs')]
    public function openKelolaAplicaresSirs(): void
    {
        $this->sudahDibuka = true;
        $this->dispatch('open-modal', name: 'kelola-aplicares-sirs');
    }
};
?>

<div>

    {{-- ══════════════════════════════════════════════════════════════════
         MODAL TERPADU: KELOLA APLICARES & SIRS
         Gabungan dari 2 modal lama (bulk-daftar-kamar + ketersediaan-kamar).
         Struktur: 3 tab (Aplicares, SIRS, SATUSEHAT) — satu folder per tab.
           Aplicares & SIRS: status, Pemetaan dua arah, Sinkronkan dari Master Kamar, Data Terdaftar online.
           SATUSEHAT: tarik Location + Pemetaan + aksi manual per baris (sinkron otomatis DITUNDA).
         ══════════════════════════════════════════════════════════════════ --}}
    <x-modal name="kelola-aplicares-sirs" size="full" height="full" focusable>
        <div x-data="{ tab: 'aplicares' }" class="flex flex-col h-[calc(100vh-8rem)]">

            {{-- Header --}}
            <x-modul-dokumen.header judul="Kelola Kamar: Aplicares · SIRS · SATUSEHAT"
                ikon="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z M15 12a3 3 0 11-6 0 3 3 0 016 0z"
                namaModal="kelola-aplicares-sirs">
                Pantau status, daftarkan kamar, kelola data terdaftar, dan petakan dua arah kamar SIRUS dengan BPJS Aplicares, SIRS Kemenkes, dan Location SATUSEHAT.
            </x-modul-dokumen.header>

            {{-- Tab bar: Aplicares | SIRS | SATUSEHAT --}}
            <div class="flex border-b border-hairline dark:border-gray-700 shrink-0 bg-canvas dark:bg-gray-900">
                <button type="button" @click="tab = 'aplicares'"
                    :class="tab === 'aplicares'
                        ? 'border-b-2 border-brand text-brand dark:text-brand-lime dark:border-brand-lime font-semibold'
                        : 'text-muted dark:text-gray-400 hover:text-body dark:hover:text-gray-200'"
                    class="px-5 py-3 text-sm transition-colors flex items-center gap-2">
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold
                                 bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300">BPJS</span>
                    Aplicares
                </button>
                <button type="button" @click="tab = 'sirs'"
                    :class="tab === 'sirs'
                        ? 'border-b-2 border-brand text-brand dark:text-brand-lime dark:border-brand-lime font-semibold'
                        : 'text-muted dark:text-gray-400 hover:text-body dark:hover:text-gray-200'"
                    class="px-5 py-3 text-sm transition-colors flex items-center gap-2">
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold
                                 bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300">SIRS</span>
                    Kemenkes
                </button>
                <button type="button" @click="tab = 'satusehat'"
                    :class="tab === 'satusehat'
                        ? 'border-b-2 border-brand text-brand dark:text-brand-lime dark:border-brand-lime font-semibold'
                        : 'text-muted dark:text-gray-400 hover:text-body dark:hover:text-gray-200'"
                    class="px-5 py-3 text-sm transition-colors flex items-center gap-2">
                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold
                                 bg-teal-100 text-teal-700 dark:bg-teal-900/40 dark:text-teal-300">SATUSEHAT</span>
                    Location
                </button>
            </div>

            {{-- Isi tab: satu komponen per file (key statis — state tiap tab bertahan saat cangkang render ulang) --}}
            @if ($sudahDibuka)
                <livewire:pages::master.master-kamar.kelola-kamar.aplicares.tab-aplicares wire:key="kelola-kamar-tab-aplicares" />
                <livewire:pages::master.master-kamar.kelola-kamar.sirs.tab-sirs wire:key="kelola-kamar-tab-sirs" />
                <livewire:pages::master.master-kamar.kelola-kamar.satusehat.tab-satusehat wire:key="kelola-kamar-tab-satusehat" />
            @endif

        </div>
    </x-modal>

</div>
