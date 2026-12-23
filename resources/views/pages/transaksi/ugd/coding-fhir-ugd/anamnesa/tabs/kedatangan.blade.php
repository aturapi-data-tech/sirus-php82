{{-- Partial coding-anamnesa-ugd — Kedatangan (Playbook IGD 3a–3c): baca saja, kodenya tetap dari
     App\Support\Terminologi\C06ObservationKedatanganIgd (dihitung di kelas induk, $isianKedatanganList). --}}
<div>
    <x-satu-sehat.kotak-coding judul="Kedatangan & Triase (3a–3c, otomatis dari Pengkajian Perawatan)">
        <div class="space-y-2">
            @foreach ($isianKedatanganList as $isianKedatangan)
                <x-satu-sehat.baris-baca :label="$isianKedatangan['label']" :isi="$isianKedatangan['isi']" :kode="$isianKedatangan['kode']" />
            @endforeach
        </div>
    </x-satu-sehat.kotak-coding>
</div>
