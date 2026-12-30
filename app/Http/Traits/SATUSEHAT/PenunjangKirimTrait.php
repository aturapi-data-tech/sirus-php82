<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (alat bantu: indeks kirim per order untuk 4. Penunjang)
// │ Jalur       : RJ · UGD · RI
// │ Arah data   : node JSON `satusehat.radKirim` / `labKirim` {order → sr, sp, obs, dr, is}
// │               · id lama dipulihkan lewat GET {Resource}?identifier=…
// │ Menunjuk ke : — (mencatat id ServiceRequest/Specimen/DiagnosticReport/ImagingStudy)
// │ Dipakai oleh: langkah lab RJ/UGD/RI (Kirim/*) · langkah radiologi
// │ Catatan     : kirim ulang menyusul order yang bolong, tidak POST ulang yang sudah ada
// └─────────────────────────────────────────────────────────────────────────

/**
 * Indeks kiriman penunjang PER ORDER — supaya kiriman ulang menyusul yang bolong,
 * bukan mengulang semuanya atau memblokir semuanya.
 *
 * MASALAHNYA. Sender lab & radiologi menyimpan hasil kiriman sebagai array DATAR
 * (`radServiceRequestIds`, `labDiagnosticReportIds`, …) — daftar UUID tanpa keterangan
 * order mana punya siapa. Begitu satu order gagal di tengah (SR terbentuk, DR belum),
 * tak ada cara tahu order mana yang bolong. Guard lama cuma bisa dua sikap, dua-duanya
 * salah: lolos → SR di-POST ulang dengan identifier yang sama → ditolak duplikat
 * (RuleNumber 20002) dan macet selamanya; atau tolak semua → DR-nya tak pernah
 * tersusul, data di SATUSEHAT tinggal separuh.
 *
 * CARANYA. Tiap order sudah punya identifier stabil yang dipakai saat POST
 * (radiologi `rad-{no}-{rad_dtl}`, lab `{no}-{checkup_no}`). Identifier itu jadi kunci
 * indeks baru di samping array datar:
 *
 *     satusehat: {
 *       radServiceRequestIds:   [...],            // TETAP — dibaca SatuSehatMonitor,
 *       radDiagnosticReportIds: [...],            //   indikator daftar RJ/UGD, resume medis
 *       radKirim: { "rad-673349-11408": { sr: uuid, dr: uuid, is: uuid } }   // BARU
 *     }
 *
 * Array datar sengaja dipertahankan apa adanya: tiga konsumen lain membacanya, salah
 * satunya (SatuSehatMonitor) mencocokkan string mentah `"radServiceRequestIds":["` ke
 * CLOB, jadi mengubah bentuknya akan memutus mereka diam-diam.
 *
 * RECORD LAMA tak punya indeks. Id-nya dipulihkan sekali lewat pencarian identifier ke
 * SATUSEHAT — identifier-nya unik per order, jadi hasilnya eksak. Gagal atau tak ketemu
 * diperlakukan aman: order dianggap sudah tuntas, persis perilaku guard sekarang.
 */
trait PenunjangKirimTrait
{
    use SatuSehatTrait;

    /** Indeks per-order dari node satusehat. Selalu array, walau nodenya belum ada. */
    protected function indeksKirim(array $satuSehat, string $kunciNode): array
    {
        $indeksKirimPenunjang = $satuSehat[$kunciNode] ?? [];

        return is_array($indeksKirimPenunjang) ? $indeksKirimPenunjang : [];
    }

    /** Tambahan pesan antrean: yang perlu dicabut / dikoreksi dibiarkan sampai petugas menekan Kirim. '' = tidak ada. */
    protected function catatanMenungguKirimManual(int $jumlahBatal, int $jumlahKoreksi, string $satuan): string
    {
        $bagianCatatanList = array_filter([
            $jumlahBatal > 0 ? "{$jumlahBatal} {$satuan} batal" : '',
            $jumlahKoreksi > 0 ? "{$jumlahKoreksi} {$satuan} berubah" : '',
        ]);

        return $bagianCatatanList === [] ? '' : ' ' . implode(' dan ', $bagianCatatanList) . ' menunggu Kirim manual.';
    }

    /** Satu order tuntas bila SEMUA bagian wajibnya sudah punya id. */
    protected function orderTuntas(array $indeksKirimPenunjang, string $kunciOrder, array $bagianWajib): bool
    {
        foreach ($bagianWajib as $bagianKirim) {
            if (blank($indeksKirimPenunjang[$kunciOrder][$bagianKirim] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** Id satu bagian (sr/sp/dr/is) — null bila belum terbentuk. */
    protected function idKirim(array $indeksKirimPenunjang, string $kunciOrder, string $bagianKirim): ?string
    {
        $idSatuSehat = $indeksKirimPenunjang[$kunciOrder][$bagianKirim] ?? null;

        return filled($idSatuSehat) ? (string) $idSatuSehat : null;
    }

    /** Daftar id Observation satu order — kosong bila belum ada. */
    protected function daftarIdKirim(array $indeksKirimPenunjang, string $kunciOrder, string $bagianKirim): array
    {
        $idList = $indeksKirimPenunjang[$kunciOrder][$bagianKirim] ?? [];

        return is_array($idList) ? array_values(array_filter($idList)) : [];
    }

    /** Catat id yang baru terbentuk. Nilai kosong diabaikan supaya indeks tak terisi null. */
    protected function catatKirim(array &$indeksKirimPenunjang, string $kunciOrder, string $bagianKirim, $idSatuSehat): void
    {
        if (blank($idSatuSehat)) {
            return;
        }

        $indeksKirimPenunjang[$kunciOrder][$bagianKirim] = is_array($idSatuSehat) ? array_values($idSatuSehat) : (string) $idSatuSehat;
    }

    /**
     * Record LAMA — pernah dikirim (array datar terisi) tapi belum punya indeks per-order.
     * Hanya record begini yang perlu dipulihkan; yang belum pernah dikirim sama sekali
     * tak ada yang perlu dicari.
     */
    protected function perluPulihIndeks(array $satuSehat, string $kunciNode, array $kunciDatarList): bool
    {
        if (filled($satuSehat[$kunciNode] ?? null)) {
            return false;
        }

        foreach ($kunciDatarList as $kunciDatar) {
            if (filled($satuSehat[$kunciDatar] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cari id resource yang SUDAH ada di SATUSEHAT lewat identifier.
     *
     * Dipakai memulihkan record lama, dan sebagai jaring pengaman sebelum POST: kalau
     * resource-nya ternyata sudah ada, pakai id yang itu daripada kena tolak duplikat.
     * Apa pun yang meleset (jaringan, bundle kosong, bentuk balikan tak terduga)
     * mengembalikan null — pemanggil yang memutuskan sikap amannya.
     */
    protected function cariIdLewatIdentifier(string $resource, string $system, string $value): ?string
    {
        if (blank($system) || blank($value)) {
            return null;
        }

        try {
            $hasilCari = $this->makeRequest('get', "/{$resource}?identifier=" . rawurlencode("{$system}|{$value}"));
            $idSatuSehat    = $hasilCari['entry'][0]['resource']['id'] ?? null;

            return filled($idSatuSehat) ? (string) $idSatuSehat : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ganti status resource yang sudah terkirim: GET versi di SATUSEHAT → buang meta → ganti status → PUT.
     * Diterima staging 2026-12-19: Observation/DiagnosticReport/Specimen 'entered-in-error', ServiceRequest 'revoked'.
     * ImagingStudy TIDAK bisa (entered-in-error/cancelled/unknown ditolak RuleNumber 10151) — jangan dipanggil untuknya.
     */
    protected function ubahStatusResource(string $resource, string $idSatuSehat, string $statusBaru): void
    {
        $resourceTersimpan = $this->makeRequest('get', "/{$resource}/{$idSatuSehat}");
        if (($resourceTersimpan['resourceType'] ?? '') !== $resource) {
            throw new \RuntimeException("{$resource}/{$idSatuSehat} tidak terbaca dari SATUSEHAT — ubah status '{$statusBaru}' ditunda.");
        }
        if (($resourceTersimpan['status'] ?? '') === $statusBaru) {
            return;   // sudah berstatus itu (mis. percobaan sebelumnya berhasil tapi catatannya hilang)
        }
        unset($resourceTersimpan['meta']);
        $resourceTersimpan['status'] = $statusBaru;
        $this->makeRequest('put', "/{$resource}/{$idSatuSehat}", $resourceTersimpan);
    }
}
