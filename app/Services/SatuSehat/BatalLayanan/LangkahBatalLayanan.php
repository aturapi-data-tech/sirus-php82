<?php

namespace App\Services\SatuSehat\BatalLayanan;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : semua resource layanan → status batal (entered-in-error / revoked)
// │ Jalur       : RJ · UGD · RI (satu kelas, hanya kunjungan ber-Task 99)
// │ Arah data   : LayananTerkirim + keputusan petugas → GET → ganti status → PUT, satu per satu
// │ Simpan key  : satusehat.batalLayananSelesai · batalLayananKeputusan · batalLayananTemuan
// │ Dipakai oleh: halaman Batal Layanan SATUSEHAT. TIDAK ikut Kirim Semua maupun pemicu antrean
// │ Catatan     : hanya layanan yang petugas putuskan 'batalkan' yang disentuh. ImagingStudy ditolak SATUSEHAT (10151)
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\TaskIdAntrean;

class LangkahBatalLayanan extends LangkahKirim
{
    public const NAMA = 'batal-layanan';

    /** Detik. Layanan baru tidak dimulai lagi sesudah ini; sisanya dilanjutkan panggilan berikutnya. */
    private const BATAS_DETIK = 15;

    /** Berhenti lebih awal bila SATUSEHAT terus menolak / tak terjangkau. */
    private const BATAS_GAGAL = 3;

    public function nama(): string
    {
        return self::NAMA;
    }

    public function judul(): string
    {
        return 'Batal Layanan';
    }

    public function keterangan(): string
    {
        return 'Layanan terkirim milik kunjungan yang dibatalkan (Batal Layanan).';
    }

    public function keyMilik(): array
    {
        return [LayananTerkirim::KEY_SELESAI, LayananTerkirim::KEY_KEPUTUSAN, LayananTerkirim::KEY_TEMUAN];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) === '') {
            throw new \DomainException('Kunjungan belum dibatalkan (Batal Layanan) — layanannya tidak boleh dibatalkan dari sini.');
        }
        // Status transaksi kasir dari findDataRJ/UGD/RI: RJ & UGD rjStatus, RI riStatus. 'F' = Batal.
        $statusTransaksi = $konteks->dataKunjungan[$konteks->sumberData->jalur() === 'RI' ? 'riStatus' : 'rjStatus'] ?? '';
        if ($statusTransaksi !== 'F') {
            throw new \DomainException('Transaksi kunjungan ini belum berstatus Batal di kasir — layanannya tidak boleh dibatalkan.');
        }
        $layananBelumBeresList = LayananTerkirim::layananBelumBeres($konteks->sumberData->jalur(), (array) ($konteks->dataKunjungan['satusehat'] ?? []));
        $layananDisetujui = array_filter($layananBelumBeresList, fn(array $layanan) => $layanan['keputusan'] === LayananTerkirim::BATALKAN);
        if ($layananBelumBeresList === []) {
            return HasilKirim::sukses('Semua layanan kunjungan ini sudah selesai.');
        }
        if ($layananDisetujui === []) {
            return HasilKirim::dilewati(count($layananBelumBeresList) . ' layanan menunggu dipilih petugas di menu Batal Layanan SATUSEHAT.');
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $selesaiPerKunci = (array) $konteks->satuSehat(LayananTerkirim::KEY_SELESAI, []);
        $jumlahDibatalkan = 0;
        $galatList = [];
        $batasWaktu = microtime(true) + self::BATAS_DETIK;
        foreach ($layananDisetujui as $kunci => $layanan) {
            if (count($galatList) >= self::BATAS_GAGAL || microtime(true) >= $batasWaktu) {
                break;
            }
            try {
                $this->batalkanSatu($layanan, $encounterId);
            } catch (\Throwable $exception) {
                $galatList[] = "{$layanan['nama']} ({$kunci}): " . ($exception instanceof \DomainException ? $exception->getMessage() : $this->ringkasGalat($exception));
                continue;
            }
            // Disimpan per layanan: berhenti di tengah tidak mengulang yang sudah selesai.
            $selesaiPerKunci[$kunci] = now()->format('d/m/Y H:i:s');
            $konteks->simpan([LayananTerkirim::KEY_SELESAI => $selesaiPerKunci]);
            $jumlahDibatalkan++;
        }

        $jumlahLayananBelumBeres = count($layananBelumBeresList) - $jumlahDibatalkan;
        if ($galatList !== []) {
            return HasilKirim::gagalSementara("{$jumlahDibatalkan} layanan dibatalkan, {$jumlahLayananBelumBeres} belum. " . implode(' | ', $galatList));
        }

        return $jumlahLayananBelumBeres === 0
            ? HasilKirim::sukses("{$jumlahDibatalkan} layanan dibatalkan di SATUSEHAT. Semua sudah selesai.")
            : HasilKirim::dilewati("{$jumlahDibatalkan} layanan dibatalkan, {$jumlahLayananBelumBeres} belum.");
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        return array_values(array_map(
            fn(array $layanan) => ['label' => $layanan['nama'], 'nilai' => $layanan['kunci'], 'ket' => $layanan['item']],
            LayananTerkirim::layananBelumBeres($konteks->sumberData->jalur(), (array) ($konteks->dataKunjungan['satusehat'] ?? []))
        ));
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        return new KeadaanKartu(tampil: false, bisaDikirim: false);
    }

    private function batalkanSatu(array $layanan, string $encounterId): void
    {
        $resourceTersimpan = $this->bacaResource($layanan);
        // Pengaman: id yang ternyata milik kunjungan lain tidak boleh ikut dibatalkan.
        $encounterResource = LayananTerkirim::encounterResource($resourceTersimpan);
        if ($encounterResource !== '' && $encounterId !== '' && $encounterResource !== $encounterId) {
            throw new \DomainException('milik Encounter lain — tidak dibatalkan.');
        }
        $payloadBatal = LayananTerkirim::payloadBatal($resourceTersimpan);
        if ($payloadBatal !== null) {
            $this->makeRequest('put', "/{$resourceTersimpan['resourceType']}/{$layanan['id']}", $payloadBatal);
        }
    }

    /** GET resource. Data RI lama yang jenisnya tak tercatat dicoba juga sebagai MedicationAdministration. */
    private function bacaResource(array $layanan): array
    {
        $galatTerakhir = null;
        foreach ($layanan['jenisBelumPasti'] ? ['Observation', 'MedicationAdministration'] : [$layanan['resource']] as $resource) {
            try {
                $resourceTersimpan = $this->makeRequest('get', "/{$resource}/{$layanan['id']}");
            } catch (\Throwable $exception) {
                $galatTerakhir = $exception;
                continue;
            }
            if (($resourceTersimpan['resourceType'] ?? '') === $resource) {
                return $resourceTersimpan;
            }
        }
        throw $galatTerakhir ?? new \RuntimeException('tidak terbaca dari SATUSEHAT.');
    }
}
