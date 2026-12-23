<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation (exam, LOINC + bodySite SNOMED, valueString)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json.pengkajianDokter.anatomi → C02ObservationHeadToToe::target(): satu Observation per
// │               bagian yang diperiksa; bagian di luar daftar playbook (takTerpetakan) dilaporkan, tidak dikirim.
// │               Waktu = pengkajianDokter.tandaTanganDokter.jamDokterPengkaji (cadangan entryDate). OPSIONAL.
// │ Menunjuk ke : Patient · Encounter · Practitioner DPJP (performer, bila IHS-nya ada)
// │ Urutan kirim: sesudah observation
// │ Simpan key  : satusehat.headToToeIds = [kunci anatomi => id] · headToToeSidik = [kunci anatomi => sidik] (baru)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-head-to-toe (2026-12-20), logika sama: bagian gagal
// │               dilaporkan tanpa menghanguskan yang berhasil. Tambahan model langkah (sama dengan HeadToToeUgd): sidik
// │               per bagian → temuan berubah sesudah terkirim = PUT ke id lama ("Kirim Update"); bagian terkirim
// │               sebelum ada sidik hanya dicatat sidiknya (patokan), tidak di-PUT.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Support\Terminologi\C02ObservationHeadToToe;

/** Pemeriksaan Fisik Head to Toe dari Pengkajian Dokter RI. */
class HeadToToeRi extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(protected SumberDataRi $sumberDataRi) {}

    public function nama(): string
    {
        return 'head-to-toe';
    }

    public function judul(): string
    {
        return 'Pemeriksaan Fisik (Head to Toe)';
    }

    public function keterangan(): string
    {
        return 'Pemeriksaan fisik per bagian tubuh (anatomi Pengkajian Dokter), opsional.';
    }

    /** Ber-sidik per item; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['headToToeIds', 'headToToeSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $anatomi = $this->anatomi($dataKunjunganRi);
        $bagianTarget = C02ObservationHeadToToe::target($anatomi);
        $bagianTerkirim = (array) $konteks->satuSehat('headToToeIds', []);
        $sidikPerBagian = (array) $konteks->satuSehat('headToToeSidik', []);
        $bagianTanpaKode = C02ObservationHeadToToe::takTerpetakan($anatomi);
        $catatanTanpaKode = $bagianTanpaKode === [] ? '' : ' Tidak dikirim (tak ada di playbook): ' . implode(', ', $bagianTanpaKode) . '.';

        if ($bagianTarget === []) {
            return HasilKirim::dilewati('Belum ada bagian anatomi yang diperiksa di EMR (opsional).' . $catatanTanpaKode);
        }

        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsDpjp = $this->sumberDataRi->ihsDokter($dataKunjunganRi);
        // Jam TTD Pengkajian Dokter; belum ada TTD → jam masuk rawat, tidak diisi jam sekarang.
        $jamDokterPengkaji = trim((string) data_get($dataKunjunganRi, 'pengkajianDokter.tandaTanganDokter.jamDokterPengkaji', ''));
        $waktuPemeriksaan = $jamDokterPengkaji !== ''
            ? $this->sumberDataRi->tanggal($jamDokterPengkaji, 'Jam TTD Pengkajian Dokter')->toIso8601String()
            : $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();

        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $gagalList = [];
        foreach ($bagianTarget as $kunciAnatomi => $petaBagian) {
            $observation = [
                'patientId'     => $ihsPasien,
                'encounterId'   => $encounterId,
                'performerId'   => $ihsDpjp,
                'effectiveDate' => $waktuPemeriksaan,
                'category'      => C02ObservationHeadToToe::KATEGORI,
                'code'          => $petaBagian['code'],
                'bodySite'      => $petaBagian['bodySite'],
                'valueString'   => $petaBagian['nilai'],
            ];
            $sidikBagian = $this->sidik($observation);
            $idObservationAnatomiTerkirim = (string) ($bagianTerkirim[$kunciAnatomi] ?? '');
            if ($idObservationAnatomiTerkirim !== '') {
                if (($sidikPerBagian[$kunciAnatomi] ?? '') === $sidikBagian) {
                    continue;
                }
                if (!isset($sidikPerBagian[$kunciAnatomi])) {
                    $sidikPerBagian[$kunciAnatomi] = $sidikBagian; // terkirim sebelum ada sidik: patokan awal, tanpa PUT
                    continue;
                }
            }
            if ($this->modePeriksaPerubahan) {
                $idObservationAnatomiTerkirim !== '' ? $jumlahDiperbarui++ : $jumlahBaru++;   // hanya dihitung (periksaPerubahan)
                continue;
            }
            try {
                if ($idObservationAnatomiTerkirim !== '') {
                    // Temuan dokter berubah sesudah terkirim → PUT ke Observation yang sama.
                    $this->perbaruiLewat($idObservationAnatomiTerkirim, fn() => $this->createObservation($observation));
                    $sidikPerBagian[$kunciAnatomi] = $sidikBagian;
                    $jumlahDiperbarui++;
                    continue;
                }
                $responsObservationHeadToToe = $this->createObservation($observation);
                if (empty($responsObservationHeadToToe['id'])) {
                    $gagalList[] = $petaBagian['label'] . ' (respons tanpa id)';
                    continue;
                }
                $bagianTerkirim[$kunciAnatomi] = $responsObservationHeadToToe['id'];
                $sidikPerBagian[$kunciAnatomi] = $sidikBagian;
                $jumlahBaru++;
            } catch (\Throwable $exception) {
                // Per bagian: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $petaBagian['label'] . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($jumlahBaru, $jumlahDiperbarui);
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['headToToeIds' => $bagianTerkirim, 'headToToeSidik' => $sidikPerBagian]);

        if ($gagalList !== []) {
            return HasilKirim::gagalSementara('Sebagian Head to Toe gagal: ' . implode('; ', $gagalList));
        }
        if ($jumlahBaru + $jumlahDiperbarui === 0) {
            return HasilKirim::sudahTerkirim('Head to Toe sudah pernah dikirim.' . $catatanTanpaKode);
        }

        return HasilKirim::sukses('Head to Toe berhasil dikirim ('
            . $this->ringkasPerItem(['petaId' => $bagianTerkirim, 'jumlahBaru' => $jumlahBaru, 'jumlahDiperbarui' => $jumlahDiperbarui], 'bagian')
            . ').' . $catatanTanpaKode);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada bagian anatomi yang diperiksa di Pengkajian Dokter RI (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $anatomi = $this->anatomi($konteks->dataKunjungan);
        $bagianTerkirim = (array) $konteks->satuSehat('headToToeIds', []);
        $pratinjauHeadToToeList = [];
        foreach (C02ObservationHeadToToe::target($anatomi) as $kunciAnatomi => $petaBagian) {
            $pratinjauHeadToToeList[] = [
                'label' => $petaBagian['label'],
                'nilai' => $petaBagian['nilai'],
                'ket' => 'LOINC ' . $petaBagian['code']['code'] . (isset($bagianTerkirim[$kunciAnatomi]) ? ' — sudah terkirim' : ' — akan dikirim'),
            ];
        }
        foreach (C02ObservationHeadToToe::takTerpetakan($anatomi) as $labelBagianTakTerpetakan) {
            $pratinjauHeadToToeList[] = ['label' => $labelBagianTakTerpetakan, 'nilai' => 'Tidak dikirim', 'ket' => 'Tidak ada di daftar Head to Toe playbook'];
        }

        return $pratinjauHeadToToeList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('headToToeIds', []));
        $jumlahTarget = count(C02ObservationHeadToToe::target($this->anatomi($konteks->dataKunjungan)));
        $semuaTerkirim = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $semuaTerkirim,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $semuaTerkirim ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')] : [],
        );
    }

    private function anatomi(array $dataKunjunganRi): array
    {
        return (array) ($dataKunjunganRi['pengkajianDokter']['anatomi'] ?? []);
    }
}
