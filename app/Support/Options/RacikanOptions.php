<?php

namespace App\Support\Options;

use App\Support\Terminologi\E05MedicationFormTakar;
use Illuminate\Validation\Rule;

/**
 * SUMBER TUNGGAL pilihan & bentuk isian racikan di e-resep dokter (RJ/UGD/RI).
 *
 * Tersimpan per bahan di `eresepRacikan[]`:
 *   dosis          teks lengkap "5 mg" / "3 tablet dibagi rata" — dibaca cetakan, layar apotek, teks terapi
 *   pembagianDosis kunci PEMBAGIAN_DOSIS; TIDAK ADA di racikan lama (= "Dosis untuk" belum dipilih)
 *   qty, catatan (= bentuk Kapsul / Puyer / …), catatanKhusus (= signa)
 *                  SATU per nomor racikan, disimpan di bahan TERAKHIRNYA (cetakan menulisnya di baris itu,
 *                  jadi terbaca sesudah semua obat); bahan lain ''
 *   takar          dikosongkan: hilir memakainya untuk dua arti (satuan hasil di cetakan, satuan dosis di terapi)
 *
 * Di FORM nama yang sama berisi pecahannya: dosis = angka, takar = satuan dosis, catatan = bentuk. Angka & satuan
 * dibaca lagi dari teks `dosis` (uraiDosis), jadi JSON tidak punya nama baru untuk keduanya.
 */
final class RacikanOptions
{
    public const SATUAN_DOSIS = ['mg', 'g', 'ml', 'tablet', 'kapsul'];

    public const BENTUK = ['Kapsul', 'Puyer', 'Salep', 'Sirup'];

    /** Dosis yang ditulis dokter berlaku untuk … (padanan d.t.d / non-d.t.d). */
    public const PEMBAGIAN_DOSIS = [
        'perUnit' => 'Tiap kapsul / bungkus',
        'dibagiRata' => 'Semua, dibagi rata',
    ];

    private const AKHIRAN_DIBAGI_RATA = ' dibagi rata';

    private const EJAAN_SATUAN = [
        'mg' => 'mg',
        'g' => 'g', 'gr' => 'g', 'gram' => 'g',
        'ml' => 'ml', 'cc' => 'ml',
        'tab' => 'tablet', 'tabl' => 'tablet', 'tb' => 'tablet', 'tablet' => 'tablet',
        'kap' => 'kapsul', 'kaps' => 'kapsul', 'kapsul' => 'kapsul', 'cap' => 'kapsul', 'caps' => 'kapsul',
    ];

    public static function teksDosis(string $nilai, string $satuan, ?string $pembagianDosis): string
    {
        return trim("{$nilai} {$satuan}") . ($pembagianDosis === 'dibagiRata' ? self::AKHIRAN_DIBAGI_RATA : '');
    }

    /**
     * Urai ketikan "5mg", "1/2 tab", "0,5". Satuan '' bila tak ditulis; teks yang tak terbaca dikembalikan utuh.
     *
     * @return array{nilai: string, satuan: string, dibagiRata: bool}
     */
    public static function uraiDosis(?string $dosis): array
    {
        $teks = trim((string) $dosis);
        $dibagiRata = str_ends_with($teks, self::AKHIRAN_DIBAGI_RATA);
        $teksDosis = $dibagiRata ? substr($teks, 0, -strlen(self::AKHIRAN_DIBAGI_RATA)) : $teks;

        if (preg_match('/^(\d+(?:[.,]\d+)?(?:\s*\/\s*\d+)?)\s*([a-z]*)\.?$/i', $teksDosis, $cocok)) {
            $satuan = $cocok[2] === '' ? '' : (self::EJAAN_SATUAN[strtolower($cocok[2])] ?? null);
            if ($satuan !== null) {
                return ['nilai' => preg_replace('/\s+/', '', $cocok[1]), 'satuan' => $satuan, 'dibagiRata' => $dibagiRata];
            }
        }

        return ['nilai' => $teks, 'satuan' => '', 'dibagiRata' => $dibagiRata];
    }

    /** Dokter boleh mengetik "5 mg" langsung di kolom Dosis; satuan pilihan yang berbeda dibiarkan agar ditolak validasi. */
    public static function rapikanIsian(array $isian): array
    {
        $hasilUrai = self::uraiDosis($isian['dosis'] ?? '');
        $satuanDipilih = (string) ($isian['takar'] ?? '');

        if ($hasilUrai['satuan'] === '' || $satuanDipilih === '' || $satuanDipilih === $hasilUrai['satuan']) {
            $isian['dosis'] = $hasilUrai['nilai'];
            $isian['takar'] = $hasilUrai['satuan'] ?: $satuanDipilih;
        }

        return $isian;
    }

    /** Isian sel tabel dari satu bahan tersimpan (racikan lama: diurai dari teks, belum dianggap terstruktur). */
    public static function isianBahan(array $bahan): array
    {
        $hasilUrai = self::uraiDosis($bahan['dosis'] ?? '');

        return [
            'dosis' => $hasilUrai['nilai'],
            'takar' => $hasilUrai['satuan'],
            'qty' => (string) ($bahan['qty'] ?? ''),
            'catatan' => self::bentukDariCatatan($bahan['catatan'] ?? ''),
            'catatanKhusus' => (string) ($bahan['catatanKhusus'] ?? ''),
        ];
    }

    /** "kapsul" / "kpsul" / "puyer" lama → pilihan baku; catatan lain ("kp nyeri") dikembalikan utuh. */
    private static function bentukDariCatatan(?string $catatan): string
    {
        $teks = trim((string) $catatan);
        $bentuk = preg_match('/^\S+$/', $teks) ? E05MedicationFormTakar::takarRacikan([['catatan' => $teks]]) : '';

        return in_array($bentuk, self::BENTUK, true) ? $bentuk : $teks;
    }

    /** @return list<string> pilihan bentuk + nilai lama di luar daftar, supaya catatan lama tidak hilang dari layar */
    public static function opsiBentuk(?string $nilai): array
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' || in_array($nilai, self::BENTUK, true) ? self::BENTUK : [...self::BENTUK, $nilai];
    }

    /** Isian tabel seluruh bahan; Jml, Bentuk & Signa = nilai racikannya. */
    public static function isianList(array $bahanList): array
    {
        return array_map(function (array $bahan) use ($bahanList): array {
            $nilaiRacikan = self::nilaiRacikan($bahanList, (string) ($bahan['noRacikan'] ?? ''));

            return self::isianBahan($nilaiRacikan + $bahan);
        }, $bahanList);
    }

    /**
     * Jml, bentuk & signa satu nomor racikan. Racikan lama menulisnya di baris bahan mana saja: yang pertama terisi
     * dipakai, signa yang berbeda digabung supaya tidak ada yang hilang.
     *
     * @return array{qty: string, catatan: string, catatanKhusus: string}
     */
    public static function nilaiRacikan(array $bahanList, string $noRacikan): array
    {
        $anggota = collect($bahanList)->filter(fn($bahan) => (string) ($bahan['noRacikan'] ?? '') === $noRacikan);
        $terisi = fn(string $kunci) => $anggota->pluck($kunci)->map(fn($nilai) => trim((string) $nilai))->filter(fn($nilai) => $nilai !== '')->unique();

        return [
            'qty' => (string) $terisi('qty')->first(),
            'catatan' => (string) $terisi('catatan')->first(),
            'catatanKhusus' => $terisi('catatanKhusus')->implode(', '),
        ];
    }

    /** Signa untuk cetakan & telaah: "S 3 dd 1". '' bila kosong / hanya awalan "s" (kebiasaan UGD di baris awal racikan lama). */
    public static function teksSigna(?string $signa): string
    {
        $teks = trim((string) $signa);

        return in_array(strtolower($teks), ['', 's', 's.'], true) ? '' : "S {$teks}";
    }

    /** Simpan Jml, bentuk & signa di bahan terakhir nomor racikan itu; bahan lainnya dikosongkan. */
    public static function pasangNilaiRacikan(array $bahanList, string $noRacikan, array $nilaiRacikan): array
    {
        $urutanAnggota = array_keys(array_filter($bahanList, fn($bahan) => (string) ($bahan['noRacikan'] ?? '') === $noRacikan));
        foreach ($urutanAnggota as $urutan) {
            foreach (['qty', 'catatan', 'catatanKhusus'] as $kunci) {
                $bahanList[$urutan][$kunci] = $urutan === end($urutanAnggota) ? trim((string) ($nilaiRacikan[$kunci] ?? '')) : '';
            }
        }

        return $bahanList;
    }

    /**
     * Sesudah bahan baru ditambahkan: Jml, bentuk & signa ikut pindah ke bahan terakhir. Racikan lama yang Jml atau
     * bentuknya bertentangan dibiarkan apa adanya sampai dokter menyimpannya sendiri di tabel.
     */
    public static function susunNilaiRacikan(array $bahanList, string $noRacikan, array $nilaiDiisi): array
    {
        $anggota = collect($bahanList)->filter(fn($bahan) => (string) ($bahan['noRacikan'] ?? '') === $noRacikan);
        $bertentangan = fn(string $kunci) => $anggota->pluck($kunci)->map(fn($nilai) => strtolower(trim((string) $nilai)))->filter(fn($nilai) => $nilai !== '')->unique()->count() > 1;

        if (!$nilaiDiisi && ($bertentangan('qty') || $bertentangan('catatan'))) {
            return $bahanList;
        }

        return self::pasangNilaiRacikan($bahanList, $noRacikan, $nilaiDiisi + self::nilaiRacikan($bahanList, $noRacikan));
    }

    /** Buang satu bahan; bila ia pemegang Jml / bentuk / signa, nilainya pindah ke bahan yang tersisa. */
    public static function buangBahan(array $bahanList, int $urutanBahan): array
    {
        $bahan = $bahanList[$urutanBahan];
        $noRacikan = (string) ($bahan['noRacikan'] ?? '');
        $nilaiRacikan = self::nilaiRacikan($bahanList, $noRacikan);
        unset($bahanList[$urutanBahan]);
        $bahanList = array_values($bahanList);

        $pemegangNilai = filled($bahan['qty'] ?? '') || filled($bahan['catatan'] ?? '') || filled($bahan['catatanKhusus'] ?? '');

        return $pemegangNilai ? self::pasangNilaiRacikan($bahanList, $noRacikan, $nilaiRacikan) : $bahanList;
    }

    /** Pembagian dosis satu nomor racikan; null = belum dipilih (racikan baru / lama). */
    public static function pembagianRacikan(array $bahanList, string $noRacikan): ?string
    {
        foreach ($bahanList as $bahan) {
            if ((string) ($bahan['noRacikan'] ?? '') === $noRacikan && isset(self::PEMBAGIAN_DOSIS[$bahan['pembagianDosis'] ?? ''])) {
                return $bahan['pembagianDosis'];
            }
        }

        return null;
    }

    /** Pasang pembagian dosis ke semua bahan satu nomor racikan; akhiran "dibagi rata" di teks dosis ikut. */
    public static function pasangPembagian(array $bahanList, string $noRacikan, string $pembagianDosis): array
    {
        foreach ($bahanList as $urutan => $bahan) {
            if ((string) ($bahan['noRacikan'] ?? '') !== $noRacikan) {
                continue;
            }
            $bahanList[$urutan]['pembagianDosis'] = $pembagianDosis;
            $hasilUrai = self::uraiDosis($bahan['dosis'] ?? '');
            if ($hasilUrai['satuan'] !== '' && $hasilUrai['dibagiRata'] !== ($pembagianDosis === 'dibagiRata')) {
                $bahanList[$urutan]['dosis'] = self::teksDosis($hasilUrai['nilai'], $hasilUrai['satuan'], $pembagianDosis);
            }
        }

        return $bahanList;
    }

    public static function aturanBahan(string $awalan = ''): array
    {
        return [
            "{$awalan}dosis" => ['required', 'max:20', 'regex:/^(?=[\d.,]*[1-9])\d+([.,]\d+)?(\/0*[1-9]\d*)?$/'],
            "{$awalan}takar" => ['required', 'in:' . implode(',', self::SATUAN_DOSIS)],
        ];
    }

    /** @param string|null $bentukLama catatan racikan lama yang boleh disimpan apa adanya */
    public static function aturanRacikan(string $awalan = '', ?string $bentukLama = null): array
    {
        return [
            "{$awalan}qty" => 'nullable|integer|min:1|digits_between:1,3',
            "{$awalan}catatan" => ["required_with:{$awalan}qty", 'nullable', Rule::in(self::opsiBentuk($bentukLama))],
            "{$awalan}catatanKhusus" => 'nullable|max:150',
        ];
    }

    public static function pesan(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
            'min' => ':attribute minimal :min.',
            'integer' => ':attribute harus angka bulat.',
            'digits_between' => ':attribute harus :min sampai :max angka.',
            'in' => ':attribute dipilih dari daftar.',
            'regex' => ':attribute harus angka atau pecahan, mis. 5, 0,5 atau 1/2.',
            'required_with' => ':attribute wajib dipilih bila Jml diisi.',
        ];
    }

    public static function namaIsian(string $awalan = ''): array
    {
        return [
            "{$awalan}dosis" => 'Dosis',
            "{$awalan}takar" => 'Satuan',
            "{$awalan}qty" => 'Jml',
            "{$awalan}catatan" => 'Bentuk',
            "{$awalan}catatanKhusus" => 'Signa',
        ];
    }
}
