<?php

namespace App\Services\SatuSehat\Kirim\Ugd;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Klinis → Observation kedatangan IGD (survey: LOINC 74286-6 · OC000034 · CTAS 75910-0)
// │ Jalur       : UGD
// │ Arah data   : datadaftarugd_json.anamnesa.pengkajianPerawatan — saranaTransportasiId/Desc/Ket (3a),
// │               caraMasukIgd ('Rujuk' = membawa surat pengantar, 3b), tingkatKegawatan P1–P3 (kosong → saran
// │               Screening screening.triaseSaran, 3c) → C06ObservationKedatanganIgd; waktu datang = rj_date (transportasi,
// │               surat pengantar); triase = SumberDataUgd::waktuTriaseUgd (TTD Screening → jam datang perawat, ≥ rj_date)
// │ Menunjuk ke : Patient · Encounter · Practitioner (performer = Perawat Penerima (cadangan dokter UGD))
// │ Urutan kirim: sesudah Encounter (kedua)
// │ Simpan key  : satusehat.kedatanganIds = [transportasi|suratRujukan|triase => id] · kedatanganSidik = [jenis => sidik]
// │ Dipakai oleh: kartu umum (jalur UGD)
// │ Catatan     : dipindah dari kartu Volt ugd/satu-sehat/⚡kirim-kedatangan (2026-12-20), logika sama: jenis yang
// │               sudah terkirim tak dikirim ulang, yang gagal dilaporkan tanpa menghanguskan yang berhasil; P0
// │               (meninggal saat tiba) tak punya padanan CTAS → tidak dikirim, dilaporkan di pratinjau. Tambahan
// │               model langkah: sidik per jenis → isi berubah sesudah terkirim = PUT ke id lama ("Kirim Update");
// │               jenis terkirim sebelum ada sidik hanya dicatat sidiknya (patokan), tidak di-PUT.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\ObservationTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\PrasyaratBelumTerkirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Support\Terminologi\C03ObservationNyeriKesadaran;
use App\Support\Terminologi\C06ObservationKedatanganIgd;

/** Kedatangan Pasien IGD — Playbook IGD bab 3a–3c: tiga Observation kategori survey, waktu = jam datang. */
class KedatanganUgd extends LangkahKirim
{
    use ObservationTrait;

    public function __construct(private SumberDataUgd $sumberDataUgd) {}

    public function nama(): string
    {
        return 'kedatangan';
    }

    public function judul(): string
    {
        return 'Kedatangan & Triase';
    }

    public function keterangan(): string
    {
        return 'Sarana transportasi, surat rujukan, kondisi tiba (CTAS).';
    }

    /** Ber-sidik per jenis; kirim() hanya membaca sampai titik kirim → kartu bisa menandai "Kirim Update". */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['kedatanganIds', 'kedatanganSidik'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();

        $rencanaKedatanganUgd = $this->rencanaKirim($dataKunjunganUgd);
        $jenisTerkirim = (array) $konteks->satuSehat('kedatanganIds', []);
        $sidikPerJenis = (array) $konteks->satuSehat('kedatanganSidik', []);
        if ($rencanaKedatanganUgd === []) {
            return $jenisTerkirim !== []
                ? HasilKirim::sudahTerkirim('Data kedatangan sudah pernah dikirim.')
                : HasilKirim::dilewati('Sarana transportasi, cara masuk, dan triase belum diisi di Pengkajian Perawatan — dilewati.');
        }

        $ihsPasien = $this->sumberDataUgd->ihsPasien($dataKunjunganUgd) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerawatPenerima = $this->sumberDataUgd->ihsPerawatPenerimaAtauDokter($dataKunjunganUgd);
        // Transportasi & surat pengantar = saat pasien datang (rj_date, sama dengan Encounter arrived);
        // triase = jam triase (sama dengan Encounter triaged), dijepit tidak mendahului jam datang.
        $waktuDatang = $this->sumberDataUgd->waktuMasukUgd($dataKunjunganUgd)->toIso8601String();
        $waktuTriase = $this->sumberDataUgd->waktuTriaseUgd($dataKunjunganUgd) ?: $waktuDatang;

        $jumlahBaru = 0;
        $jumlahDiperbarui = 0;
        $gagalList = [];
        foreach ($rencanaKedatanganUgd as $jenisKedatangan => $rencanaKedatangan) {
            $observation = [
                'patientId'     => $ihsPasien,
                'encounterId'   => $encounterId,
                'performerId'   => $ihsPerawatPenerima,
                'effectiveDate' => $jenisKedatangan === 'triase' ? $waktuTriase : $waktuDatang,
                'issued'        => $jenisKedatangan === 'triase' ? $waktuTriase : $waktuDatang,
                'category'      => C03ObservationNyeriKesadaran::surveyCategory(),
                'code'          => $rencanaKedatangan['code'],
                ...array_intersect_key($rencanaKedatangan, array_flip(['valueCodeableConcept', 'valueBoolean', 'note'])),
            ];
            $sidikJenis = $this->sidik($observation);
            $idObservationKedatanganTerkirim = (string) ($jenisTerkirim[$jenisKedatangan] ?? '');
            if ($idObservationKedatanganTerkirim !== '') {
                if (($sidikPerJenis[$jenisKedatangan] ?? '') === $sidikJenis) {
                    continue;
                }
                if (!isset($sidikPerJenis[$jenisKedatangan])) {
                    $sidikPerJenis[$jenisKedatangan] = $sidikJenis; // terkirim sebelum ada sidik: patokan awal, tanpa PUT
                    continue;
                }
            }
            if ($this->modePeriksaPerubahan) {
                $idObservationKedatanganTerkirim !== '' ? $jumlahDiperbarui++ : $jumlahBaru++;   // hanya dihitung (periksaPerubahan)
                continue;
            }
            try {
                if ($idObservationKedatanganTerkirim !== '') {
                    // Isi kedatangan berubah sesudah terkirim → PUT ke Observation yang sama.
                    $this->perbaruiLewat($idObservationKedatanganTerkirim, fn() => $this->createObservation($observation));
                    $sidikPerJenis[$jenisKedatangan] = $sidikJenis;
                    $jumlahDiperbarui++;
                    continue;
                }
                $responsObservationKedatangan = $this->createObservation($observation);
                if (empty($responsObservationKedatangan['id'])) {
                    $gagalList[] = $rencanaKedatangan['label'] . ' (respons tanpa id)';
                    continue;
                }
                $jenisTerkirim[$jenisKedatangan] = $responsObservationKedatangan['id'];
                $sidikPerJenis[$jenisKedatangan] = $sidikJenis;
                $jumlahBaru++;
            } catch (\Throwable $exception) {
                // Per jenis: satu yang gagal tidak menghanguskan yang sudah berhasil.
                $gagalList[] = $rencanaKedatangan['label'] . ' (' . $this->ringkasGalat($exception) . ')';
            }
        }

        if ($this->modePeriksaPerubahan) {
            $this->laporPemeriksaan($jumlahBaru, $jumlahDiperbarui);
        }

        // Yang berhasil tetap disimpan walau sebagian gagal — kirim ulang tak menggandakan.
        $konteks->simpan(['kedatanganIds' => $jenisTerkirim, 'kedatanganSidik' => $sidikPerJenis]);

        if ($gagalList !== []) {
            return HasilKirim::gagalSementara('Sebagian data kedatangan gagal: ' . implode('; ', $gagalList));
        }
        if ($jumlahBaru + $jumlahDiperbarui === 0) {
            return HasilKirim::sudahTerkirim('Data kedatangan sudah pernah dikirim.');
        }

        return HasilKirim::sukses('Data kedatangan berhasil dikirim ('
            . $this->ringkasPerItem(['petaId' => $jenisTerkirim, 'jumlahBaru' => $jumlahBaru, 'jumlahDiperbarui' => $jumlahDiperbarui], 'observasi')
            . ').');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Sarana transportasi, cara masuk, dan triase belum diisi di Pengkajian Perawatan (dilewati).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganUgd = $konteks->dataKunjungan;
        $jenisTerkirim = (array) $konteks->satuSehat('kedatanganIds', []);
        $rencanaKedatanganUgd = $this->rencanaKirim($dataKunjunganUgd);
        $pratinjauKedatanganUgdList = [];
        foreach ($rencanaKedatanganUgd as $jenisKedatangan => $rencanaKedatangan) {
            $pratinjauKedatanganUgdList[] = ['label' => $rencanaKedatangan['label'], 'nilai' => $rencanaKedatangan['tampil'],
                'ket' => isset($jenisTerkirim[$jenisKedatangan]) ? 'sudah terkirim' : 'akan dikirim'];
        }
        // Triase terisi tapi tak punya padanan CTAS (P0) — dilaporkan, bukan hilang diam-diam.
        $tingkatTriase = C06ObservationKedatanganIgd::tingkatTriase($dataKunjunganUgd)['tingkat'];
        if ($tingkatTriase !== '' && !isset($rencanaKedatanganUgd['triase'])) {
            $pratinjauKedatanganUgdList[] = ['label' => 'Kondisi tiba (triase)', 'nilai' => C06ObservationKedatanganIgd::labelTriase($tingkatTriase),
                'ket' => 'tidak dikirim: tak ada padanan CTAS'];
        }

        return $pratinjauKedatanganUgdList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $jumlahTerkirim = count((array) $konteks->satuSehat('kedatanganIds', []));
        $jumlahTarget = count($this->rencanaKirim($konteks->dataKunjungan));
        $jumlahTuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $jumlahTuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $jumlahTuntas ? 'Terkirim' : 'Kirim',
            catatanList: $jumlahTerkirim > 0 ? [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} observasi terkirim", 'sukses')] : [],
        );
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /**
     * Observation yang AKAN dikirim (sumber tunggal untuk pratinjau, keadaan & kirim).
     *
     * @return array<string, array> jenis => potongan payload + 'label' & 'tampil'
     */
    private function rencanaKirim(array $dataKunjunganUgd): array
    {
        $pengkajianPerawatan = $dataKunjunganUgd['anamnesa']['pengkajianPerawatan'] ?? [];
        $rencanaKedatanganUgd = [];

        $saranaTransportasi = C06ObservationKedatanganIgd::transportasi($pengkajianPerawatan['saranaTransportasiId'] ?? null,
            $pengkajianPerawatan['saranaTransportasiDesc'] ?? null, $pengkajianPerawatan['saranaTransportasiKet'] ?? null);
        if ($saranaTransportasi !== null) {
            $rencanaKedatanganUgd['transportasi'] = ['label' => 'Sarana transportasi', 'code' => C06ObservationKedatanganIgd::KODE_TRANSPORTASI,
                'valueCodeableConcept' => $saranaTransportasi,
                'tampil' => $saranaTransportasi['text'] . (isset($saranaTransportasi['code']) ? ' · SNOMED ' . $saranaTransportasi['code'] : ' · teks (tanpa kode)')];
        }

        $membawaSuratRujukan = C06ObservationKedatanganIgd::membawaSuratRujukan($pengkajianPerawatan['caraMasukIgd'] ?? null);
        if ($membawaSuratRujukan !== null) {
            $rencanaKedatanganUgd['suratRujukan'] = ['label' => 'Surat pengantar rujukan', 'code' => C06ObservationKedatanganIgd::KODE_SURAT_RUJUKAN,
                'valueBoolean' => $membawaSuratRujukan,
                'note' => trim((string) ($pengkajianPerawatan['caraMasukIgdDesc'] ?? '')) ?: null,
                'tampil' => ($membawaSuratRujukan ? 'Ya' : 'Tidak') . ' (cara masuk: ' . $pengkajianPerawatan['caraMasukIgd'] . ')'];
        }

        ['tingkat' => $tingkatTriase, 'sumber' => $sumberTriase] = C06ObservationKedatanganIgd::tingkatTriase($dataKunjunganUgd);
        $kondisiTibaTriase = C06ObservationKedatanganIgd::triase($tingkatTriase);
        if ($kondisiTibaTriase !== null) {
            $rencanaKedatanganUgd['triase'] = ['label' => 'Kondisi tiba (triase)', 'code' => C06ObservationKedatanganIgd::KODE_TRIASE,
                'valueCodeableConcept' => $kondisiTibaTriase,
                'tampil' => $kondisiTibaTriase['text'] . ' · ' . $kondisiTibaTriase['code'] . ' · dari ' . $sumberTriase];
        }

        return $rencanaKedatanganUgd;
    }
}
