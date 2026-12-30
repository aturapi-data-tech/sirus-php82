<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Procedure Edukasi Pasien — jalur RI
// │ Catatan     : logika di LangkahEdukasi; di sini node dokumen, sumber data, dan alih kunci lama. Playbook RI bab 21.
// │               Sampai 2026-12-30 RI mengirim satu Procedure per ENTRI (kunci = id entri, kode dari tujuan pertama).
// │               Kunci lama dibaca sebagai "{id entri}|{tujuan pertama}": Procedure-nya di-PUT, bukan dibuat ulang.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahEdukasi;
use Carbon\Carbon;

class EdukasiRi extends LangkahEdukasi
{
    public function __construct(private SumberDataRi $sumberDataRi) {}

    protected function nodeDokumen(): string
    {
        return 'edukasiPasienTerintegrasi';
    }

    /** Kunci lama tanpa tujuan dialihkan ke tujuan pertama entrinya. Entri sudah dihapus → kunci dibiarkan, lalu dibatalkan. */
    protected function petaTerkirim(KonteksKirim $konteks): array
    {
        [$petaIdEdukasi, $sidikPerKunci] = parent::petaTerkirim($konteks);
        $entriPerId = $this->entriPerId($konteks->dataKunjungan);
        foreach ($petaIdEdukasi as $kunciLama => $idProcedure) {
            $entriFormulir = $entriPerId[$kunciLama] ?? null;
            if ($entriFormulir === null) {
                continue;
            }
            $kunciBaru = $kunciLama . '|' . $this->tujuanList((array) ($entriFormulir['form'] ?? []))[0];
            if (isset($petaIdEdukasi[$kunciBaru])) {
                continue;
            }
            $petaIdEdukasi[$kunciBaru] = $idProcedure;
            if (isset($sidikPerKunci[$kunciLama])) {
                $sidikPerKunci[$kunciBaru] = $sidikPerKunci[$kunciLama];
            }
            unset($petaIdEdukasi[$kunciLama], $sidikPerKunci[$kunciLama]);
        }

        return [$petaIdEdukasi, $sidikPerKunci];
    }

    protected function ihsPasien(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsPasien($dataKunjungan);
    }

    protected function ihsDokter(array $dataKunjungan): string
    {
        return $this->sumberDataRi->ihsDokter($dataKunjungan);
    }

    protected function tanggal(string $teksTanggal, string $namaData): Carbon
    {
        return $this->sumberDataRi->tanggal($teksTanggal, $namaData);
    }
}
