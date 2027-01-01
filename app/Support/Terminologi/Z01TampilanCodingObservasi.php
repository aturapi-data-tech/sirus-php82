<?php

namespace App\Support\Terminologi;

// ┌─ SATUSEHAT ─────────────────────────────────────────────────────────────
// │ Peta        : — (alat bantu tampilan, bukan resource)
// │ Jalur       : UGD · RI
// │ Arah data   : observasi tanda vital · pemberian obat (immst_products KFA) · oksigen & urin
// │               → baris hanya-baca berstatus terkirim / akan dikirim / dilewati
// │ Dipakai oleh: coding-pemeriksaan-ugd|ri, components/satu-sehat/tabel-observasi
// │ Catatan     : kode dari peta yang sama dengan sender (C01, C07, KFA) — yang tampil = yang terkirim
// └─────────────────────────────────────────────────────────────────────────

use Illuminate\Support\Facades\DB;

/**
 * Baris tampilan (hanya-baca) layar Coding SATUSEHAT RI & UGD untuk data observasi yang dikirim OTOMATIS
 * oleh kartu SATUSEHAT — tanda vital Observasi Lanjutan, pemberian obat & cairan, oksigen, pengeluaran urin.
 * Kode diambil dari peta yang SAMA dengan sendernya (C01ObservationTandaVital, C07ObservationLanjutanRi, KFA
 * Master Obat), jadi yang tampil = yang terkirim; yang dilewati sender ditandai beserta sebabnya.
 */
final class Z01TampilanCodingObservasi
{
    /**
     * Entri Observasi Lanjutan ber-kunci stabil — kunci sama dengan kartu Observation RI/UGD:
     * jam pemeriksaan; jam kembar / kosong diberi akhiran urutan.
     *
     * @return array<string, array>
     */
    public static function entriTandaVital(array $daftar): array
    {
        $hasil = [];
        foreach (array_values($daftar) as $urutan => $entri) {
            $kunci = trim((string) ($entri['waktuPemeriksaan'] ?? '')) ?: 'urutan-' . $urutan;
            if (isset($hasil[$kunci])) {
                $kunci .= '#' . $urutan;
            }
            $hasil[$kunci] = (array) $entri;
        }

        return $hasil;
    }

    /**
     * @param  array $terkirim kunci entri yang sudah terkirim (peta [kunci => ids]); true = semua terkirim (record lama)
     * @return array<int, array{waktu: string, isi: string, kode: string, status: string}>
     */
    public static function barisTandaVital(array $daftar, array|bool $terkirim): array
    {
        $tampilanTandaVitalList = [];
        foreach (self::entriTandaVital($daftar) as $kunci => $entri) {
            $isi = [];
            $kode = [];
            if (!empty($entri['sistolik']) && !empty($entri['distolik'])) {
                $isi[] = 'TD ' . $entri['sistolik'] . '/' . $entri['distolik'];
                $kode[] = C01ObservationTandaVital::TEKANAN_DARAH['panel']['code'];
            }
            foreach (C01ObservationTandaVital::VITAL_TUNGGAL as $kunciVital => $peta) {
                $nilai = $entri[$kunciVital] ?? null;
                if (!empty($nilai) && is_numeric($nilai)) {
                    $isi[] = $peta['label'] . ' ' . $nilai . ' ' . $peta['satuanTampil'];
                    $kode[] = $peta['loinc'];
                }
            }
            $komponenGcs = C03ObservationNyeriKesadaran::komponenGcsObservasi($entri);
            foreach (C03ObservationNyeriKesadaran::gcs($komponenGcs) as $urutanGcs => $observationGcs) {
                if ($urutanGcs === 0) {
                    $isi[] = 'GCS ' . C03ObservationNyeriKesadaran::teksGcs($komponenGcs);
                }
                $kode[] = $observationGcs['code']['code'];
            }
            $tampilanTandaVitalList[] = [
                'waktu' => trim((string) ($entri['waktuPemeriksaan'] ?? '')) ?: '-',
                'isi' => $isi !== [] ? implode(' · ', $isi) : '(tanpa nilai tanda vital)',
                'kode' => $kode !== [] ? 'LOINC ' . implode(', ', $kode) : 'tidak dikirim — tak ada nilai valid',
                'status' => $kode === [] ? '' : (($terkirim === true || isset($terkirim[$kunci])) ? 'terkirim' : 'akan dikirim'),
            ];
        }

        return $tampilanTandaVitalList;
    }

    /**
     * Pemberian obat & cairan (observasi.obatDanCairan.pemberianObatDanCairan[]) — MedicationAdministration.
     *
     * @param  array|bool $terkirim peta [id entri => id] (UGD); true = kartu sudah mengirim (RI, sekali kirim)
     * @return array<int, array{waktu: string, isi: string, kode: string, status: string}>
     */
    public static function barisPemberianObat(array $daftar, array|bool $terkirim): array
    {
        $productIdList = collect($daftar)->pluck('productId')->map(fn($id) => trim((string) $id))->filter()->unique()->values()->all();
        $kfa = $productIdList === [] ? collect() : DB::table('immst_products')
            ->whereIn('product_id', $productIdList)
            ->whereRaw('product_id_satusehat IS NOT NULL AND LENGTH(TRIM(product_id_satusehat)) > 0')
            ->pluck('product_id_satusehat', 'product_id');

        $tampilanPemberianObatList = [];
        foreach (array_values($daftar) as $urutan => $entri) {
            $kunci = (string) (($entri['id'] ?? '') ?: 'urutan-' . $urutan);
            $productId = trim((string) ($entri['productId'] ?? ''));
            $kodeKfa = $productId !== '' ? (string) ($kfa[$productId] ?? '') : '';
            $dosis = C07ObservationLanjutanRi::dosis((string) ($entri['dosis'] ?? ''));
            $rute = C07ObservationLanjutanRi::rute((string) ($entri['rute'] ?? ''));

            $kode = match (true) {
                ($entri['jenisPemberian'] ?? 'OBAT') === 'DARAH' => 'tidak dikirim — transfusi darah',
                in_array($entri['jenisPemberian'] ?? 'OBAT', ['ORAL', 'NGT'], true) => 'tidak dikirim — cairan oral / NGT, bukan obat',
                $productId === '' => 'tidak dikirim — obat/cairan diketik bebas, bukan dari Master Obat',
                $kodeKfa === '' => 'tidak dikirim — obat belum punya kode KFA (lengkapi di Master Obat)',
                default => 'KFA ' . $kodeKfa
                    . ($dosis !== null ? ' · dosis ' . $dosis['value'] . ' ' . $dosis['code'] : (C07ObservationLanjutanRi::catatanDosis($entri['dosis'] ?? null, $entri['rute'] ?? null) !== null
                        ? ' · dosis dikirim sebagai catatan (satuan tak berkode)' : ' · dosis tak terurai (tidak dikirim)'))
                    . ($dosis !== null && $rute !== null ? ' · rute ATC ' . $rute['code'] . ' (' . $rute['display'] . ')' : ''),
            };
            $tampilanPemberianObatList[] = [
                'waktu' => trim((string) ($entri['waktuPemberian'] ?? '')) ?: '-',
                'isi' => trim(implode(' · ', array_filter([
                    trim((string) ($entri['namaObatAtauJenisCairan'] ?? '')),
                    trim((string) ($entri['dosis'] ?? '')),
                    trim((string) ($entri['rute'] ?? '')),
                ]))),
                'kode' => $kode,
                'status' => $kodeKfa === '' ? '' : (($terkirim === true || (is_array($terkirim) && isset($terkirim[$kunci]))) ? 'terkirim' : 'akan dikirim'),
            ];
        }

        return $tampilanPemberianObatList;
    }

    /**
     * Oksigen & pengeluaran urin (RI) — Observation; kode dari C07ObservationLanjutanRi.
     *
     * @return array<int, array{waktu: string, isi: string, kode: string, status: string}>
     */
    public static function barisOksigenDanUrin(array $oksigen, array $pengeluaran, bool $terkirim): array
    {
        $tampilanOksigenUrinList = [];
        foreach ($oksigen as $entri) {
            $observasi = C07ObservationLanjutanRi::oksigen((array) $entri);
            $tampilanOksigenUrinList[] = [
                'waktu' => trim((string) ($entri['tanggalWaktuMulai'] ?? '')) ?: '-',
                'isi' => 'Oksigen · ' . implode(' ', array_filter(array_map('trim', [
                    (string) ($entri['jenisAlatOksigen'] ?? ''),
                    (string) ($entri['jenisAlatOksigenDetail'] ?? ''),
                    (string) ($entri['dosisOksigen'] ?? ''),
                    (string) ($entri['dosisOksigenDetail'] ?? ''),
                ]), fn (string $isian) => $isian !== '')),
                'kode' => $observasi === [] ? 'tidak dikirim — laju aliran tak terbaca' : 'LOINC ' . collect($observasi)->pluck('code.code')->implode(', '),
                'status' => $observasi === [] ? '' : ($terkirim ? 'terkirim' : 'akan dikirim'),
            ];
        }
        foreach ($pengeluaran as $entri) {
            $observasi = C07ObservationLanjutanRi::pengeluaran((array) $entri);
            $tampilanOksigenUrinList[] = [
                'waktu' => trim((string) ($entri['waktuPengeluaran'] ?? '')) ?: '-',
                'isi' => 'Pengeluaran · ' . trim(trim((string) ($entri['jenisOutput'] ?? '')) . ' ' . trim((string) ($entri['volume'] ?? '')) . ' mL'),
                'kode' => $observasi === [] ? 'tidak dikirim — jenis selain urin / volume kosong' : 'LOINC ' . collect($observasi)->pluck('code.code')->implode(', '),
                'status' => $observasi === [] ? '' : ($terkirim ? 'terkirim' : 'akan dikirim'),
            ];
        }

        return $tampilanOksigenUrinList;
    }
}
