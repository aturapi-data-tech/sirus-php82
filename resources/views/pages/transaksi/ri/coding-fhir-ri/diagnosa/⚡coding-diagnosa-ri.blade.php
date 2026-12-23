<?php
// resources/views/pages/transaksi/ri/coding-fhir-ri/diagnosa/coding-diagnosa-ri.blade.php
// Coding SATUSEHAT RI — kelompok A (Diagnosis). Baca saja: ICD-10 (JSON diagnosis, DiagnosaKunjungan; teks: Diagnosa Awal Pengkajian Dokter) & ICD-9-CM (procedure[]) dari EMR.
// Bila yang ada hanya teks bebas, ditandai supaya coder tahu kodenya belum diisi.

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Support\AnamnesaRi;
use App\Support\DiagnosaKunjungan;

new class extends Component {
    use EmrRITrait;

    public ?string $riHdrNo = null;

    /** [label => teks kode ICD-10 / ICD-9-CM (atau teks dokter bila belum dikoding)] siap tampil. */
    public array $teksKodingPerLabel = [];

    public function mount(?string $riHdrNo = null): void
    {
        $this->riHdrNo = $riHdrNo;
        $dataRI = !empty($riHdrNo) ? ($this->findDataRI($riHdrNo) ?? []) : [];

        $this->teksKodingPerLabel = [
            // Diagnosa dari JSON diagnosis (DiagnosaKunjungan — sumber sama dengan kirim Condition RI, primer di depan);
            // belum dikoding → teks Diagnosa Awal Pengkajian Dokter (AnamnesaRi::diagnosaAwal), pola teks dokter RJ/UGD.
            'Diagnosis (ICD-10)' => $this->kodeAtauTeks(DiagnosaKunjungan::daftarIcd10UrutPrimer($dataRI), 'kodeIcd10', 'namaDiagnosa', AnamnesaRi::diagnosaAwal($dataRI), 'ICD-10'),
            'Prosedur (ICD-9-CM)' => $this->kodeAtauTeks($dataRI['procedure'] ?? [], 'procedureId', 'procedureDesc', (string) ($dataRI['procedureFreeText'] ?? ''), 'ICD-9-CM'),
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
