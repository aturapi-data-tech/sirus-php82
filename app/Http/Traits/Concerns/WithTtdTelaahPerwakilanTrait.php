<?php

namespace App\Http\Traits\Concerns;

use App\Models\User;
use Carbon\Carbon;

/**
 * TTD-E Telaah Resep / Telaah Obat ATAS NAMA apoteker (perwakilan) — dipakai Antrian Apotek RJ, UGD,
 * Resep RI (keputusan user 2026-12-19).
 *
 * Alur: tombol "TTD-E atas nama Apoteker" → modal x-apotek.modal-ttd-perwakilan-telaah → pilih apoteker
 * (user ber-role Apoteker, aktif) → stempel `penanggungJawab` ATAS NAMA apoteker itu, penekan tombol
 * dicatat di `penanggungJawab.diwakilkanOleh` {nama, kode, role}.
 *
 * Komponen pemakai WAJIB menyediakan:
 *   - izinTtdPerwakilan(): string            nama Gate (mis. 'rj.antrian-apotek.ttdTelaahPerwakilan')
 *   - namaModalTtdPerwakilan(): string        nama x-modal
 *   - stempelTelaahResep(array, ?array): void tulis stempel telaah resep (pola transaksi + lock modulnya)
 *   - stempelTelaahObat(array, ?array): void  idem telaah obat
 */
trait WithTtdTelaahPerwakilanTrait
{
    /** myuser_code apoteker yang dipilih di modal perwakilan. */
    public string $kodeApotekerPerwakilan = '';

    abstract protected function izinTtdPerwakilan(): string;

    abstract protected function namaModalTtdPerwakilan(): string;

    abstract protected function stempelTelaahResep(array $penanggungJawab, ?array $diwakilkanOleh): void;

    abstract protected function stempelTelaahObat(array $penanggungJawab, ?array $diwakilkanOleh): void;

    /** Stempel atas nama user yang login (TTD-E apoteker biasa). */
    protected function stempelPenggunaLogin(): array
    {
        return [
            'userLog' => auth()->user()->myuser_name,
            'userLogCode' => auth()->user()->myuser_code,
            'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];
    }

    /**
     * Apoteker yang boleh dipilih: role Apoteker, aktif, punya kode petugas (userLogCode = kode yang
     * dipakai SATUSEHAT mencari IHS apoteker).
     *
     * @return array<int, array{kode: string, nama: string}>
     */
    public function daftarApotekerPerwakilan(): array
    {
        return User::role('Apoteker')
            ->whereRaw("NVL(active_status, '1') = '1'")
            ->whereNotNull('myuser_code')
            ->orderBy('myuser_name')
            ->get(['myuser_code', 'myuser_name'])
            ->map(fn ($row) => ['kode' => (string) $row->myuser_code, 'nama' => (string) $row->myuser_name])
            ->all();
    }

    public function bukaTtdPerwakilan(): void
    {
        if (!auth()->user()?->can($this->izinTtdPerwakilan())) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak TTD-E atas nama apoteker.');
            return;
        }
        $this->kodeApotekerPerwakilan = '';
        $this->resetErrorBag('kodeApotekerPerwakilan');
        $this->dispatch('open-modal', name: $this->namaModalTtdPerwakilan());
    }

    public function tutupTtdPerwakilan(): void
    {
        $this->dispatch('close-modal', name: $this->namaModalTtdPerwakilan());
    }

    /** @param 'resep'|'obat' $jenisTelaah */
    public function ttdTelaahPerwakilan(string $jenisTelaah): void
    {
        if (!auth()->user()?->can($this->izinTtdPerwakilan())) {
            $this->dispatch('toast', type: 'error', message: 'Anda tidak berhak TTD-E atas nama apoteker.');
            return;
        }
        if (!in_array($jenisTelaah, ['resep', 'obat'], true)) {
            return;
        }

        // Kode dari isian dipercaya hanya bila memang apoteker aktif di daftar (bukan sembarang kode).
        $apotekerTerpilih = collect($this->daftarApotekerPerwakilan())->firstWhere('kode', $this->kodeApotekerPerwakilan);
        if ($apotekerTerpilih === null) {
            $this->addError('kodeApotekerPerwakilan', 'Pilih apoteker yang ditandatangani atas namanya.');
            return;
        }

        $penanggungJawab = [
            'userLog' => $apotekerTerpilih['nama'],
            'userLogCode' => $apotekerTerpilih['kode'],
            'userLogDate' => Carbon::now(config('app.timezone'))->format('d/m/Y H:i:s'),
        ];
        $diwakilkanOleh = [
            'nama' => auth()->user()->myuser_name,
            'kode' => auth()->user()->myuser_code,
            'role' => auth()->user()->getRoleNames()->implode(', '),
        ];

        if ($jenisTelaah === 'resep') {
            $this->stempelTelaahResep($penanggungJawab, $diwakilkanOleh);
        }
        if ($jenisTelaah === 'obat') {
            $this->stempelTelaahObat($penanggungJawab, $diwakilkanOleh);
        }
        $this->tutupTtdPerwakilan();
    }

    /** Stempel yang ditulis ke JSON: penanggung jawab + jejak perwakilan bila ada. */
    protected function stempelDenganPerwakilan(array $penanggungJawab, ?array $diwakilkanOleh): array
    {
        return $penanggungJawab + ($diwakilkanOleh ? ['diwakilkanOleh' => $diwakilkanOleh] : []);
    }

    protected function pesanTtdBerhasil(string $bagian, array $penanggungJawab, ?array $diwakilkanOleh): string
    {
        return $diwakilkanOleh
            ? "TTD-E {$bagian} atas nama {$penanggungJawab['userLog']} berhasil disimpan."
            : "TTD-E {$bagian} berhasil disimpan.";
    }
}
