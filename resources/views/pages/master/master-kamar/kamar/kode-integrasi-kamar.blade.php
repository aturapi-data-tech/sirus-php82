{{--
    Lencana kode integrasi satu kamar: BPJS (Aplicares), SIRS, Location SATUSEHAT. Dipakai daftar & detail kamar.
    Variabel: $room — baris rsmst_rooms (aplic_kodekelas, sirs_id_tt, room_uuid).
--}}
@php $labelTipeSirs = \App\Support\Kamar\TempatTidurKamar::LABEL_TIPE_SIRS[(string) ($room->sirs_id_tt ?? '')] ?? ''; @endphp
@php $labelKelasAplicares = \App\Support\Kamar\TempatTidurKamar::LABEL_KELAS_APLICARES[strtoupper(trim((string) ($room->aplic_kodekelas ?? '')))] ?? ''; @endphp
@if (trim($room->aplic_kodekelas ?? '') !== '')
    <span class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300" title="Kode kelas Aplicares BPJS">BPJS {{ $room->aplic_kodekelas }}{{ $labelKelasAplicares !== '' ? ' — ' . $labelKelasAplicares : '' }}</span>
@else
    <x-badge variant="warning">BPJS belum</x-badge>
@endif
@if (trim($room->sirs_id_tt ?? '') !== '')
    <span class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-green-50 text-green-700 dark:bg-green-900/30 dark:text-green-300" title="Tipe tempat tidur SIRS Kemenkes">SIRS {{ $room->sirs_id_tt }}{{ $labelTipeSirs !== '' ? ' — ' . $labelTipeSirs : '' }}</span>
@else
    <x-badge variant="warning">SIRS belum</x-badge>
@endif
@if (trim($room->room_uuid ?? '') !== '')
    <span class="px-1.5 py-0.5 rounded font-mono text-[10px] font-bold bg-teal-50 text-teal-700 dark:bg-teal-900/30 dark:text-teal-300" title="Location SATUSEHAT {{ $room->room_uuid }}">Location ada</span>
@else
    <x-badge variant="danger">Location belum</x-badge>
@endif
