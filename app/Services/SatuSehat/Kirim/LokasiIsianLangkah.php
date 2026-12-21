<?php

namespace App\Services\SatuSehat\Kirim;

use App\Services\SatuSehat\BatalLayanan\LangkahBatalLayanan;

/**
 * Tempat petugas mengisi data tiap langkah kirim (layar → tab → bagian), untuk tab Status Kirim di Monitoring:
 * baris yang gagal langsung menunjukkan ke mana datanya harus dibetulkan. Hanya teks tampilan.
 *
 * Langkah baru di DaftarLangkahKirim → tambahkan lokasinya di sini. Nama tab diambil dari label di layar EMR.
 */
final class LokasiIsianLangkah
{
    private const RJ = [
        'encounter' => 'Pendaftaran RJ · Task ID poli (masuk ruang)',
        'kepesertaan' => 'SEP RJ (nomor kartu) · Master Pasien (No. Kartu BPJS, NIK)',
        'condition' => 'EMR RJ → Diagnosis (ICD-10)',
        'observation' => 'EMR RJ → Pemeriksaan → Umum',
        'head-to-toe' => 'EMR RJ → Pemeriksaan → Anatomi',
        'procedure' => 'EMR RJ → Diagnosis (Procedure ICD-9-CM)',
        'medication-request' => 'E-Resep RJ · kode KFA di Master Obat',
        'chief-complaint' => 'EMR RJ → Anamnesa (Keluhan Utama) · kode di Coding SATUSEHAT',
        'keluhan-penyerta' => 'Coding SATUSEHAT RJ → Anamnesa',
        'riwayat-penyakit' => 'EMR RJ → Anamnesa · kode di Coding SATUSEHAT',
        'riwayat-keluarga' => 'Coding SATUSEHAT RJ → Anamnesa',
        'riwayat-pengobatan' => 'Coding SATUSEHAT RJ → Anamnesa',
        'riwayat-perjalanan' => 'EMR RJ → Anamnesa (Riwayat Penyakit Sekarang)',
        'allergy' => 'EMR RJ → Anamnesa (Alergi) · kode di Coding SATUSEHAT',
        'medication-dispense' => 'Antrian Apotek RJ → Task 6 & 7',
        'lab' => 'Laboratorium (hasil selesai) · kode LOINC di Master Lab',
        'radiologi' => 'Radiologi (hasil bacaan)',
        'laporan-operasi' => 'Modul Dokumen RJ → Pelayanan Bedah → Laporan Operasi',
        'clinical-impression' => 'EMR RJ → Diagnosis (ICD-10)',
        'penilaian' => 'EMR RJ → Penilaian → Risiko Jatuh & Gizi',
        'nyeri-kesadaran' => 'EMR RJ → Penilaian → Nyeri · Pemeriksaan → Umum (kesadaran)',
        'status-psikologis' => 'EMR RJ → Anamnesa → Status Psikologis',
        'telaah-resep' => 'Antrian Apotek RJ → Telaah Resep',
        'prognosis' => 'EMR RJ → Perencanaan → Tindak Lanjut (Kondisi Pulang & Prognosis)',
        'rencana-rawat' => 'EMR RJ → Perencanaan → Terapi',
        'asuhan-keperawatan' => 'EMR RJ → Asuhan Keperawatan',
        'edukasi' => 'Modul Dokumen RJ → Edukasi Terintegrasi',
        'rencana-tindak-lanjut' => 'EMR RJ → Perencanaan → Tindak Lanjut (SKDP)',
        'permintaan-rawat-inap' => 'Modul Dokumen RJ → Surat Permintaan Rawat Inap',
        'kondisi-pulang' => 'EMR RJ → Perencanaan → Tindak Lanjut (Kondisi Pulang & Prognosis)',
        'encounter-selesai' => 'Task ID 5 (tanpa obat) / 7 (dengan obat)',
        'resume-medis' => 'Disusun otomatis dari langkah yang sudah terkirim',
    ];

    private const UGD = [
        'encounter' => 'Pendaftaran UGD',
        'kedatangan' => 'EMR UGD → Anamnesa → Pengkajian · Screening UGD (triase)',
        'condition' => 'EMR UGD → Diagnosis (ICD-10)',
        'observation' => 'EMR UGD → Pemeriksaan → Umum · tab Observasi Lanjutan',
        'head-to-toe' => 'EMR UGD → Pemeriksaan → Anatomi',
        'persalinan' => 'Modul Dokumen UGD → Laporan Persalinan · Pengkajian Awal Obstetri',
        'bayi-baru-lahir' => 'Modul Dokumen UGD (kunjungan bayi) → Pengkajian Awal Bayi',
        'procedure' => 'EMR UGD → Diagnosis (Procedure ICD-9-CM)',
        'medication-request' => 'E-Resep UGD · kode KFA di Master Obat',
        'chief-complaint' => 'EMR UGD → Anamnesa (Keluhan Utama) · kode di Coding SATUSEHAT',
        'riwayat-penyakit' => 'EMR UGD → Anamnesa · kode di Coding SATUSEHAT',
        'riwayat-keluarga' => 'Coding SATUSEHAT UGD → Anamnesa',
        'riwayat-pengobatan' => 'Coding SATUSEHAT UGD → Anamnesa',
        'riwayat-perjalanan' => 'EMR UGD → Anamnesa (Riwayat Penyakit Sekarang)',
        'allergy' => 'EMR UGD → Anamnesa (Alergi) · kode di Coding SATUSEHAT',
        'medication-dispense' => 'Antrian Apotek UGD → Task 6 & 7',
        'pemberian-obat' => 'EMR UGD → tab Pemberian Obat, Cairan & Darah',
        'lab' => 'Laboratorium (hasil selesai) · kode LOINC di Master Lab',
        'radiologi' => 'Radiologi (hasil bacaan)',
        'laporan-operasi' => 'Modul Dokumen UGD → Pelayanan Bedah → Laporan Operasi',
        'clinical-impression' => 'EMR UGD → Diagnosis (ICD-10)',
        'penilaian' => 'EMR UGD → tab Penilaian → Risiko Jatuh & Gizi',
        'nyeri-kesadaran' => 'EMR UGD → tab Penilaian → Nyeri · Pemeriksaan → Umum (kesadaran, GCS) · Screening UGD (cadangan kesadaran)',
        'status-psikologis' => 'EMR UGD → Anamnesa → Psikologis & Mental',
        'telaah-resep' => 'Antrian Apotek UGD → Telaah Resep',
        'rencana-rawat' => 'EMR UGD → Perencanaan → Terapi',
        'asuhan-keperawatan' => 'EMR UGD → Asuhan Keperawatan',
        'edukasi' => 'Modul Dokumen UGD → Edukasi Terintegrasi',
        'rencana-tindak-lanjut' => 'EMR UGD → Perencanaan → Tindak Lanjut (SKDP)',
        'permintaan-rawat-inap' => 'Modul Dokumen UGD → Surat Permintaan Rawat Inap',
        'perencanaan-pulang' => 'EMR UGD → Perencanaan → Discharge Planning',
        'kondisi-pulang' => 'EMR UGD → Perencanaan → Tindak Lanjut (Kondisi Saat Keluar)',
        'smpk' => 'Modul Dokumen UGD → Surat Kematian',
        'encounter-selesai' => 'Task ID 7 / jam selesai pemeriksaan di EMR UGD → Perencanaan',
        'resume-medis' => 'Disusun otomatis dari langkah yang sudah terkirim',
    ];

    private const RI = [
        'encounter' => 'Pendaftaran RI · pindah kamar',
        'episode' => 'Pendaftaran RI',
        'condition' => 'EMR RI → Diagnosis (ICD)',
        'procedure' => 'EMR RI → Diagnosis (ICD)',
        'observation' => 'EMR RI → Pengkajian Perawat (Bagian 4) · Observasi → Observasi Lanjutan',
        'head-to-toe' => 'EMR RI → Pengkajian Dokter (Bagian 2.2 Anatomi)',
        'medication-request' => 'E-Resep RI · kode KFA di Master Obat',
        'chief-complaint' => 'EMR RI → Pengkajian Dokter (Bagian 1) · kode di Coding SATUSEHAT',
        'keluhan-penyerta' => 'Coding SATUSEHAT RI → Anamnesa',
        'riwayat-penyakit' => 'Coding SATUSEHAT RI → Anamnesa',
        'riwayat-keluarga' => 'Coding SATUSEHAT RI → Anamnesa',
        'riwayat-pengobatan' => 'Coding SATUSEHAT RI → Anamnesa',
        'riwayat-perjalanan' => 'EMR RI → Pengkajian Dokter (Bagian 1)',
        'allergy' => 'EMR RI → Pengkajian Dokter (Bagian 1) · kode di Coding SATUSEHAT',
        'medication-dispense' => 'Antrian Apotek RI → Task 6 & 7 per lembar resep',
        'observasi-lanjutan' => 'EMR RI → Observasi → Obat, Cairan & Darah · Pengeluaran Cairan · Pemakaian Oksigen',
        'lab' => 'Laboratorium (hasil selesai) · kode LOINC di Master Lab',
        'radiologi' => 'Radiologi (hasil bacaan)',
        'cppt' => 'EMR RI → CPPT',
        'penilaian' => 'EMR RI → Penilaian → Risiko Jatuh & Gizi',
        'status-psikologis' => 'EMR RI → Pengkajian Perawat (Bagian 3)',
        'diet' => 'EMR RI → Pengkajian Dokter (Bagian 5)',
        'edukasi' => 'Modul Dokumen RI → Edukasi Terintegrasi',
        'perencanaan-pulang' => 'EMR RI → Perencanaan (Discharge Planning)',
        'prognosis' => 'EMR RI → Perencanaan (Kondisi Saat Keluar & Prognosis)',
        'rencana-tindak-lanjut' => 'EMR RI → Surat Kontrol (SKDP)',
        'kondisi-pulang' => 'EMR RI → Perencanaan (Kondisi Saat Keluar & Prognosis)',
        'persalinan' => 'Modul Dokumen RI → Laporan Persalinan · Pengkajian Awal Obstetri',
        'bayi-baru-lahir' => 'Modul Dokumen RI (kunjungan bayi) → Pengkajian Awal Bayi',
        'smpk' => 'Modul Dokumen RI → Surat Kematian',
        'encounter-selesai' => 'Tanggal pulang (Kasir RI)',
        'episode-selesai' => 'Tanggal pulang (Kasir RI)',
        'resume-medis' => 'Disusun otomatis dari langkah yang sudah terkirim',
    ];

    public static function cari(string $jalur, string $namaLangkah): string
    {
        if ($namaLangkah === LangkahBatalLayanan::NAMA) {
            return 'Menu Batal Layanan SATUSEHAT';
        }
        $lokasiPerLangkah = match ($jalur) {
            'RJ' => self::RJ,
            'UGD' => self::UGD,
            'RI' => self::RI,
            default => [],
        };

        return $lokasiPerLangkah[$namaLangkah] ?? '';
    }
}
