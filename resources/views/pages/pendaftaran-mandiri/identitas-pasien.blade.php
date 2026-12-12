{{-- Identitas pasien terverifikasi (dipakai langkah pilih & bukti booking). Butuh $pasien. --}}
<div class="min-w-0">
    <div class="text-base font-semibold break-words text-ink">{{ $pasien->reg_name ?? '-' }}</div>
    <div class="text-sm text-muted">
        No RM <span class="font-mono font-semibold text-body">{{ $pasien->reg_no ?? '-' }}</span>
        · Tgl lahir {{ $pasien->tgl_lahir ?? '-' }}
    </div>
</div>
