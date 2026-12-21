<?php

namespace App\Http\Traits\SATUSEHAT;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 8. Biaya & Klaim → Coverage (kepesertaan penjamin)
// │ Jalur       : RJ (UGD / RI menyusul)
// │ Arah data   : BPJS-K menulis Coverage → RS hanya GET (tidak pernah POST/PUT)
// │ Menunjuk ke : Patient (beneficiary, subscriber) · Organization penjamin (payor)
// │ Urutan kirim: sesudah IHS pasien ada; sebelum Account & CoverageEligibilityRequest
// │ Dipakai oleh: Kirim\Rj\KepesertaanRj
// │ Catatan     : pencarian yang jalan hanya `Coverage?patient=`; `beneficiary` ditolak "Invalid query" di staging.
// └─────────────────────────────────────────────────────────────────────────

trait CoverageTrait
{
    use SatuSehatTrait;

    /** Batas halaman bundle — pasien uji staging punya puluhan Coverage. */
    private const BATAS_HALAMAN_COVERAGE = 10;

    /**
     * Semua Coverage satu pasien, semua penjamin & status (link "next" diikuti).
     *
     * @return list<array<string, mixed>> resource Coverage mentah
     */
    protected function ambilCoveragePasien(string $ihsPasien): array
    {
        $endpoint = 'Coverage?patient=' . rawurlencode($ihsPasien);
        $coveragePerId = [];

        for ($halaman = 0; $endpoint !== null && $halaman < self::BATAS_HALAMAN_COVERAGE; $halaman++) {
            $bundle = $this->makeRequest('get', $endpoint);
            foreach ($bundle['entry'] ?? [] as $entry) {
                $coverage = $entry['resource'] ?? [];
                if (($coverage['resourceType'] ?? '') === 'Coverage' && !empty($coverage['id'])) {
                    $coveragePerId[(string) $coverage['id']] = $coverage;
                }
            }

            $endpoint = null;
            foreach ($bundle['link'] ?? [] as $link) {
                $urlBerikut = (string) ($link['url'] ?? '');
                if (($link['relation'] ?? '') === 'next' && str_starts_with($urlBerikut, (string) $this->baseUrl)) {
                    $endpoint = substr($urlBerikut, strlen((string) $this->baseUrl));
                }
            }
        }

        return array_values($coveragePerId);
    }

    /** Coverage milik penjamin ini? (payor menunjuk Organization/{id}) */
    protected function coverageMilikPenjamin(array $coverage, string $idOrganisasiPenjamin): bool
    {
        foreach ($coverage['payor'] ?? [] as $payor) {
            if (($payor['reference'] ?? '') === "Organization/{$idOrganisasiPenjamin}") {
                return true;
            }
        }

        return false;
    }

    /** Isi Coverage.class menurut tipenya (`class` = kelas, `group` = jenis peserta) → ['nilai', 'nama']. */
    protected function kelasCoverage(array $coverage, string $tipeKelas): array
    {
        foreach ($coverage['class'] ?? [] as $kelas) {
            if (($kelas['type']['coding'][0]['code'] ?? '') === $tipeKelas) {
                return ['nilai' => trim((string) ($kelas['value'] ?? '')), 'nama' => trim((string) ($kelas['name'] ?? ''))];
            }
        }

        return ['nilai' => '', 'nama' => ''];
    }
}
