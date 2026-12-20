<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 6. Rencana → Goal (Tujuan Perawatan, kategori nursing) + CarePlan (Instruksi Medik dan Keperawatan)
// │ Jalur       : RJ · UGD (kelas turunan Rj\AsuhanKeperawatanRj, Ugd\AsuhanKeperawatanUgd)
// │ Arah data   : asuhanKeperawatan[] (modul Asuhan Keperawatan EMR) — per entri:
// │                 perencanaanLuaran.kriteriaHasilDipilih (SLKI) → Goal.description (teks)
// │                 diagKepId/diagKepDesc + perumusanDiagnosis.rumusanDiagnosis (SDKI) · perencanaanIntervensi.tindakanDipilih
// │                 (SIKI) · implementasi[] (tindakan dilakukan + skor evaluasi) → CarePlan title/description/activity
// │                 tglAsuhanKeperawatan → Goal.startDate & CarePlan.created
// │ Menunjuk ke : Patient · Encounter (CarePlan) · Practitioner (perawat penulis entri → Perawat Penerima → dokter)
// │ Urutan kirim: sesudah Encounter; tiap entri Goal dulu, lalu CarePlan yang merujuk Goal-nya
// │ Simpan key  : satusehat.asuhanKeperawatanIdPerItem · asuhanKeperawatanSidikPerItem (kunci "goal|…" / "careplan|…")
// │               · asuhanKeperawatanDibatalkan
// │ Catatan     : Playbook IGD v6.1 bab 9 & 11 / RJ v7.0 bab 7 & 9. SDKI/SIKI/SLKI tak punya kode di SATUSEHAT →
// │               dikirim sebagai TEKS (diuji staging 2026-12-20: Goal description teks & CarePlan teks diterima 201).
// │               Entri berubah (mis. implementasi baru) → sidik → PUT. Entri dihapus di EMR → Goal & CarePlan
// │               entered-in-error. Kunci entri = jam entri + kode SDKI (entri tak punya id).
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use Carbon\Carbon;

/**
 * Asuhan keperawatan → SATUSEHAT. Logika bersama RJ & UGD; kelas turunan hanya memberi kategori CarePlan dan
 * sumber data jalurnya. OPSIONAL: tanpa entri = dilewati.
 */
abstract class LangkahAsuhanKeperawatan extends LangkahKirim
{
    private const AWALAN_GOAL = 'goal|';
    private const AWALAN_CAREPLAN = 'careplan|';

    /** Kategori CarePlan per jalur (UGD: Kemkes TK000068; RJ: SNOMED 736271009). */
    abstract protected function kategoriCarePlan(): array;

    abstract protected function ihsPasien(array $dataKunjungan): string;

    abstract protected function ihsPerawatPenerimaAtauDokter(array $dataKunjungan): string;

    abstract protected function tanggal(string $teksTanggal, string $namaData): Carbon;

    public function nama(): string
    {
        return 'asuhan-keperawatan';
    }

    public function judul(): string
    {
        return 'Asuhan Keperawatan';
    }

    public function keterangan(): string
    {
        return 'Tujuan perawatan (Goal, luaran SLKI) & instruksi keperawatan (CarePlan, SDKI + SIKI) per entri, opsional.';
    }

    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['asuhanKeperawatanIdPerItem', 'asuhanKeperawatanSidikPerItem', 'asuhanKeperawatanDibatalkan'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $entriAsuhanKeperawatanPerKunci = $this->entriAsuhanKeperawatan($dataKunjungan);
        $kunciEntriDihapusList = $this->kunciEntriTerkirimYangDihapus($konteks, $entriAsuhanKeperawatanPerKunci);
        if ($entriAsuhanKeperawatanPerKunci === [] && $kunciEntriDihapusList === []) {
            return HasilKirim::dilewati('Belum ada entri Asuhan Keperawatan (opsional) — dilewati.');
        }
        if ($this->modePeriksaPerubahan && $kunciEntriDihapusList !== []) {
            $this->laporPemeriksaan(0, count($kunciEntriDihapusList));
        }

        $itemPerKunci = [];
        $jumlahEntriTanpaJam = 0;
        if ($entriAsuhanKeperawatanPerKunci !== []) {
            $ihsPasien = $this->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
            $ihsCadangan = $this->ihsPerawatPenerimaAtauDokter($dataKunjungan);
            foreach ($entriAsuhanKeperawatanPerKunci as $kunciEntri => $entriAsuhanKeperawatan) {
                $jamEntri = trim((string) ($entriAsuhanKeperawatan['tglAsuhanKeperawatan'] ?? ''));
                if ($jamEntri === '') {
                    $jumlahEntriTanpaJam++;
                    continue;
                }
                $waktuEntri = $this->tanggal($jamEntri, 'Tanggal Asuhan Keperawatan');
                $ihsPenulisEntri = IhsPetugas::dariKodeUser((string) ($entriAsuhanKeperawatan['petugasAsuhanKeperawatanCode'] ?? '')) ?: $ihsCadangan;
                if ($ihsPenulisEntri === '') {
                    throw new \DomainException('IHS perawat penulis askep, Perawat Penerima & dokter kosong — isi IHS di User Control atau dr_uuid di master dokter.');
                }
                $payloadGoal = $this->payloadGoal($entriAsuhanKeperawatan, $ihsPasien, $ihsPenulisEntri, $waktuEntri);
                if ($payloadGoal !== null) {
                    $itemPerKunci[self::AWALAN_GOAL . $kunciEntri] = $payloadGoal;
                }
                $itemPerKunci[self::AWALAN_CAREPLAN . $kunciEntri] = $this->payloadCarePlan($entriAsuhanKeperawatan, $ihsPasien, $encounterId,
                    $ihsPenulisEntri, $waktuEntri, $payloadGoal !== null ? self::AWALAN_GOAL . $kunciEntri : '');
            }
        }

        // Goal yang baru terbit di kiriman ini dirujuk CarePlan sesudahnya — id dicatat di sini saat terkirim.
        $idPerItemTersimpan = (array) $konteks->satuSehat('asuhanKeperawatanIdPerItem', []);
        $idGoalPerKunciItem = array_filter($idPerItemTersimpan, fn($kunciItem) => str_starts_with((string) $kunciItem, self::AWALAN_GOAL), ARRAY_FILTER_USE_KEY);
        $hasilPerItem = $this->kirimPerItem($idPerItemTersimpan, $itemPerKunci,
            function (array $itemKirim, string $kunciItem) use (&$idGoalPerKunciItem): string {
                if (str_starts_with($kunciItem, self::AWALAN_GOAL)) {
                    $idGoal = (string) ($this->makeRequest('post', '/Goal', $itemKirim)['id'] ?? '');
                    if ($idGoal !== '') {
                        $idGoalPerKunciItem[$kunciItem] = $idGoal;
                    }

                    return $idGoal;
                }
                $kunciGoalRujukan = (string) ($itemKirim['kunciGoalRujukan'] ?? '');
                unset($itemKirim['kunciGoalRujukan']);
                if ($kunciGoalRujukan !== '' && ($idGoalPerKunciItem[$kunciGoalRujukan] ?? '') !== '') {
                    $itemKirim['goal'] = [['reference' => 'Goal/' . $idGoalPerKunciItem[$kunciGoalRujukan]]];
                }

                return (string) ($this->makeRequest('post', '/CarePlan', $itemKirim)['id'] ?? '');
            },
            fn(array $idPerItem, array $sidikPerItem) => $konteks->simpan(['asuhanKeperawatanIdPerItem' => $idPerItem, 'asuhanKeperawatanSidikPerItem' => $sidikPerItem]),
            (array) $konteks->satuSehat('asuhanKeperawatanSidikPerItem', []));

        $jumlahEntriDibatalkan = $kunciEntriDihapusList === [] ? 0 : $this->batalkanEntriDihapus($konteks, $kunciEntriDihapusList);
        $pesanDibatalkan = $jumlahEntriDibatalkan > 0 ? " {$jumlahEntriDibatalkan} entri yang dihapus dibatalkan (entered-in-error)." : '';
        $pesanTanpaJam = $jumlahEntriTanpaJam > 0 ? " {$jumlahEntriTanpaJam} entri dilewati — tanggal asuhan keperawatan kosong." : '';

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
        }
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            if ($jumlahEntriDibatalkan > 0) {
                return HasilKirim::sukses(ltrim($pesanDibatalkan) . $pesanTanpaJam);
            }
            if ($jumlahEntriTanpaJam > 0 && $itemPerKunci === []) {
                throw new \DomainException('Tidak ada entri Asuhan Keperawatan yang bisa dikirim.' . $pesanTanpaJam);
            }

            return HasilKirim::sudahTerkirim('Semua entri Asuhan Keperawatan sudah terkirim.' . $pesanTanpaJam);
        }

        $pesanHasil = 'Asuhan Keperawatan terkirim (' . $this->ringkasPerItem($hasilPerItem, 'resource') . ').' . $pesanDibatalkan . $pesanTanpaJam;

        return $jumlahEntriTanpaJam > 0 ? HasilKirim::peringatan($pesanHasil) : HasilKirim::sukses($pesanHasil);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada entri Asuhan Keperawatan di EMR (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $idPerItem = (array) $konteks->satuSehat('asuhanKeperawatanIdPerItem', []);
        $pratinjauAsuhanKeperawatanList = [];
        foreach ($this->entriAsuhanKeperawatan($konteks->dataKunjungan) as $kunciEntri => $entriAsuhanKeperawatan) {
            $sudahTerkirim = isset($idPerItem[self::AWALAN_CAREPLAN . $kunciEntri]);
            $kriteriaHasilList = (array) ($entriAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] ?? []);
            $jumlahImplementasi = count((array) ($entriAsuhanKeperawatan['implementasi'] ?? []));
            $pratinjauAsuhanKeperawatanList[] = [
                'label' => trim(($entriAsuhanKeperawatan['tglAsuhanKeperawatan'] ?? '') . ' · ' . ($entriAsuhanKeperawatan['diagKepId'] ?? '') . ' '
                    . ($entriAsuhanKeperawatan['diagKepDesc'] ?? '')) . ($sudahTerkirim ? ' (terkirim)' : ''),
                'nilai' => (string) ($entriAsuhanKeperawatan['perumusanDiagnosis']['rumusanDiagnosis'] ?? ''),
                'ket' => ($kriteriaHasilList === [] ? 'tanpa luaran SLKI → tanpa Goal' : count($kriteriaHasilList) . ' kriteria hasil → Goal')
                    . ' · ' . count((array) ($entriAsuhanKeperawatan['perencanaanIntervensi']['tindakanDipilih'] ?? [])) . ' intervensi SIKI · '
                    . $jumlahImplementasi . ' implementasi → CarePlan',
            ];
        }

        return $pratinjauAsuhanKeperawatanList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $idPerItem = (array) $konteks->satuSehat('asuhanKeperawatanIdPerItem', []);
        $entriAsuhanKeperawatanPerKunci = $this->entriAsuhanKeperawatan($konteks->dataKunjungan);
        $jumlahEntriTerkirim = count(array_filter(array_keys($idPerItem), fn($kunciItem) => str_starts_with((string) $kunciItem, self::AWALAN_CAREPLAN)));
        $jumlahEntriBelum = count(array_filter(array_keys($entriAsuhanKeperawatanPerKunci), fn($kunciEntri) => !isset($idPerItem[self::AWALAN_CAREPLAN . $kunciEntri])));
        $jumlahEntriPerluBatal = count($this->kunciEntriTerkirimYangDihapus($konteks, $entriAsuhanKeperawatanPerKunci));
        $jumlahEntriDibatalkan = count((array) $konteks->satuSehat('asuhanKeperawatanDibatalkan', []));
        $tuntas = $jumlahEntriTerkirim > 0 && $jumlahEntriBelum === 0 && $jumlahEntriPerluBatal === 0;

        $catatanList = [];
        if ($jumlahEntriPerluBatal > 0) {
            $catatanList[] = KeadaanKartu::catatan("Perlu dibatalkan: {$jumlahEntriPerluBatal} entri dihapus di EMR.", 'peringatan');
        }
        if ($jumlahEntriTerkirim > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahEntriTerkirim} entri terkirim", 'sukses');
            if ($jumlahEntriBelum > 0) {
                $catatanList[] = KeadaanKartu::catatan("{$jumlahEntriBelum} entri belum dikirim.", 'peringatan');
            }
        }
        if ($jumlahEntriDibatalkan > 0) {
            $catatanList[] = KeadaanKartu::catatan("{$jumlahEntriDibatalkan} entri dibatalkan", 'biasa');
        }

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: $catatanList,
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * Entri ber-kunci stabil: jam entri + kode SDKI (entri tak punya id; hapus = array_splice → nomor urut bergeser).
     *
     * @return array<string, array>
     */
    private function entriAsuhanKeperawatan(array $dataKunjungan): array
    {
        $entriPerKunci = [];
        $jumlahPerKunci = [];
        foreach (array_values((array) ($dataKunjungan['asuhanKeperawatan'] ?? [])) as $entriAsuhanKeperawatan) {
            if (!is_array($entriAsuhanKeperawatan) || trim((string) ($entriAsuhanKeperawatan['diagKepId'] ?? '')) === '') {
                continue;
            }
            $kunciDasar = trim((string) ($entriAsuhanKeperawatan['tglAsuhanKeperawatan'] ?? '')) . '|' . trim((string) $entriAsuhanKeperawatan['diagKepId']);
            $entriPerKunci[$this->kunciUnik($kunciDasar, $jumlahPerKunci)] = $entriAsuhanKeperawatan;
        }

        return $entriPerKunci;
    }

    // ───────────────────────────────────────── payload ─────────────────────────────────────────

    /** Bab 9 Goal — luaran SLKI sebagai teks. Tanpa kriteria hasil dipilih → tidak ada Goal. */
    private function payloadGoal(array $entriAsuhanKeperawatan, string $ihsPasien, string $ihsPenulisEntri, Carbon $waktuEntri): ?array
    {
        $kriteriaHasilList = array_values(array_filter(array_map('trim', (array) ($entriAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] ?? []))));
        if ($kriteriaHasilList === []) {
            return null;
        }

        return [
            'resourceType' => 'Goal',
            'lifecycleStatus' => 'planned',
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/goal-category', 'code' => 'nursing', 'display' => 'Nursing']]]],
            'description' => ['text' => 'Luaran keperawatan (SLKI) ' . $this->namaLuaranSlki($entriAsuhanKeperawatan) . ': ' . implode('; ', $kriteriaHasilList)],
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'startDate' => $waktuEntri->format('Y-m-d'),
            'expressedBy' => ['reference' => "Practitioner/{$ihsPenulisEntri}"],
        ];
    }

    /** Bab 11 CarePlan — SDKI + SIKI + implementasi sebagai teks. kunciGoalRujukan diganti Goal/{id} saat dikirim. */
    private function payloadCarePlan(array $entriAsuhanKeperawatan, string $ihsPasien, string $encounterId, string $ihsPenulisEntri,
        Carbon $waktuEntri, string $kunciGoalRujukan): array
    {
        $kodeDiagnosaKeperawatan = trim((string) ($entriAsuhanKeperawatan['diagKepId'] ?? ''));
        $namaDiagnosaKeperawatan = trim((string) ($entriAsuhanKeperawatan['diagKepDesc'] ?? ''));
        $rumusanDiagnosis = trim((string) ($entriAsuhanKeperawatan['perumusanDiagnosis']['rumusanDiagnosis'] ?? '')) ?: $namaDiagnosaKeperawatan;
        $tindakanRencanaList = array_values(array_filter(array_map('trim', (array) ($entriAsuhanKeperawatan['perencanaanIntervensi']['tindakanDipilih'] ?? []))));
        $kriteriaHasilList = array_values(array_filter(array_map('trim', (array) ($entriAsuhanKeperawatan['perencanaanLuaran']['kriteriaHasilDipilih'] ?? []))));
        $implementasiList = array_values(array_filter((array) ($entriAsuhanKeperawatan['implementasi'] ?? []), 'is_array'));

        $bagianDeskripsiList = ["Diagnosa keperawatan (SDKI) {$kodeDiagnosaKeperawatan}: {$rumusanDiagnosis}."];
        if ($kriteriaHasilList !== []) {
            $bagianDeskripsiList[] = 'Luaran (SLKI) ' . $this->namaLuaranSlki($entriAsuhanKeperawatan) . ': ' . implode('; ', $kriteriaHasilList) . '.';
        }
        if ($tindakanRencanaList !== []) {
            $bagianDeskripsiList[] = 'Intervensi (SIKI) ' . $this->namaIntervensiSiki($entriAsuhanKeperawatan) . ': ' . implode('; ', $tindakanRencanaList) . '.';
        }

        // activity.detail.status WAJIB: rencana intervensi + satu activity per implementasi (selesai dilakukan).
        $activityList = [['detail' => [
            'status' => $implementasiList === [] ? 'not-started' : 'in-progress',
            'description' => $tindakanRencanaList === [] ? 'Rencana intervensi keperawatan sesuai diagnosa.' : 'Rencana intervensi: ' . implode('; ', $tindakanRencanaList),
        ]]];
        foreach ($implementasiList as $implementasi) {
            $tindakanDilakukanList = array_values(array_filter(array_map('trim', (array) ($implementasi['tindakanDilakukan'] ?? []))));
            $evaluasiList = [];
            foreach ((array) ($implementasi['skorEvaluasi'] ?? []) as $urutanKriteria => $skorKriteria) {
                if ((string) $skorKriteria !== '' && isset($kriteriaHasilList[$urutanKriteria])) {
                    $evaluasiList[] = $kriteriaHasilList[$urutanKriteria] . ' = skor ' . $skorKriteria;
                }
            }
            $activityList[] = ['detail' => [
                'status' => 'completed',
                'description' => trim(($implementasi['tglImpl'] ?? '') . ' ' . ($implementasi['petugasImpl'] ?? '')) . ' — '
                    . ($tindakanDilakukanList === [] ? 'implementasi' : 'dilakukan: ' . implode('; ', $tindakanDilakukanList))
                    . ($evaluasiList === [] ? '' : '. Evaluasi: ' . implode('; ', $evaluasiList)),
            ]];
        }

        $payloadCarePlan = [
            'resourceType' => 'CarePlan',
            'status' => 'active',
            'intent' => 'plan',
            'category' => [$this->kategoriCarePlan()],
            'title' => "Asuhan Keperawatan: {$kodeDiagnosaKeperawatan} {$namaDiagnosaKeperawatan}",
            'description' => implode(' ', $bagianDeskripsiList),
            'subject' => ['reference' => "Patient/{$ihsPasien}"],
            'encounter' => ['reference' => "Encounter/{$encounterId}"],
            'created' => $waktuEntri->toIso8601String(),
            'author' => ['reference' => "Practitioner/{$ihsPenulisEntri}"],
            'activity' => $activityList,
        ];
        if ($kunciGoalRujukan !== '') {
            $payloadCarePlan['kunciGoalRujukan'] = $kunciGoalRujukan;
        }

        return $payloadCarePlan;
    }

    private function namaLuaranSlki(array $entriAsuhanKeperawatan): string
    {
        return $this->namaDariMaster((array) ($entriAsuhanKeperawatan['diagKepJson']['slki'] ?? []));
    }

    private function namaIntervensiSiki(array $entriAsuhanKeperawatan): string
    {
        return $this->namaDariMaster((array) ($entriAsuhanKeperawatan['diagKepJson']['siki'] ?? []));
    }

    /** "L.08066 Tingkat Nyeri, …" dari salinan master diagnosa keperawatan di entri. */
    private function namaDariMaster(array $daftarMaster): string
    {
        $namaList = [];
        foreach ($daftarMaster as $itemMaster) {
            if (is_array($itemMaster) && trim((string) ($itemMaster['nama'] ?? '')) !== '') {
                $namaList[] = trim(($itemMaster['kode'] ?? '') . ' ' . $itemMaster['nama']);
            }
        }

        return implode(', ', $namaList);
    }

    // ───────────────────────────────────────── pembatalan ─────────────────────────────────────────

    /** Kunci entri yang punya resource terkirim tapi entrinya sudah tak ada di EMR. */
    private function kunciEntriTerkirimYangDihapus(KonteksKirim $konteks, array $entriAsuhanKeperawatanPerKunci): array
    {
        $kunciEntriTerkirimList = [];
        foreach (array_keys((array) $konteks->satuSehat('asuhanKeperawatanIdPerItem', [])) as $kunciItem) {
            $kunciItem = (string) $kunciItem;
            $kunciEntriTerkirimList[] = substr($kunciItem, strpos($kunciItem, '|') + 1);
        }

        return array_values(array_diff(array_unique($kunciEntriTerkirimList), array_map('strval', array_keys($entriAsuhanKeperawatanPerKunci))));
    }

    /** Goal & CarePlan entri yang dihapus → GET, status entered-in-error, PUT. Disimpan per entri. */
    private function batalkanEntriDihapus(KonteksKirim $konteks, array $kunciEntriDihapusList): int
    {
        $jumlahEntriDibatalkan = 0;
        foreach ($kunciEntriDihapusList as $kunciEntri) {
            $idPerItem = (array) $konteks->satuSehat('asuhanKeperawatanIdPerItem', []);
            $sidikPerItem = (array) $konteks->satuSehat('asuhanKeperawatanSidikPerItem', []);
            $idDibatalkanPerJenis = [];
            foreach (['CarePlan' => self::AWALAN_CAREPLAN, 'Goal' => self::AWALAN_GOAL] as $jenisResource => $awalanItem) {
                $idResource = (string) ($idPerItem[$awalanItem . $kunciEntri] ?? '');
                if ($idResource !== '') {
                    $this->tandaiSalahEntri($jenisResource, $idResource);
                    $idDibatalkanPerJenis[$jenisResource] = $idResource;
                }
                unset($idPerItem[$awalanItem . $kunciEntri], $sidikPerItem[$awalanItem . $kunciEntri]);
            }
            $asuhanKeperawatanDibatalkan = (array) $konteks->satuSehat('asuhanKeperawatanDibatalkan', []);
            // Waktu pencatatan pembatalan (bukan tanggal klinis) — pola Observasi Lanjutan / Laporan Operasi.
            $asuhanKeperawatanDibatalkan[$kunciEntri] = $idDibatalkanPerJenis + ['waktuBatal' => now()->format('d/m/Y H:i:s')];
            $konteks->simpan([
                'asuhanKeperawatanIdPerItem' => $idPerItem,
                'asuhanKeperawatanSidikPerItem' => $sidikPerItem,
                'asuhanKeperawatanDibatalkan' => $asuhanKeperawatanDibatalkan,
            ]);
            $jumlahEntriDibatalkan++;
        }

        return $jumlahEntriDibatalkan;
    }

    private function tandaiSalahEntri(string $jenisResource, string $idResource): void
    {
        $resourceTersimpan = $this->makeRequest('get', "/{$jenisResource}/{$idResource}");
        if (($resourceTersimpan['id'] ?? '') === '') {
            throw new \RuntimeException("{$jenisResource} {$idResource} tidak ditemukan di SATUSEHAT.");
        }
        $keyStatus = $jenisResource === 'Goal' ? 'lifecycleStatus' : 'status';
        if (($resourceTersimpan[$keyStatus] ?? '') === 'entered-in-error') {
            return;
        }
        unset($resourceTersimpan['meta']);
        $resourceTersimpan[$keyStatus] = 'entered-in-error';
        $this->makeRequest('put', "/{$jenisResource}/{$idResource}", $resourceTersimpan);
    }
}
