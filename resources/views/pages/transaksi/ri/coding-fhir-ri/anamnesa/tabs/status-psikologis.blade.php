{{-- Partial coding-anamnesa-ri — Status Psikologis (Playbook RI bab 5b): baca saja, dari status emosional
     Pengkajian Awal; kodenya tetap dari C04ObservationStatusPsikologis::aktifRi (tak perlu coding). --}}
@forelse ($statusPsikologisList as $statusPsikologis)
    <x-satu-sehat.baris-baca :label="$loop->first ? 'Status Psikologis' : ''" :isi="$statusPsikologis['isi']" :kode="$statusPsikologis['kode']" />
@empty
    <x-satu-sehat.baris-baca label="Status Psikologis" isi="" kode="status emosional belum diisi di Pengkajian Awal — tidak dikirim (opsional)" />
@endforelse
