<?php
// Viewer read-only "Laporan Reaksi Transfusi Darah" — display Rekam Medis RI.
// Payload cetak harus sama dengan aksi cetak() di komponen EMR-nya, supaya hasil dari dua pintu tidak berbeda.

use Livewire\Component;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\Dokumen\DokumenViewSupportTrait;
use App\Http\Traits\Master\MasterPasien\MasterPasienTrait;
use App\Support\Options\ReaksiTransfusiOptions;
use App\Support\TtdUser;
use Barryvdh\DomPDF\Facade\Pdf;

new class extends Component {
    use EmrRITrait, MasterPasienTrait, DokumenViewSupportTrait;

    public ?string $riHdrNo = null;
    public array $list = [];
    public ?array $selected = null;
    public string $previewHtml = '';

    private string $printView = 'pages.components.modul-dokumen.ri.reaksi-transfusi-ri.cetak-reaksi-transfusi-ri-print';

    public function mount(?string $riHdrNo = null, array $entries = []): void
    {
        $this->riHdrNo = $riHdrNo ?: null;
        $this->list = array_values($entries);
        $this->navField = 'id';
    }

    private function buildData(array $entri): array
    {
        $dokumen = $this->riHdrNo ? ($this->findDataRI($this->riHdrNo) ?: []) : [];

        return array_merge($this->pasienDokumen($dokumen['regNo'] ?? ''), [
            'entry' => $entri,
            'noPelayanan' => $dokumen['noBooking'] ?? '',
            'tglPelayanan' => $dokumen['entryDate'] ?? '',
            'identitasRs' => $this->identitasRsDokumen(),
            'ttdPetugasPath' => TtdUser::pathBerkasDariKode(data_get($entri, 'form.ttd.petugasCode')),
        ]);
    }

    public function lihat(string $id): void
    {
        $this->selected = collect($this->list)->firstWhere('id', $id) ?: null;
        if (!$this->selected) {
            $this->dispatch('toast', type: 'error', message: 'Data laporan reaksi transfusi tidak ditemukan.');
            return;
        }
        $this->previewHtml = $this->renderDokumenPreview($this->printView, $this->buildData($this->selected));
        $this->dispatch('open-modal', name: "view-reaksi-transfusi-ri-{$this->riHdrNo}");
    }

    public function cetak(string $id): mixed
    {
        $entri = collect($this->list)->firstWhere('id', $id);
        if (empty($entri)) {
            $this->dispatch('toast', type: 'error', message: 'Data laporan reaksi transfusi tidak ditemukan.');
            return null;
        }
        $data = $this->buildData($entri);
        set_time_limit(300);
        $pdf = Pdf::loadView($this->printView, ['data' => $data])->setPaper('A4');
        return response()->streamDownload(fn() => print $pdf->output(), 'reaksi-transfusi-ri-' . ($data['regNo'] ?? $this->riHdrNo) . '.pdf');
    }

    /** Ringkasan baris: kantong, gejala yang terjadi, dan status kuncinya. */
    public function ringkasEntri(array $entri): string
    {
        $gejala = ReaksiTransfusiOptions::gejalaTerpilih((array) data_get($entri, 'form.gejala', []));

        return collect([
            'Kantong ' . (data_get($entri, 'form.nomorKantong') ?: '-'),
            $gejala ? implode(', ', $gejala) : 'Tidak ada gejala',
            data_get($entri, 'finalized') ? 'Terkunci' : 'Draft',
        ])->implode(' · ');
    }
};
?>

<div>
    <x-border-form title="Laporan Reaksi Transfusi Darah">
        @forelse (collect($list)->filter(fn($entri) => filled(data_get($entri, 'id')))->values() as $entri)
            <x-rm.doc-list-row :id="data_get($entri, 'id')" title="Laporan Reaksi Transfusi Darah"
                :date="data_get($entri, 'form.tglLaporan')" :sub="$this->ringkasEntri($entri)" />
        @empty
            <x-rm.doc-empty />
        @endforelse
    </x-border-form>

    <x-rm.dokumen-view-modal name="view-reaksi-transfusi-ri-{{ $riHdrNo }}"
        title="Laporan Reaksi Transfusi Darah"
        :subtitle="$selected ? (data_get($selected, 'form.tglLaporan') ?: '-') : null" :cetakId="data_get($selected, 'id')"
        :previewHtml="$previewHtml" :navTotal="$this->navTotal()" :navPos="$this->navPos()" />
</div>
