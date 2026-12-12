{{-- Identitas pasien terverifikasi (langkah pilih & bukti booking). Butuh $pasien, $namaTersamar, $wilayah.
     Nama disamarkan & alamat hanya desa/kecamatan: halaman cukup dibuka dengan NIK + tgl lahir. --}}
<div class="min-w-0">
    <div class="text-base font-semibold tracking-wide break-words text-ink">{{ $namaTersamar ?: '-' }}</div>
    <div class="text-sm text-muted">
        No RM <span class="font-mono font-semibold text-body">{{ $pasien->reg_no ?? '-' }}</span>
        · Tgl lahir {{ $pasien->tgl_lahir ?? '-' }}
    </div>
    @if ($wilayah !== '')
        <div class="text-sm text-muted">{{ $wilayah }}</div>
    @endif
</div>
