<?php

namespace App\Support\Pacs;

use App\Support\NomorRadiologi;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Worklist di LAYAR ALAT rontgen/USG (DICOM Modality Worklist). SIRUS menaruh order yang belum difoto ke Orthanc,
 * alat mengambilnya dari Orthanc; petugas tinggal memilih pasien, jadi No. RM & Accession Number tidak diketik.
 *
 * Isi di Orthanc selalu disamakan dengan order di SIRUS: order baru ditambah, yang berubah diperbarui, yang sudah
 * difoto / dibaca / batal dihapus. Hanya entri berawalan AWALAN yang disentuh.
 */
class WorklistAlat
{
    private const AWALAN = 'sirus-';

    /** Order sebelum ini tidak ditampilkan di alat lagi (0 = hanya hari ini, 1 = sejak kemarin). */
    private const HARI_MUNDUR = 1;

    public function __construct(private OrthancClient $orthanc, private WorklistService $worklist) {}

    public static function aktif(): bool
    {
        return (bool) config('services.orthanc.worklist_aktif');
    }

    /** @return array{tampil: int, ditulis: int, dihapus: int} */
    public function sinkron(): array
    {
        $seharusnya = [];
        foreach (self::aktif() ? $this->worklist->belumDifoto(today()->subDays(self::HARI_MUNDUR)) : [] as $order) {
            $seharusnya[self::AWALAN."{$order->src}-{$order->ref_no}-{$order->dtl_no}"] = $this->tag($order);
        }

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

        return ['tampil' => count($seharusnya), 'ditulis' => $ditulis, 'dihapus' => $usang->count()];
    }

    /** Satu order → tag DICOM worklist. */
    public function tag(object $order): array
    {
        // Pemeriksaan poli (PemeriksaanAlat) membawa jenis & AE Title alatnya sendiri; radiologi ditebak dari namanya.
        $modalitas = $order->modalitas ?? $this->modalitas((string) $order->rad_desc);
        $aeTitle = $order->aet ?? config($modalitas === 'US' ? 'services.orthanc.aet_usg' : 'services.orthanc.aet_rontgen');
        $waktuOrder = Carbon::parse($order->waktu_order);
        $nomor = "{$order->src}-{$order->ref_no}-{$order->dtl_no}";

        return [
            'SpecificCharacterSet' => 'ISO_IR 100',
            'AccessionNumber' => $order->acsn ?? NomorRadiologi::untukAcsn($order->radnum_no),
            'PatientID' => $this->teks($order->reg_no),
            'PatientName' => $this->teks($order->reg_name),
            'PatientBirthDate' => $order->birth_date ? Carbon::parse($order->birth_date)->format('Ymd') : '',
            'PatientSex' => ['L' => 'M', 'P' => 'F'][$order->sex] ?? '',
            // Dibawa alat ke gambarnya; tetap sama walau entri ditulis ulang.
            'StudyInstanceUID' => $this->studyUid((string) $order->radnum_no),
            'ReferringPhysicianName' => $this->teks($order->dr_pengirim),
            'RequestingPhysician' => $this->teks($order->dr_pengirim),
            'RequestedProcedureID' => $this->teks($nomor, 16),
            'RequestedProcedureDescription' => $this->teks($order->rad_desc),
            'RequestedProcedurePriority' => $order->cito_status === '1' ? 'STAT' : 'ROUTINE',
            'ReasonForTheRequestedProcedure' => $this->teks($order->klinis_desc),
            'ScheduledProcedureStepSequence' => [[
                'Modality' => $modalitas,
                'ScheduledStationAETitle' => $this->teks($aeTitle, 16),
                // Alat biasanya hanya meminta jadwal HARI INI, jadi order kemarin yang belum difoto dijadwalkan hari ini.
                'ScheduledProcedureStepStartDate' => $waktuOrder->max(today())->format('Ymd'),
                'ScheduledProcedureStepStartTime' => $waktuOrder->format('His'),
                'ScheduledProcedureStepDescription' => $this->teks($order->rad_desc),
                'ScheduledProcedureStepID' => $this->teks($nomor, 16),
            ]],
        ];
    }

    /** Dari nama pemeriksaan: USG → US, CT → CT, MRI → MR, selain itu foto rontgen (DX/CR sesuai alat). */
    private function modalitas(string $pemeriksaan): string
    {
        return match (true) {
            preg_match('/\bUSG\b/i', $pemeriksaan) === 1 => 'US',
            preg_match('/\bCT\b/i', $pemeriksaan) === 1 => 'CT',
            preg_match('/\bMRI\b/i', $pemeriksaan) === 1 => 'MR',
            default => $this->teks(config('services.orthanc.modalitas_rontgen'), 16) ?: 'DX',
        };
    }

    /** Alat lama hanya mengenal huruf Latin; '\' '^' '=' punya arti khusus di DICOM. */
    private function teks(?string $nilai, int $panjang = 64): string
    {
        return trim(mb_substr(Str::squish(str_replace(['\\', '^', '='], ' ', Str::ascii((string) $nilai))), 0, $panjang));
    }

    /** UID arc 2.25 (berbasis UUID, tidak perlu didaftarkan), diturunkan dari kode RS + nomor order. */
    private function studyUid(string $nomor): string
    {
        $heksa = substr(hash('sha256', 'sirus|worklist|'.config('satusehat.organization_id').'|'.trim($nomor)), 0, 32);
        $desimal = '0';
        foreach (str_split($heksa) as $digit) {
            $desimal = bcadd(bcmul($desimal, '16'), (string) hexdec($digit));
        }

        return '2.25.'.$desimal;
    }

    /** Orthanc bisa menambah tag sendiri, jadi yang dibandingkan hanya tag yang kita tulis. */
    private function sama(mixed $kita, mixed $orthanc): bool
    {
        if (! is_array($kita)) {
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
