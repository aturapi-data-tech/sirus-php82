<?php

namespace App\Services\SatuSehat\Kirim;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : 3. Pemeriksaan → Observation persalinan (Playbook INC v2.8 bab 4–5, DATA IBU)
// │ Jalur       : UGD & RI (kelas dasar; subkelas Ugd\PersalinanUgd, Ri\PersalinanRi — beda akhiran key JSON)
// │ Arah data   : laporanPersalinanUGD[] (entri terakhir yang punya bayi lahir): bayi[].lahir (jam persalinan = kala III
// │               mulai), jenisPartus/indikasi/uraianTindakan (+ indikatorScUGD) → cara persalinan, plasentaLahirTgl
// │               (kala IV mulai), ttdCode (penolong & performer) · pengkajianAwalObstetriUGD[] (entri terakhir):
// │               gravida/para/abortus, hpht (usia kehamilan s.d. jam persalinan), hisMulai (kala I mulai)
// │ Menunjuk ke : Patient ibu · Encounter UGD · Practitioner (penanda tangan Laporan Persalinan → dokter UGD)
// │ Urutan kirim: sesudah Encounter
// │ Simpan key  : satusehat.persalinanIdPerItem · persalinanSidikPerItem (kunci per variabel)
// │ Catatan     : 2026-12-20. Kode dari playbook INC & Lampiran Terminologi INC (dibaca 2026-12-20; 10 Observation
// │               diterima staging 201 di Encounter IGD finished, 2026-12-20).
// │               Kala II (pembukaan lengkap) & keadaan ibu belum ada isiannya di SIRUS → tidak dikirim (dilaporkan).
// │               Data BAYI (APGAR, BB/PB, IMD) TIDAK di sini: subject-nya Patient bayi (didaftarkan dgn NIK ibu).
// │               Hanya entri ber-TTD; pemicu = TTD Laporan Persalinan. Isi berubah → sidik → PUT. OPSIONAL.
// └─────────────────────────────────────────────────────────────────────────

use App\Services\SatuSehat\HasilKirim;
use App\Support\IhsPetugas;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Persalinan (INC) data ibu: satu Observation per variabel, ditempel di Encounter ibu (UGD/RI). */
abstract class LangkahPersalinan extends LangkahKirim
{
    private const KATEGORI_SURVEY = [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/observation-category', 'code' => 'survey', 'display' => 'Survey']]]];

    /** Cara persalinan (LOINC 57071-3) — SNOMED dari playbook INC bab 5. */
    private const CARA_PERSALINAN = [
        'normal' => ['code' => '48782003', 'display' => 'Delivery normal', 'label' => 'Normal'],
        'vakum' => ['code' => '200138003', 'display' => 'Vacuum extractor delivery - delivered', 'label' => 'Vakum'],
        'forceps' => ['code' => '200130005', 'display' => 'Forceps delivery - delivered', 'label' => 'Forceps'],
        'sc' => ['code' => '200144004', 'display' => 'Deliveries by cesarean', 'label' => 'Sectio caesarea'],
    ];

    /** Penolong persalinan (OC000013) — Lampiran 2 INC. */
    private const PENOLONG_PERSALINAN = [
        'dokter' => ['system' => 'http://snomed.info/sct', 'code' => '309343006', 'display' => 'Physician Occupation', 'label' => 'Dokter'],
        'bidan' => ['system' => 'http://snomed.info/sct', 'code' => '309453006', 'display' => 'Registered midwife', 'label' => 'Bidan'],
    ];

    public function __construct(protected SumberDataKunjungan $sumberData) {}

    /** Akhiran key JSON modul dokumen per jalur: 'UGD' (laporanPersalinanUGD …) / 'RI' (laporanPersalinanRI …). */
    abstract protected function akhiranKeyJson(): string;

    /** IHS dokter kunjungan (UGD: dokter UGD; RI: DPJP) — cadangan performer bila penanda tangan belum ber-IHS. */
    abstract protected function ihsDokterKunjungan(array $dataKunjungan): string;


    public function nama(): string
    {
        return 'persalinan';
    }

    public function judul(): string
    {
        return 'Persalinan (Ibu)';
    }

    public function keterangan(): string
    {
        return 'Data persalinan ibu (INC): G-P-A, usia kehamilan, jam persalinan, cara persalinan, penolong, kala — opsional.';
    }

    protected function bisaPeriksaPerubahan(): bool
    {
        return true;
    }

    public function keyMilik(): array
    {
        return ['persalinanIdPerItem', 'persalinanSidikPerItem'];
    }

    public function kirim(KonteksKirim $konteks): HasilKirim
    {
        $encounterId = (string) $konteks->satuSehat('encounterId', '') ?: throw PrasyaratBelumTerkirim::encounter();
        $dataKunjungan = $konteks->dataKunjungan;
        $rencanaPersalinan = $this->rencanaPersalinan($dataKunjungan);
        if ($rencanaPersalinan === null) {
            return HasilKirim::dilewati('Belum ada Laporan Persalinan ber-TTD dengan jam bayi lahir (opsional) — dilewati.');
        }

        $ihsPasien = $this->sumberData->ihsPasien($dataKunjungan) ?: throw new \DomainException('Patient IHS Number kosong.');
        $ihsPerformer = IhsPetugas::dariKodeUser($rencanaPersalinan['kodePenandaTangan']) ?: $this->ihsDokterKunjungan($dataKunjungan)
            ?: throw new \DomainException('IHS penanda tangan Laporan Persalinan & dokter kunjungan kosong.');
        $waktuPersalinanIso = $rencanaPersalinan['waktuPersalinan']->toIso8601String();

        $itemPerKunci = [];
        foreach ($rencanaPersalinan['itemList'] as $kunciItem => $itemPersalinan) {
            $itemPerKunci[$kunciItem] = [
                'resourceType' => 'Observation',
                'status' => 'final',
                'category' => self::KATEGORI_SURVEY,
                'code' => ['coding' => [$itemPersalinan['kode']]],
                'subject' => ['reference' => "Patient/{$ihsPasien}"],
                'encounter' => ['reference' => "Encounter/{$encounterId}"],
                'performer' => [['reference' => "Practitioner/{$ihsPerformer}"]],
                'effectiveDateTime' => $waktuPersalinanIso,
                'issued' => $waktuPersalinanIso,
            ] + $itemPersalinan['nilai'];
        }

        $hasilPerItem = $this->kirimPerItem((array) $konteks->satuSehat('persalinanIdPerItem', []), $itemPerKunci,
            fn(array $itemKirim) => (string) ($this->makeRequest('post', '/Observation', $itemKirim)['id'] ?? ''),
            fn(array $idPerItem, array $sidikPerItem) => $konteks->simpan(['persalinanIdPerItem' => $idPerItem, 'persalinanSidikPerItem' => $sidikPerItem]),
            (array) $konteks->satuSehat('persalinanSidikPerItem', []));

        if ($hasilPerItem['tanpaIdList'] !== []) {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id (' . implode(', ', $hasilPerItem['tanpaIdList']) . ').');
        }
        $pesanTakTerkirim = $rencanaPersalinan['takTerkirimList'] === [] ? '' : ' Belum terkirim: ' . implode('; ', $rencanaPersalinan['takTerkirimList']) . '.';
        if ($hasilPerItem['jumlahBaru'] + $hasilPerItem['jumlahDiperbarui'] === 0) {
            return HasilKirim::sudahTerkirim('Data persalinan sudah terkirim.' . $pesanTakTerkirim);
        }

        return HasilKirim::sukses('Data persalinan terkirim (' . $this->ringkasPerItem($hasilPerItem, 'Observation') . ').' . $pesanTakTerkirim);
    }

    public function teksPratinjauKosong(): string
    {
        return 'Belum ada Laporan Persalinan ber-TTD dengan jam bayi lahir (opsional).';
    }

    public function pratinjau(KonteksKirim $konteks): array
    {
        $rencanaPersalinan = $this->rencanaPersalinan($konteks->dataKunjungan);
        if ($rencanaPersalinan === null) {
            return [];
        }
        $idPerItem = (array) $konteks->satuSehat('persalinanIdPerItem', []);
        $pratinjauPersalinanList = [];
        foreach ($rencanaPersalinan['itemList'] as $kunciItem => $itemPersalinan) {
            $pratinjauPersalinanList[] = ['label' => $itemPersalinan['label'], 'nilai' => $itemPersalinan['tampil'],
                'ket' => $itemPersalinan['kode']['code'] . (isset($idPerItem[$kunciItem]) ? ' — terkirim' : '')];
        }
        foreach ($rencanaPersalinan['takTerkirimList'] as $alasanTakTerkirim) {
            $pratinjauPersalinanList[] = ['label' => 'Tidak dikirim', 'nilai' => $alasanTakTerkirim];
        }

        return $pratinjauPersalinanList;
    }

    public function keadaan(KonteksKirim $konteks): KeadaanKartu
    {
        $idPerItem = (array) $konteks->satuSehat('persalinanIdPerItem', []);
        $rencanaPersalinan = $this->rencanaPersalinan($konteks->dataKunjungan);
        $jumlahTarget = $rencanaPersalinan === null ? 0 : count($rencanaPersalinan['itemList']);
        $jumlahTerkirim = $rencanaPersalinan === null ? count($idPerItem) : count(array_intersect_key($idPerItem, $rencanaPersalinan['itemList']));
        $tuntas = $jumlahTerkirim > 0 && $jumlahTerkirim >= $jumlahTarget;

        return new KeadaanKartu(
            terkirim: $tuntas,
            bisaDikirim: (bool) $konteks->satuSehat('encounterId'),
            labelTombol: $tuntas ? 'Terkirim' : 'Kirim',
            catatanList: match (true) {
                $jumlahTerkirim === 0 => [],
                $rencanaPersalinan === null => [KeadaanKartu::catatan("{$jumlahTerkirim} terkirim", 'sukses'),
                    KeadaanKartu::catatan('Laporan Persalinan tidak ber-TTD lagi — isi terkirim tidak berubah.', 'peringatan')],
                default => [KeadaanKartu::catatan("{$jumlahTerkirim}/{$jumlahTarget} terkirim", 'sukses')],
            },
        );
    }

    // ───────────────────────────────────────── data EMR ─────────────────────────────────────────

    /**
     * @return array{waktuPersalinan: Carbon, kodePenandaTangan: string, itemList: array<string, array>, takTerkirimList: string[]}|null
     */
    private function rencanaPersalinan(array $dataKunjungan): ?array
    {
        $laporanPersalinan = null;
        $waktuPersalinan = null;
        foreach (array_reverse(array_values(array_filter((array) ($dataKunjungan['laporanPersalinan' . $this->akhiranKeyJson()] ?? []), 'is_array'))) as $entriLaporan) {
            $jamLahirList = array_filter(array_map(fn($bayi) => trim((string) ($bayi['lahir'] ?? '')), (array) ($entriLaporan['bayi'] ?? [])));
            // Hanya entri yang sudah di-TTD (final) — draft bisa masih berubah.
            if ($jamLahirList !== [] && trim((string) ($entriLaporan['ttd'] ?? '')) !== '') {
                $laporanPersalinan = $entriLaporan;
                // Jam persalinan = bayi PERTAMA lahir (gemelli: bayi berikutnya menyusul).
                $waktuPersalinan = collect($jamLahirList)->map(fn($jamLahir) => $this->sumberData->tanggal($jamLahir, 'Jam bayi lahir'))->sort()->first();
                break;
            }
        }
        if ($laporanPersalinan === null) {
            return null;
        }
        $pengkajianObstetri = collect((array) ($dataKunjungan['pengkajianAwalObstetri' . $this->akhiranKeyJson()] ?? []))->filter(fn($entri) => is_array($entri))->last() ?? [];

        $itemList = [];
        $takTerkirimList = [];
        $tambahDateTime = function (string $kunciItem, string $label, array $kode, string $teksWaktu, string $namaData) use (&$itemList, &$takTerkirimList) {
            if (trim($teksWaktu) === '') {
                $takTerkirimList[] = "{$label} (belum diisi)";

                return;
            }
            $waktu = $this->sumberData->tanggal(trim($teksWaktu), $namaData);
            $itemList[$kunciItem] = ['label' => $label, 'kode' => $kode, 'nilai' => ['valueDateTime' => $waktu->toIso8601String()], 'tampil' => $waktu->format('d/m/Y H:i')];
        };

        $tambahDateTime('tanggal-persalinan', 'Tanggal & jam persalinan', ['system' => 'http://loinc.org', 'code' => '93857-1', 'display' => 'Date and time of obstetric delivery'],
            $waktuPersalinan->format('d/m/Y H:i:s'), 'Jam persalinan');

        $hpht = trim((string) ($pengkajianObstetri['hpht'] ?? ''));
        if ($hpht !== '') {
            // HPHT = tanggal murni 'd/m/Y' (Pengkajian Awal Obstetri) — Carbon::parse membacanya bulan/hari, jadi format eksplisit.
            try {
                $tanggalHpht = Carbon::createFromFormat('!d/m/Y', $hpht);
            } catch (\Throwable) {
                throw new \DomainException("HPHT '{$hpht}' tidak terbaca (format dd/mm/yyyy) — betulkan di Pengkajian Awal Obstetri.");
            }
            $usiaKehamilanMinggu = round($tanggalHpht->diffInDays($waktuPersalinan->copy()->startOfDay(), true) / 7, 1);
            $itemList['usia-kehamilan'] = ['label' => 'Usia kehamilan', 'kode' => ['system' => 'http://loinc.org', 'code' => '18185-9', 'display' => 'Gestational age'],
                'nilai' => ['valueQuantity' => ['value' => $usiaKehamilanMinggu, 'unit' => 'wk', 'system' => 'http://unitsofmeasure.org', 'code' => 'wk']],
                'tampil' => "{$usiaKehamilanMinggu} minggu (HPHT {$hpht})"];
        } else {
            $takTerkirimList[] = 'Usia kehamilan (HPHT belum diisi di Pengkajian Awal Obstetri)';
        }

        foreach ([['gravida', 'gravida', 'Gravida', '11996-6', '[#] Pregnancies'], ['partus', 'para', 'Partus', '11977-6', '[#] Parity'],
            ['abortus', 'abortus', 'Abortus', '69043-8', 'Other pregnancy outcomes #']] as [$kunciItem, $kunciEmr, $label, $kodeLoinc, $displayLoinc]) {
            $nilaiEmr = trim((string) ($pengkajianObstetri[$kunciEmr] ?? ''));
            if (ctype_digit($nilaiEmr)) {
                $itemList[$kunciItem] = ['label' => $label, 'kode' => ['system' => 'http://loinc.org', 'code' => $kodeLoinc, 'display' => $displayLoinc],
                    'nilai' => ['valueInteger' => (int) $nilaiEmr], 'tampil' => $nilaiEmr];
            } else {
                $takTerkirimList[] = "{$label} (" . ($nilaiEmr === '' ? 'belum diisi' : "bukan angka: {$nilaiEmr}") . ')';
            }
        }

        $kunciCaraPersalinan = $this->kunciCaraPersalinan($laporanPersalinan, $dataKunjungan);
        if ($kunciCaraPersalinan !== null) {
            $caraPersalinan = self::CARA_PERSALINAN[$kunciCaraPersalinan];
            $itemList['cara-persalinan'] = ['label' => 'Cara persalinan', 'kode' => ['system' => 'http://loinc.org', 'code' => '57071-3', 'display' => 'Obstetric delivery method'],
                'nilai' => ['valueCodeableConcept' => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => $caraPersalinan['code'], 'display' => $caraPersalinan['display']]],
                    'text' => trim(($laporanPersalinan['jenisPartus'] ?? '') . ' ' . ($laporanPersalinan['indikasi'] ?? ''))]],
                'tampil' => $caraPersalinan['label']];
        } else {
            $takTerkirimList[] = 'Cara persalinan (jenis partus buatan tak terbaca: tulis vakum / forceps / SC di indikasi atau uraian tindakan)';
        }

        $kodePenandaTangan = trim((string) ($laporanPersalinan['ttdCode'] ?? ''));
        $kunciPenolong = $this->kunciPenolong($kodePenandaTangan);
        if ($kunciPenolong !== null) {
            $penolong = self::PENOLONG_PERSALINAN[$kunciPenolong];
            $itemList['penolong'] = ['label' => 'Penolong persalinan', 'kode' => ['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000013', 'display' => 'Penolong Persalinan'],
                'nilai' => ['valueCodeableConcept' => ['coding' => [['system' => $penolong['system'], 'code' => $penolong['code'], 'display' => $penolong['display']]],
                    'text' => $penolong['label'] . ' — ' . ($laporanPersalinan['ttd'] ?? '')]],
                'tampil' => $penolong['label'] . ' (' . ($laporanPersalinan['ttd'] ?? '') . ')'];
        } else {
            $takTerkirimList[] = 'Penolong persalinan (Laporan Persalinan belum di-TTD, atau penanda tangan bukan dokter / bidan bergelar Keb)';
        }

        $tambahDateTime('kala-1', 'Kala I mulai (his mulai)', ['system' => 'http://snomed.info/sct', 'code' => '249120008', 'display' => 'Onset of labor first stage'],
            (string) ($pengkajianObstetri['hisMulai'] ?? ''), 'His mulai (Pengkajian Awal Obstetri)');
        $tambahDateTime('kala-3', 'Kala III mulai (bayi lahir)', ['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000018', 'display' => 'Onset Kala III'],
            $waktuPersalinan->format('d/m/Y H:i:s'), 'Jam bayi lahir');
        $tambahDateTime('kala-4', 'Kala IV mulai (plasenta lahir)', ['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000019', 'display' => 'Onset Kala IV'],
            (string) ($laporanPersalinan['plasentaLahirTgl'] ?? ''), 'Plasenta lahir (Laporan Persalinan)');
        $takTerkirimList[] = 'Kala II mulai & keadaan ibu (belum ada isiannya di SIRUS)';

        return ['waktuPersalinan' => $waktuPersalinan, 'kodePenandaTangan' => $kodePenandaTangan, 'itemList' => $itemList, 'takTerkirimList' => $takTerkirimList];
    }

    /** Partus Spontan → normal; Partus Buatan → SC (Indikator SC terisi / teks SC) · vakum · forceps dari teks indikasi + uraian. */
    private function kunciCaraPersalinan(array $laporanPersalinan, array $dataKunjungan): ?string
    {
        $jenisPartus = trim((string) ($laporanPersalinan['jenisPartus'] ?? ''));
        if ($jenisPartus === 'Partus Spontan') {
            return 'normal';
        }
        $teksTindakan = mb_strtolower(($laporanPersalinan['indikasi'] ?? '') . ' ' . ($laporanPersalinan['uraianTindakan'] ?? ''));
        if (!empty($dataKunjungan['indikatorSc' . $this->akhiranKeyJson()]) || preg_match('/\b(sc|s\.c|sectio|caesar|cesar|sesar)\b/u', $teksTindakan)) {
            return 'sc';
        }
        if (preg_match('/vakum|vacuum|\bve\b/u', $teksTindakan)) {
            return 'vakum';
        }
        if (preg_match('/forsep|forceps|\bfe\b/u', $teksTindakan)) {
            return 'forceps';
        }

        return null;
    }

    /** Penanda tangan Laporan Persalinan: ber-role Dokter → dokter; nama bergelar kebidanan (Keb / Bdn) → bidan. */
    private function kunciPenolong(string $kodePenandaTangan): ?string
    {
        if ($kodePenandaTangan === '') {
            return null;
        }
        $penandaTangan = DB::table('users')->where('myuser_code', $kodePenandaTangan)->first(['id', 'myuser_name']);
        if ($penandaTangan === null) {
            return null;
        }
        $roleDokter = DB::table('model_has_roles as mr')->join('roles as rl', 'rl.id', '=', 'mr.role_id')
            ->where('mr.model_id', $penandaTangan->id)->whereRaw("TRIM(rl.name) = 'Dokter'")->exists();
        if ($roleDokter) {
            return 'dokter';
        }

        return preg_match('/keb\b|\bbdn\b|\bbd\./iu', (string) $penandaTangan->myuser_name) ? 'bidan' : null;
    }
}
