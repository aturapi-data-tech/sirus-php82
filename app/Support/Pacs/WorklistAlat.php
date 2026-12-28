<?php

namespace App\Support\Pacs;

use App\Support\NomorRadiologi;
use Carbon\Carbon;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Worklist di LAYAR ALAT (DICOM Modality Worklist). SIRUS menaruh order yang belum difoto ke Orthanc, alat
 * mengambilnya dari Orthanc; petugas tinggal memilih pasien, jadi No. RM & Accession Number tidak diketik.
 *
 * Satu entri per order per alat tujuan (Master Alat PACS, AlatPacs; hanya alat aktif & terdaftar): order radiologi → alat lokasi Radiologi yang
 * kelompok modalitasnya sama; Pemeriksaan Alat (nomor A...) → alat penerima Pemeriksaan Alat bermodalitas sama; pasien
 * RJ hanya ke alat yang polinya sama atau tanpa poli, UGD & RI ke semuanya. Isi di Orthanc selalu disamakan: entri baru ditambah, yang berubah diperbarui, yang
 * sudah difoto / dibaca / batal / alatnya dimatikan dihapus. Hanya entri berawalan AWALAN yang disentuh.
 */
class WorklistAlat
{
    private const AWALAN = 'sirus-';

    /** Order sebelum ini tidak ditampilkan di alat lagi (0 = hanya hari ini, 1 = sejak kemarin). */
    private const HARI_MUNDUR = 1;

    public function __construct(private OrthancClient $orthanc, private WorklistService $worklist, private AlatPacs $alatPacs) {}

    public static function aktif(): bool
    {
        return (bool) config('services.orthanc.worklist_aktif');
    }

    /** @return array{tampil: int, ditulis: int, dihapus: int, alat: int} */
    public function sinkron(): array
    {
        $alatList = $this->alatPacs->terdaftarList();
        $this->sinkronModalitas($alatList);

        $seharusnya = self::aktif() ? $this->seharusnya($alatList) : [];

        $adaDiOrthanc = collect($this->orthanc->worklistList())
            ->filter(fn (array $entri) => str_starts_with((string) $entri['ID'], self::AWALAN))
            ->mapWithKeys(fn (array $entri) => [$entri['ID'] => $entri['Tags'] ?? []]);

        $ditulis = 0;
        foreach ($seharusnya as $id => $tag) {
            if (! $this->sama($tag, $adaDiOrthanc->get($id))) {
                $this->orthanc->simpanWorklist($id, $tag);
                $ditulis++;
            }
        }
        $usang = $adaDiOrthanc->keys()->diff(array_keys($seharusnya));
        $usang->each(fn (string $id) => $this->orthanc->hapusWorklist($id));

        return ['tampil' => count($seharusnya), 'ditulis' => $ditulis, 'dihapus' => $usang->count(), 'alat' => $alatList->count()];
    }

    /**
     * Samakan alat terdaftar di DicomModalities Orthanc (nama sirus-alat-{id}): yang terdaftar dipasang, sisa sirus-alat-*
     * dicabut. Node lain (satusehat-router, buatan tangan) tidak disentuh. Dipanggil tiap sinkron worklist, jadi daftar
     * yang hilang saat Orthanc restart terpasang lagi; alat yang belum didaftarkan petugas tidak pernah ikut.
     *
     * @return array{didaftarkan: int, dihapus: int}
     */
    public function sinkronModalitas(?Collection $alatList = null): array
    {
        $alatList ??= $this->alatPacs->terdaftarList();
        $seharusnya = $alatList->mapWithKeys(fn (object $alat) => [AlatPacs::namaDiOrthanc($alat->alat_id) => AlatPacs::setelanOrthanc($alat)]);
        $adaDiOrthanc = collect($this->orthanc->modalitasList())
            ->filter(fn ($setelan, $nama) => str_starts_with((string) $nama, AlatPacs::AWALAN_ORTHANC));

        $didaftarkan = 0;
        foreach ($seharusnya as $nama => $setelan) {
            if (! $this->sama($setelan, $adaDiOrthanc->get($nama))) {
                $this->orthanc->simpanModalitas($nama, $setelan);
                $didaftarkan++;
            }
        }
        $usang = $adaDiOrthanc->keys()->diff($seharusnya->keys());
        $usang->each(fn (string $nama) => $this->orthanc->hapusModalitas($nama));

        return ['didaftarkan' => $didaftarkan, 'dihapus' => $usang->count()];
    }

    /** Tombol Daftarkan: pasang satu alat aktif di Orthanc, baru ditandai terdaftar bila Orthanc menerima. */
    public function daftarkanAlat(int $alatId): object
    {
        $alat = DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->where('active_status', '1')->where('cara_kirim', 'DICOM')->first()
            ?? throw new \InvalidArgumentException('Alat tidak ditemukan, tidak aktif, atau bukan alat DICOM.');
        $this->orthanc->simpanModalitas(AlatPacs::namaDiOrthanc($alatId), AlatPacs::setelanOrthanc($alat));
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->update(['terdaftar_orthanc' => '1']);

        return $alat;
    }

    /**
     * Tombol Cabut, nonaktif, hapus, atau alamat alat berubah: tanda terdaftar dilepas dulu, lalu dicabut dari Orthanc.
     * Orthanc mati tidak menggagalkan: sinkronModalitas() berikutnya mencabut sisa sirus-alat-* yang tidak terdaftar.
     *
     * @return bool true = sudah tercabut dari Orthanc
     */
    public function cabutAlat(int $alatId): bool
    {
        DB::table('rsmst_pacs_alats')->where('alat_id', $alatId)->update(['terdaftar_orthanc' => '0']);
        try {
            $this->orthanc->hapusModalitas(AlatPacs::namaDiOrthanc($alatId));

            return true;
        } catch (RequestException $e) {
            return $e->response->status() === 404;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array> id entri worklist => tag */
    private function seharusnya(Collection $alatList): array
    {
        if ($alatList->isEmpty()) {
            return [];
        }
        $awal = today()->subDays(self::HARI_MUNDUR);
        $seharusnya = [];

        $alatRadiologi = $alatList->where('lokasi', 'RAD');
        if ($alatRadiologi->isNotEmpty()) {
            foreach ($this->worklist->belumDifoto($awal) as $order) {
                $kelompok = $this->kelompokPemeriksaan((string) $order->rad_desc);
                foreach ($alatRadiologi->filter(fn (object $alat) => AlatPacs::kelompok($alat->modalitas) === $kelompok) as $alat) {
                    $seharusnya[self::AWALAN."{$order->src}-{$order->ref_no}-{$order->dtl_no}-{$alat->alat_id}"] = $this->tagRadiologi($order, $alat);
                }
            }
        }

        $alatPemeriksaan = $alatList->filter(fn (object $alat) => AlatPacs::terimaPemeriksaanAlat($alat));
        if ($alatPemeriksaan->isNotEmpty()) {
            // Ada alat tanpa poli = pasien RJ semua poli perlu dibaca (null); selain itu hanya poli milik alat.
            $poliIdList = $alatPemeriksaan->contains(fn (object $alat) => blank($alat->poli_id))
                ? null
                : $alatPemeriksaan->pluck('poli_id')->map(fn ($poliId) => (string) $poliId)->unique()->values()->all();
            foreach ($this->worklist->alatBelumDifoto($awal, $poliIdList) as $entri) {
                $kelompok = AlatPacs::kelompok($entri->modalitas);
                // Hanya ke alat yang dipilih dokter. Alat itu tidak terdaftar lagi (atau entri lama) = semua alat bermodalitas sama.
                $alatDipilih = $alatPemeriksaan->where('alat_id', $entri->alat_id);
                $tujuanList = $alatDipilih->isNotEmpty() ? $alatDipilih : $alatPemeriksaan->filter(fn (object $alat) => AlatPacs::kelompok($alat->modalitas) === $kelompok
                    && ($entri->src !== 'RJ' || blank($alat->poli_id) || (string) $alat->poli_id === (string) $entri->poli_id));
                foreach ($tujuanList as $alat) {
                    $seharusnya[self::AWALAN."{$entri->nomor}-{$alat->alat_id}"] = $this->tagPemeriksaanAlat($entri, $alat);
                }
            }
        }

        return $seharusnya;
    }

    /** Satu order radiologi untuk satu alat → tag DICOM worklist. */
    public function tagRadiologi(object $order, object $alat): array
    {
        $nomor = "{$order->src}-{$order->ref_no}-{$order->dtl_no}";

        return $this->tag($order, $alat, [
            'nomor' => $nomor,
            'acsn' => NomorRadiologi::untukAcsn($order->radnum_no),
            'studyUid' => self::studyUid((string) $order->radnum_no),
            'pemeriksaan' => $order->rad_desc,
            'klinis' => $order->klinis_desc,
            'prioritas' => $order->cito_status === '1' ? 'STAT' : 'ROUTINE',
        ]);
    }

    /** Satu Pemeriksaan Alat (nomor A...) untuk satu alat → tag DICOM worklist. */
    public function tagPemeriksaanAlat(object $entri, object $alat): array
    {
        return $this->tag($entri, $alat, [
            'nomor' => $entri->nomor,
            'acsn' => $entri->nomor,
            'studyUid' => self::studyUid((string) $entri->nomor),
            'pemeriksaan' => $entri->pemeriksaan,
            'klinis' => $entri->klinis,
            'prioritas' => 'ROUTINE',
        ]);
    }

    /** @param array{nomor: string, acsn: string, studyUid: string, pemeriksaan: ?string, klinis: ?string, prioritas: string} $isi */
    private function tag(object $order, object $alat, array $isi): array
    {
        $waktuOrder = Carbon::parse($order->waktu_order);

        return [
            'SpecificCharacterSet' => 'ISO_IR 100',
            'AccessionNumber' => $isi['acsn'],
            'PatientID' => $this->teks($order->reg_no),
            'PatientName' => $this->teks($order->reg_name),
            'PatientBirthDate' => $order->birth_date ? Carbon::parse($order->birth_date)->format('Ymd') : '',
            'PatientSex' => ['L' => 'M', 'P' => 'F'][$order->sex] ?? '',
            // Dibawa alat ke gambarnya; tetap sama walau entri ditulis ulang.
            'StudyInstanceUID' => $isi['studyUid'],
            'ReferringPhysicianName' => $this->teks($order->dr_pengirim),
            'RequestingPhysician' => $this->teks($order->dr_pengirim),
            'RequestedProcedureID' => $this->teks($isi['nomor'], 16),
            'RequestedProcedureDescription' => $this->teks($isi['pemeriksaan']),
            'RequestedProcedurePriority' => $isi['prioritas'],
            'ReasonForTheRequestedProcedure' => $this->teks($isi['klinis']),
            'ScheduledProcedureStepSequence' => [[
                'Modality' => $this->teks($alat->modalitas, 16),
                'ScheduledStationAETitle' => $this->teks($alat->ae_title, 16),
                // Alat biasanya hanya meminta jadwal HARI INI, jadi order kemarin yang belum difoto dijadwalkan hari ini.
                'ScheduledProcedureStepStartDate' => $waktuOrder->max(today())->format('Ymd'),
                'ScheduledProcedureStepStartTime' => $waktuOrder->format('His'),
                'ScheduledProcedureStepDescription' => $this->teks($isi['pemeriksaan']),
                'ScheduledProcedureStepID' => $this->teks($isi['nomor'], 16),
            ]],
        ];
    }

    /** Dari nama pemeriksaan radiologi: USG → US, CT → CT, MRI → MR, selain itu foto rontgen (alat DX atau CR). */
    private function kelompokPemeriksaan(string $pemeriksaan): string
    {
        return match (true) {
            preg_match('/\bUSG\b/i', $pemeriksaan) === 1 => 'US',
            preg_match('/\bCT\b/i', $pemeriksaan) === 1 => 'CT',
            preg_match('/\bMRI\b/i', $pemeriksaan) === 1 => 'MR',
            default => 'RONTGEN',
        };
    }

    /** Alat lama hanya mengenal huruf Latin; '\' '^' '=' punya arti khusus di DICOM. */
    private function teks(?string $nilai, int $panjang = 64): string
    {
        return trim(mb_substr(Str::squish(str_replace(['\\', '^', '='], ' ', Str::ascii((string) $nilai))), 0, $panjang));
    }

    /** UID arc 2.25 (berbasis UUID, tidak perlu didaftarkan), diturunkan dari kode RS + nomor order. */
    public static function studyUid(string $nomor): string
    {
        $heksa = substr(hash('sha256', 'sirus|worklist|'.config('satusehat.organization_id').'|'.trim($nomor)), 0, 32);
        $desimal = '0';
        foreach (str_split($heksa) as $digit) {
            $desimal = bcadd(bcmul($desimal, '16'), (string) hexdec($digit));
        }

        return '2.25.'.$desimal;
    }

    /** Orthanc bisa menambah tag / setelan sendiri, jadi yang dibandingkan hanya isian yang kita tulis. */
    private function sama(mixed $kita, mixed $orthanc): bool
    {
        if (! is_array($kita)) {
            if (is_bool($kita)) {
                return $orthanc === $kita;
            }

            return ! is_array($orthanc) && trim((string) $kita) === trim((string) $orthanc);
        }
        foreach ($kita as $kunci => $nilai) {
            if (! is_array($orthanc) || ! array_key_exists($kunci, $orthanc) || ! $this->sama($nilai, $orthanc[$kunci])) {
                return false;
            }
        }

        return true;
    }
}
