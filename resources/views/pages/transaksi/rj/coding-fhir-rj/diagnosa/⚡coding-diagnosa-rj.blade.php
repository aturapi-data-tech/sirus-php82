<?php
// resources/views/pages/transaksi/rj/coding-fhir-rj/diagnosa/coding-diagnosa-rj.blade.php
// Coding SATUSEHAT — kelompok A (Diagnosis). Baca saja: ICD-10 & ICD-9-CM diisi dokter di EMR.
// Bila yang ada hanya teks bebas, ditandai supaya coder tahu kodenya belum diisi.

use Livewire\Component;
use App\Http\Traits\Txn\Rj\EmrRJTrait;
use App\Support\DiagnosaKunjungan;

new class extends Component {
    use EmrRJTrait;

    public ?string $rjNo = null;

    /** [label => teks kode ICD-10 / ICD-9-CM (atau teks dokter bila belum dikoding)] siap tampil. */
    public array $teksKodingPerLabel = [];

    public function mount(?string $rjNo = null): void
    {
        $this->rjNo = $rjNo;
        $dataRJ = !empty($rjNo) ? ($this->findDataRJ($rjNo) ?? []) : [];

        $this->teksKodingPerLabel = [
            'Diagnosis (ICD-10)' => $this->kodeAtauTeks(DiagnosaKunjungan::daftarIcd10UrutPrimer($dataRJ), 'kodeIcd10', 'namaDiagnosa', (string) ($dataRJ['diagnosisFreeText'] ?? ''), 'ICD-10'),
            'Prosedur (ICD-9-CM)' => $this->kodeAtauTeks($dataRJ['procedure'] ?? [], 'procedureId', 'procedureDesc', (string) ($dataRJ['procedureFreeText'] ?? ''), 'ICD-9-CM'),
        ];
    }

    private function kodeAtauTeks(array $daftar, string $kunciKode, string $kunciNama, string $teksBebas, string $jenisKode): string
    {
        $daftarKode = collect($daftar)
            ->map(fn($entri) => trim(($entri[$kunciKode] ?? '') . ' — ' . ($entri[$kunciNama] ?? ''), ' —'))
            ->filter()
            ->implode("\n");
        if ($daftarKode !== '') {
            return $daftarKode;
        }

        return trim($teksBebas) !== '' ? trim($teksBebas) . "\n(belum ada kode {$jenisKode} — diisi dokter di EMR)" : '';
    }
};
?>

<x-border-form title="Diagnosis & Prosedur">
    <div class="space-y-2.5">
        @foreach ($teksKodingPerLabel as $label => $teksKoding)
            <x-satu-sehat.baris-baca :label="$label" :isi="$teksKoding" />
        @endforeach
        <p class="text-xs text-muted dark:text-gray-400">ICD-10 / ICD-9-CM diisi dokter di EMR.</p>
    </div>
</x-border-form>
