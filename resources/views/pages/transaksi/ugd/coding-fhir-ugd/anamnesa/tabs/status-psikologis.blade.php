{{-- Partial coding-anamnesa-ugd — Status Psikologis (Playbook IGD bab 8a): baca saja, kodenya tetap
     dari App\Support\Terminologi\C04ObservationStatusPsikologis (dicentang di EMR, tak perlu coding). --}}
@forelse ($statusPsikologisList as $statusPsikologis)
    <x-satu-sehat.baris-baca :label="$loop->first ? 'Status Psikologis' : ''" :isi="$statusPsikologis['isi']" :kode="$statusPsikologis['kode']" />
@empty
    <x-satu-sehat.baris-baca label="Status Psikologis" isi="" kode="belum dicentang di EMR — tidak dikirim (opsional)" />
@endforelse
