<?php

namespace App\Services\SatuSehat\Kirim\Ri;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 2. Encounter → Encounter (class IMP, lokasi = kamar)
// │ Jalur       : RI
// │ Arah data   : datadaftarri_json (regNo, drId DPJP, entryDate, roomId) · rsmst_rooms.room_uuid ·
// │               rsmst_trfrooms (riwayat kamar → Encounter.location dibangun ulang utuh, sidik encounterRoomsSidik;
// │               aturannya di App\Services\TempatTidur\UpdateTtSatuSehat)
// │ Menunjuk ke : Patient · Practitioner DPJP + rawat gabung · Location kamar · ServiceRequest rujukan IGD → RI & rujukan masuk
// │               antar-RS (basedOn, bila ada — BasedOnRujukanMasukTrait)
// │ Urutan kirim: PERTAMA
// │ Simpan key  : satusehat.encounterId · encounterInProgress · encounterRooms · encounterFinished · rujukanRawatInapId
// │               · encounterDpjpSidik (DPJP Utama → ATND, rawat gabung → SPRF dari Leveling Dokter; SidikDpjpRiTrait)
// │ Dipakai oleh: kartu umum (jalur RI)
// │ Catatan     : dipindah dari kartu Volt ri/satu-sehat/⚡kirim-encounter (2026-12-20), logika sama: buat (arrived,
// │               start = entryDate) → in-progress di kamar pertama → tiap PINDAH KAMAR kamar lama ditutup
// │               (completed, end = jam masuk kamar baru) & kamar baru ditambahkan. Tautan UGD → RI lewat tabel kasir
// │               (RujukanRawatInapTrait). Tambahan model langkah: cari identifier `RI-{riHdrNo}` sebelum POST.
// └─────────────────────────────────────────────────────────────────────────

use App\Http\Traits\SATUSEHAT\EncounterTrait;
use App\Http\Traits\SATUSEHAT\RujukanRawatInapTrait;
use App\Http\Traits\Txn\Ugd\EmrUGDTrait;
use App\Services\SatuSehat\BatalLayanan\TundaBatalEncounterTrait;
use App\Services\SatuSehat\HasilKirim;
use App\Services\SatuSehat\Kirim\BasedOnRujukanMasukTrait;
use App\Services\SatuSehat\Kirim\KeadaanKartu;
use App\Services\SatuSehat\Kirim\KonteksKirim;
use App\Services\SatuSehat\Kirim\LangkahKirim;
use App\Services\TempatTidur\UpdateTtSatuSehat;
use App\Support\IhsPasienSatuSehat;
use App\Support\TaskIdAntrean;
use Carbon\Carbon;

/** Kunjungan rawat inap (Encounter IMP): dibuat → in-progress di kamar → riwayat kamar disamakan tiap berubah. */
class EncounterRi extends LangkahKirim
{
    // EmrUGDTrait HANYA untuk RujukanRawatInapTrait (baca/tulis dokumen UGD asal).
    use EncounterTrait, RujukanRawatInapTrait, EmrUGDTrait, BasedOnRujukanMasukTrait, SidikDpjpRiTrait, TundaBatalEncounterTrait;

    public function __construct(protected SumberDataRi $sumberDataRi, protected UpdateTtSatuSehat $updateTtSatuSehat) {}

    public function nama(): string
    {
        return 'encounter';
    }

    public function judul(): string
    {
        return 'Kunjungan Rawat Inap (Encounter)';
    }

    public function keterangan(): string
    {
        return 'Kunjungan rawat inap — akar, wajib pertama. Pindah kamar dikirim lewat kartu ini.';
    }

    public function keyMilik(): array
    {
        return ['encounterId', 'encounterInProgress', 'encounterRooms', 'encounterRoomsSidik', 'encounterFinished', 'encounterSelesaiSidik', 'encounterDpjpSidik', 'rujukanRawatInapId', 'encounterDibatalkan', 'rujukanInternalDicabutId', 'rujukanInternalDicabut'];
    }

    /** encounter & encounter-selesai sama-sama mengubah Encounter → satu kunci. */
    public function namaKunci(): string
    {
        return 'encounter';
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        // Kunjungan dibatalkan (Task 99 RI, padanan UGD) — patokan batal di SATUSEHAT; Batal kasir RI hanya
        // administrasi & bisa dikembalikan. Belum terkirim → tak dikirim; sudah terkirim → PUT cancelled.
        if (TaskIdAntrean::waktuTask99($konteks->dataKunjungan) !== '') {
            return $this->batalkanLewatTask99Ri($konteks);
        }
        // Mode periksa (kartu kuning): hanya DPJP/rawat gabung yang diperiksa lewat kirim(); riwayat kamar & rujukan
        // diperiksa keadaan(). Berhenti di sini supaya tak ada pencarian IHS / tulis DB apa pun.
        if ($this->modePeriksaPerubahan) {
            if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress')) {
                $this->perbaruiDpjpRi($konteks, (string) $konteks->satuSehat('encounterId'), false);
            }

            return HasilKirim::sudahTerkirim('');
        }

        // Pasien rujukan masuk RAWAT INAP dikirim RS perujuk sebelum nomor rujukannya terbit → Encounter terkirim
        // tanpa basedOn. Ditautkan belakangan di sini (kartu kuning "Perlu update" → Kirim) lewat PUT Encounter.
        $hasilTautanRujukanMasuk = null;
        if ($konteks->satuSehat('encounterId') && $this->rujukanMasukBelumTertaut($konteks->dataKunjungan)) {
            $hasilTautanRujukanMasuk = $this->tautkanRujukanMasukKeEncounterTerkirim((string) $konteks->satuSehat('encounterId'), $konteks->dataKunjungan,
                fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataRi->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
        }
        // DPJP/rawat gabung (Leveling Dokter) berubah sesudah terkirim → PUT participant (manual saja).
        $hasilDpjp = ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress'))
            ? $this->perbaruiDpjpRi($konteks, (string) $konteks->satuSehat('encounterId'), false) : null;
        $hasilTautanSaja = fn(string $pesanSudahTerkirim): HasilKirim => match (true) {
            $hasilDpjp !== null && $hasilTautanRujukanMasuk === null => $hasilDpjp['dikirim'] ? HasilKirim::sukses("Encounter RI: {$hasilDpjp['pesan']}") : HasilKirim::info("{$pesanSudahTerkirim} {$hasilDpjp['pesan']}"),
            $hasilTautanRujukanMasuk === null => HasilKirim::sudahTerkirim($pesanSudahTerkirim),
            $hasilTautanRujukanMasuk['tertaut'] => HasilKirim::sukses('Encounter RI: ' . $hasilTautanRujukanMasuk['pesan'] . '.'),
            default => HasilKirim::peringatan('Encounter RI sudah terkirim, ' . $hasilTautanRujukanMasuk['pesan']),
        };

        $dataKunjunganRi = $konteks->dataKunjungan;
        $kamarSekarang = (string) ($dataKunjunganRi['roomId'] ?? '');
        $riwayatKamarList = $this->updateTtSatuSehat->riwayatKamar($konteks->noKunjungan);
        if ($konteks->satuSehat('encounterFinished')) {
            return $hasilTautanSaja('Encounter RI sudah finished — riwayat kamar tidak dikirim lagi.');
        }
        if ($konteks->satuSehat('encounterId') && $konteks->satuSehat('encounterInProgress') && !$this->updateTtSatuSehat->berubah($konteks, $riwayatKamarList)) {
            return $hasilTautanSaja('Encounter RI sudah terkirim (in-progress, riwayat kamar sudah sama).');
        }
        $peringatanRujukanMasukAwal = ($hasilTautanRujukanMasuk !== null && !$hasilTautanRujukanMasuk['tertaut']) ? $hasilTautanRujukanMasuk['pesan'] : '';

        $ihsPasien = $this->pastikanIhsPasien($dataKunjunganRi);
        $ihsKamar = $this->sumberDataRi->ihsKamar($kamarSekarang)
            ?: throw new \DomainException('Kamar belum punya Location UUID. Daftarkan kamar sebagai Location SATUSEHAT dulu di Master Kamar.');
        // period.start wajib — kosong ditolak, bukan diisi jam sekarang.
        $tanggalMasukRi = $this->sumberDataRi->tanggal((string) ($dataKunjunganRi['entryDate'] ?? ''), 'Tanggal masuk rawat inap (entry_date)');
        // DPJP = Leveling Dokter Utama; belum diisi perawat → dokter perujuk (drId) sementara.
        $dpjpAwal = $this->ihsDpjpAwalRi($dataKunjunganRi, $tanggalMasukRi->toIso8601String());
        $ihsDpjp = $dpjpAwal['ihs'] ?: throw new \DomainException('Dokter (DPJP) IHS Number kosong.');

        $catatanTautanUgd = '';
        $peringatanRujukanMasuk = $peringatanRujukanMasukAwal;
        $catatanPulih = '';
        if (!$konteks->satuSehat('encounterId')) {
            $encounterLama = $this->cariEncounterLewatIdentifier($konteks->noKunjungan);
            if ($encounterLama !== null) {
                $statusEncounterLama = (string) ($encounterLama['status'] ?? '');
                $konteks->simpan([
                    'encounterId' => $encounterLama['id'],
                    'encounterInProgress' => in_array($statusEncounterLama, ['in-progress', 'finished'], true),
                    'encounterFinished' => $statusEncounterLama === 'finished',
                    // Kamar yang sudah tercatat di Encounter itu — supaya tidak dikira pindah kamar.
                    'encounterRooms' => $this->sumberDataRi->kamarDariLokasi(array_map(
                        fn($lokasiEncounter) => basename((string) ($lokasiEncounter['location']['reference'] ?? '')), (array) ($encounterLama['location'] ?? []))),
                ]);
                $catatanPulih = ' (dipulihkan dari SATUSEHAT, tidak dikirim ulang)';
            } else {
                // Pasien pindahan UGD → basedOn rujukan rawat inap dari Encounter UGD; tidak → Encounter biasa.
                $tautanRujukanUgd = $this->rujukanRawatInapDariUgd($konteks->noKunjungan, $tanggalMasukRi->toIso8601String(),
                    $ihsDpjp, $dpjpAwal['nama']);
                $catatanTautanUgd = $tautanRujukanUgd['catatan'];
                if ($tautanRujukanUgd['id'] !== null) {
                    $konteks->simpan(['rujukanRawatInapId' => $tautanRujukanUgd['id']]);
                    $catatanTautanUgd = 'tertaut ke IGD (UGD #' . $tautanRujukanUgd['ugdRjNo'] . ')';
                }
                // Pasien rujukan masuk antar-RS yang didaftarkan LANGSUNG ke RI (node rujukanMasuk ditulis
                // Pendaftaran RI dari janji rawat inap) → basedOn rujukan resminya. Pasien pindahan UGD tidak
                // membawa node ini lagi: Encounter RI-nya cukup menunjuk rujukan internal UGD → RI di atas.
                $rujukanMasukRi = $this->serviceRequestRujukanMasuk($dataKunjunganRi,
                    fn(string $serviceRequestId, string $noRujukan) => $this->sumberDataRi->catatRujukanResmi($konteks->noKunjungan, $serviceRequestId, $noRujukan));
                $peringatanRujukanMasuk = $rujukanMasukRi['peringatan'];
                $responsEncounterBaru = $this->createNewEncounter([
                    'basedOn' => $tautanRujukanUgd['id'],
                    'serviceRequestId' => $rujukanMasukRi['serviceRequestId'],
                    'encounterId' => 'RI-' . $konteks->noKunjungan,
                    'patientId' => $ihsPasien,
                    'patientName' => (string) ($dataKunjunganRi['regName'] ?? ''),
                    'practitionerId' => $ihsDpjp,
                    'practitionerName' => $dpjpAwal['nama'],
                    'locationId' => $ihsKamar,
                    'class_code' => 'IMP',
                    'startDate' => $tanggalMasukRi->toIso8601String(),
                ]);
                // Simpan SEGERA: bila in-progress di bawah gagal, id ini tetap tercatat.
                $konteks->simpan(['encounterId' => $responsEncounterBaru['id'] ?? throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Encounter.')]);
            }
        }

        $encounterId = (string) $konteks->satuSehat('encounterId');
        $catatanKamar = '';
        $baruMasukKamar = !$konteks->satuSehat('encounterInProgress');
        if ($baruMasukKamar) {
            $this->kirimMasukKamarPertama($konteks, $tanggalMasukRi, $ihsKamar, $kamarSekarang);
        }
        // Pindah kamar / koreksi Administrasi Kamar (hapus lalu entri ulang, ubah tanggal): Encounter.location
        // dibangun ulang UTUH dari rsmst_trfrooms — bukan ditambah — supaya kamar salah ikut terhapus.
        if ($this->updateTtSatuSehat->berubah($konteks, $riwayatKamarList)) {
            $this->sinkronkanRiwayatKamar($konteks, $encounterId, $riwayatKamarList);
            $catatanKamar = ' — riwayat kamar dikirim (' . count($riwayatKamarList) . ' kamar, terakhir ' . ((string) ($dataKunjunganRi['roomDesc'] ?? '') ?: $kamarSekarang) . ')';
        }

        // Encounter baru masuk kamar di kiriman ini → DPJP berikutnya / rawat gabung yang sudah ada langsung dilengkapi.
        if ($baruMasukKamar) {
            $hasilDpjp = $this->perbaruiDpjpRi($konteks, $encounterId, true);
        }
        $catatanDpjp = $hasilDpjp !== null ? " — {$hasilDpjp['pesan']}" : '';

        $tautanUgdBelum = $catatanTautanUgd !== '' && !$konteks->satuSehat('rujukanRawatInapId');
        $pesanHasilEncounter = "Encounter RI dikirim: {$encounterId}{$catatanPulih}{$catatanKamar}{$catatanDpjp}" . ($catatanTautanUgd !== '' ? " — {$catatanTautanUgd}" : '')
            . ($peringatanRujukanMasuk !== '' ? " — {$peringatanRujukanMasuk}" : '');

        return ($tautanUgdBelum || $peringatanRujukanMasuk !== '') ? HasilKirim::peringatan($pesanHasilEncounter) : HasilKirim::sukses($pesanHasilEncounter . '.');
    }

    public function teksPratinjauKosong(): string
    {
        return 'Data kunjungan belum lengkap — lihat pesan saat menekan Kirim.';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $dataKunjunganRi = $konteks->dataKunjungan;
        $tanggalMasukRiTeks = trim((string) ($dataKunjunganRi['entryDate'] ?? ''));
        $kamarSekarang = (string) ($dataKunjunganRi['roomId'] ?? '');

        return [
            ['label' => 'Pasien', 'nilai' => (string) ($dataKunjunganRi['regName'] ?? '-'), 'ket' => 'No. RM ' . ($dataKunjunganRi['regNo'] ?? '-')],
            ['label' => 'DPJP / rawat gabung', 'nilai' => $this->teksPratinjauDpjpRi($dataKunjunganRi, $tanggalMasukRiTeks),
             'ket' => 'dari Leveling Dokter (Pengkajian Awal); belum ada DPJP Utama → dokter perujuk sementara'],
            ['label' => 'Waktu mulai (period.start)', 'nilai' => $tanggalMasukRiTeks ?: '(KOSONG — Kirim akan ditolak)',
             'ket' => $tanggalMasukRiTeks ? 'status arrived (tanggal masuk rawat inap)' : 'betulkan dulu di pendaftaran'],
            ['label' => 'Kamar sekarang', 'nilai' => ((string) ($dataKunjunganRi['roomDesc'] ?? '') ?: '-'),
             'ket' => $this->sumberDataRi->ihsKamar($kamarSekarang) !== '' ? 'Location terdaftar' : 'Location UUID kosong — daftarkan di Master Kamar'],
            ['label' => 'Kelas kunjungan', 'nilai' => 'IMP (rawat inap)'],
        ];
    }

    private function teksPratinjauDpjpRi(array $dataKunjunganRi, string $tanggalMasukRiTeks): string
    {
        if ($tanggalMasukRiTeks === '') {
            return (string) ($dataKunjunganRi['drDesc'] ?? '-');
        }
        try {
            $mulaiRawatIso = $this->sumberDataRi->tanggal($tanggalMasukRiTeks, 'Tanggal masuk rawat inap (entry_date)')->toIso8601String();
        } catch (\DomainException) {
            return (string) ($dataKunjunganRi['drDesc'] ?? '-');
        }
        ['pesertaList' => $pesertaList, 'dokterTanpaIhsList' => $dokterTanpaIhsList] = $this->pesertaEncounterRi($dataKunjunganRi, $mulaiRawatIso);

        return ($pesertaList === [] ? '-' : $this->teksPesertaRi($pesertaList))
            . ($dokterTanpaIhsList === [] ? '' : ' (belum ber-IHS: ' . implode(', ', $dokterTanpaIhsList) . ')');
    }

    /** Ber-sidik: DPJP/rawat gabung berubah sesudah terkirim → kartu kuning "Kirim Update" (SidikDpjpRiTrait). */
    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        $waktuTask99 = TaskIdAntrean::waktuTask99($konteks->dataKunjungan);
        if ($waktuTask99 !== '') {
            // Batal Transfer: rujukan internal yang ditunjuk kunjungan ini harus dicabut (revoked) dulu.
            $rujukanInternalDicabutId = (string) $konteks->satuSehat('rujukanInternalDicabutId', '');
            if ($rujukanInternalDicabutId !== '' && !$konteks->satuSehat('rujukanInternalDicabut')) {
                return new KeadaanKartu(terkirim: $encounterId !== '', labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                    KeadaanKartu::catatan("Transfer dibatalkan (Batal Layanan, {$waktuTask99}) — rujukan internal {$rujukanInternalDicabutId} perlu dicabut"
                        . ($encounterId !== '' ? " dan Encounter {$encounterId} perlu dibatalkan" : '') . ' di SATUSEHAT.', 'peringatan'),
                ]);
            }
            if ($encounterId === '') {
                return new KeadaanKartu(bisaDikirim: false, labelTombol: 'Tidak dikirim',
                    catatanList: [KeadaanKartu::catatan("Kunjungan dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter tidak dikirim.", 'biasa')]);
            }
            if ($konteks->satuSehat('encounterDibatalkan')) {
                return new KeadaanKartu(terkirim: true, bisaDikirim: false, labelTombol: 'Dibatalkan', catatanList: [
                    KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                    KeadaanKartu::catatan('Dibatalkan di SATUSEHAT (cancelled) karena Batal Layanan.', 'biasa'),
                ]);
            }

            return new KeadaanKartu(terkirim: true, labelTombol: 'Batalkan', perluUpdate: true, teksBadge: 'Perlu dibatalkan', catatanList: [
                KeadaanKartu::catatan("ID: {$encounterId}", 'sukses'),
                KeadaanKartu::catatan("Kunjungan dibatalkan (Batal Layanan, {$waktuTask99}) — Encounter perlu dibatalkan di SATUSEHAT.", 'peringatan'),
            ]);
        }
        $masukKamar = (bool) $konteks->satuSehat('encounterInProgress');
        $kamarSekarang = (string) ($konteks->dataKunjungan['roomId'] ?? '');
        $kamarTercatatList = (array) $konteks->satuSehat('encounterRooms', []);
        $riwayatKamarBerubah = $encounterId !== '' && $masukKamar && $this->updateTtSatuSehat->berubah($konteks, $this->updateTtSatuSehat->riwayatKamar($konteks->noKunjungan));
        $pindahKamarBelumDikirim = $riwayatKamarBerubah && !$konteks->satuSehat('encounterFinished');

        $catatanList = [];
        if ($encounterId !== '') {
            $statusTerakhir = $konteks->satuSehat('encounterFinished') ? 'finished' : ($masukKamar ? 'in-progress' : 'arrived');
            $catatanList[] = KeadaanKartu::catatan("ID: {$encounterId} · {$statusTerakhir} · " . count($kamarTercatatList) . ' kamar tercatat', 'sukses');
        }
        if ($pindahKamarBelumDikirim) {
            $catatanList[] = KeadaanKartu::catatan('Riwayat kamar berubah (pindah / koreksi kamar, sekarang ' . ((string) ($konteks->dataKunjungan['roomDesc'] ?? '') ?: $kamarSekarang)
                . ') — belum dikirim. Terkirim otomatis lewat antrean ±10 menit sesudah perubahan.', 'peringatan');
        } elseif ($riwayatKamarBerubah) {
            $catatanList[] = KeadaanKartu::catatan('Riwayat kamar berubah sesudah Encounter finished — tidak dikirim lagi.', 'biasa');
        }
        // Pasien rujukan masuk rawat inap yang Encounter-nya terkirim tanpa basedOn ke rujukan resmi → kuning.
        $rujukanMasukBelumTertaut = $encounterId !== '' && $this->rujukanMasukBelumTertaut($konteks->dataKunjungan);
        if ($rujukanMasukBelumTertaut) {
            $catatanList[] = KeadaanKartu::catatan('Rujukan resmi RS perujuk belum tertaut (basedOn) — kirim ulang setelah nomor rujukannya terbit.', 'peringatan');
        }

        return new KeadaanKartu(
            terkirim: $encounterId !== '' && $masukKamar,
            labelTombol: match (true) {
                $rujukanMasukBelumTertaut => 'Tautkan Rujukan',
                $encounterId === '' => 'Kirim',
                !$masukKamar => 'Kirim Lanjutan',
                $pindahKamarBelumDikirim => 'Kirim Pindah Kamar',
                default => 'Terkirim',
            },
            catatanList: $catatanList,
            perluUpdate: $pindahKamarBelumDikirim || $rujukanMasukBelumTertaut,
        );
    }

    /** Task 99 RI: Encounter terkirim → cancelled (helper bersama EncounterTrait::batalkanEncounterTerkirim). */
    private function batalkanLewatTask99Ri(KonteksKirim $konteks): HasilKirim
    {
        // Batal Transfer: rujukan internal (ServiceRequest di Encounter asal) dicabut lebih dulu — Batal Transfer
        // memindahkan id-nya ke `rujukanInternalDicabutId` kunjungan ini. Tetap dijalankan walau Encounter tujuan
        // belum pernah terkirim (rujukan terbit tapi POST Encounter-nya gagal).
        $catatanRujukanDicabut = '';
        $rujukanInternalDicabutId = (string) $konteks->satuSehat('rujukanInternalDicabutId', '');
        if ($rujukanInternalDicabutId !== '' && !$konteks->satuSehat('rujukanInternalDicabut')) {
            $this->cabutServiceRequest($rujukanInternalDicabutId);
            $konteks->simpan(['rujukanInternalDicabut' => now()->format('d/m/Y H:i:s')]);
            $catatanRujukanDicabut = " Rujukan internal {$rujukanInternalDicabutId} dicabut (revoked).";
        }

        $hasilTundaBatalEncounter = $this->tundaBatalEncounterBilaLayananBelumBeres($konteks);
        if ($hasilTundaBatalEncounter !== null) {
            return $hasilTundaBatalEncounter;
        }

        $encounterId = (string) $konteks->satuSehat('encounterId', '');
        if ($encounterId === '') {
            // Terkirim tapi id-nya tak sempat tersimpan → dipulihkan dulu supaya ikut dibatalkan.
            $encounterId = (string) ($this->cariEncounterLewatIdentifier($konteks->noKunjungan)['id'] ?? '');
            if ($encounterId !== '') {
                $konteks->simpan(['encounterId' => $encounterId]);
            }
        }
        if ($encounterId === '') {
            return $catatanRujukanDicabut !== ''
                ? HasilKirim::sukses('Kunjungan dibatalkan (Batal Layanan) — Encounter RI belum pernah dikirim.' . $catatanRujukanDicabut)
                : HasilKirim::dilewati('Kunjungan dibatalkan (Batal Layanan) — Encounter RI tidak dikirim ke SATUSEHAT.');
        }
        if ($konteks->satuSehat('encounterDibatalkan')) {
            return HasilKirim::sudahTerkirim('Encounter RI sudah dibatalkan di SATUSEHAT (Batal Layanan).');
        }

        $this->batalkanEncounterTerkirim($encounterId, $this->sumberDataRi->tanggal(TaskIdAntrean::waktuTask99($konteks->dataKunjungan), 'Waktu Task 99'));
        $konteks->simpan(['encounterDibatalkan' => now()->format('d/m/Y H:i:s')]);

        return HasilKirim::sukses("Encounter RI {$encounterId} dibatalkan di SATUSEHAT (Batal Layanan)." . $catatanRujukanDicabut);
    }

    // ───────────────────────────── dipakai juga EncounterSelesaiRi ─────────────────────────────

    /** in-progress di kamar pertama, mulai = tgl masuk; kamar dicatat supaya pindah kamar terdeteksi. */
    protected function kirimMasukKamarPertama(KonteksKirim $konteks, Carbon $tanggalMasukRi, string $ihsKamar, string $kamarSekarang): void
    {
        $this->startRoomEncounter((string) $konteks->satuSehat('encounterId'), ['startDate' => $tanggalMasukRi->toIso8601String(), 'locationId' => $ihsKamar]);
        $konteks->simpan(['encounterInProgress' => true, 'encounterRooms' => $kamarSekarang !== '' ? [$kamarSekarang] : []]);
    }

    /**
     * Encounter.location disamakan dengan riwayat kamar (aturannya di App\Services\TempatTidur\UpdateTtSatuSehat):
     * GET Encounter → location dirakit ulang utuh → PUT, lalu sidiknya disimpan. HTTP lewat trait langkah ini
     * (kunci MesinKirim, konversi UTC, mode periksa-perubahan tetap berlaku).
     *
     * @param list<array{roomId: string, mulai: string}> $riwayatKamarList
     */
    protected function sinkronkanRiwayatKamar(KonteksKirim $konteks, string $encounterId, array $riwayatKamarList): void
    {
        $encounterTersimpan = $this->getEncounter($encounterId);
        $encounterTersimpan['location'] = $this->updateTtSatuSehat->lokasiEncounter((array) ($encounterTersimpan['location'] ?? []), $riwayatKamarList);
        $this->makeRequest('put', "Encounter/{$encounterId}", $encounterTersimpan);
        $konteks->simpan($this->updateTtSatuSehat->keyTerkirim($riwayatKamarList));
    }

    // ───────────────────────────────────────── bantuan ─────────────────────────────────────────

    /** IHS pasien; kosong → cari/daftarkan dengan aturan pengaman Master Pasien. Gangguan = sementara, data = berhenti. */
    private function pastikanIhsPasien(array $dataKunjunganRi): string
    {
        $ihsPasien = $this->sumberDataRi->ihsPasien($dataKunjunganRi);
        $regNo = (string) ($dataKunjunganRi['regNo'] ?? '');
        if ($ihsPasien !== '' || $regNo === '') {
            return $ihsPasien ?: throw new \DomainException('Patient IHS Number kosong — No. RM tidak ada.');
        }

        $hasilCariIhsPasien = (new IhsPasienSatuSehat())->pastikanDariMaster($regNo);
        $ihsPasien = (string) ($hasilCariIhsPasien['ihs'] ?? '');
        if ($ihsPasien !== '') {
            return $ihsPasien;
        }
        if (($hasilCariIhsPasien['status'] ?? null) === IhsPasienSatuSehat::GAGAL) {
            throw new \RuntimeException('Patient IHS Number belum didapat - ' . $hasilCariIhsPasien['pesan']);
        }
        throw new \DomainException('Patient IHS Number kosong. ' . ($hasilCariIhsPasien['pesan'] ?? 'Daftarkan pasien ke SATUSEHAT dulu via Master Pasien.'));
    }

    /** Encounter ber-identifier `RI-{riHdrNo}` yang SUDAH ada di SATUSEHAT, atau null. Hanya GET. */
    private function cariEncounterLewatIdentifier(string $noKunjungan): ?array
    {
        $sistemIdentifier = 'http://sys-ids.kemkes.go.id/encounter/' . $this->organizationId;
        $nilaiIdentifier = 'RI-' . $noKunjungan;
        try {
            $bundleEncounterIdentifier = $this->makeRequest('get', 'Encounter?identifier=' . rawurlencode("{$sistemIdentifier}|{$nilaiIdentifier}"));
        } catch (\Throwable) {
            return null;
        }
        foreach ($bundleEncounterIdentifier['entry'] ?? [] as $entriBundleEncounter) {
            $encounter = $entriBundleEncounter['resource'] ?? [];
            foreach ($encounter['identifier'] ?? [] as $identifierEncounter) {
                if (($identifierEncounter['system'] ?? '') === $sistemIdentifier && ($identifierEncounter['value'] ?? '') === $nilaiIdentifier && !empty($encounter['id'])) {
                    return $encounter;
                }
            }
        }

        return null;
    }
}
