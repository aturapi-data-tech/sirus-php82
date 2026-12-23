<?php

namespace App\Support;

use App\Http\Traits\BPJS\SisruteTrait;
use App\Support\Options\RujukanKompetensiOptions;

/**
 * Kelompok Layanan rujukan dari API Referensi BPJS — WAJIB diisi sejak info
 * checkpoint SATUSEHAT Rujukan 30/11/26.
 *
 * Dipakai dua jenis panel:
 *  - panel BPJS (VClaim/SISRUTE) → mengirim ID BPJS apa adanya (IdKelompokLayanan);
 *  - panel FHIR SATUSEHAT → ID BPJS diterjemahkan ke kode TK lewat
 *    RujukanKompetensiOptions::KODE_SATUSEHAT_DARI_ID_BPJS (penomorannya berbeda).
 *
 * Daftarnya diambil dari API, bukan disalin ke kode, supaya perubahan isi/nama di
 * BPJS ikut terbawa tanpa mapping ulang.
 */
final class RujukanKelompokLayanan
{
    /**
     * Kelompok untuk satu diagnosa; bila BPJS tak memetakan diagnosa itu (atau
     * gagal), jatuh ke daftar lengkap supaya petugas tetap bisa memilih.
     *
     * @return array{kelompokList: list<array{id: string, nama: string}>, sumber: 'diagnosa'|'semua'|'', pesan: string}
     *   sumber '' = keduanya gagal; pesan = alasan untuk ditampilkan.
     */
    public static function dariBpjs(string $kodeDiagnosa): array
    {
        $responDiagnosa = SisruteTrait::sisrute_get_kelompok_layanan_diagnosa($kodeDiagnosa)->getOriginalContent();
        $kelompokList = self::ambilKelompokLayananList($responDiagnosa);
        if ($kelompokList !== []) {
            return ['kelompokList' => $kelompokList, 'sumber' => 'diagnosa', 'pesan' => ''];
        }

        $pesanDiagnosa = self::diagnosaTakDipetakan($responDiagnosa)
            ? "BPJS tidak memetakan diagnosa {$kodeDiagnosa} ke kelompok layanan"
            : 'Kelompok layanan per diagnosa gagal dimuat ' . self::ringkasPesan($responDiagnosa);

        $responSemua = SisruteTrait::sisrute_get_kelompok_layanan()->getOriginalContent();
        $kelompokList = self::ambilKelompokLayananList($responSemua);
        if ($kelompokList !== []) {
            return ['kelompokList' => $kelompokList, 'sumber' => 'semua', 'pesan' => "{$pesanDiagnosa} — pilih manual dari daftar lengkap."];
        }

        return ['kelompokList' => [], 'sumber' => '', 'pesan' => "{$pesanDiagnosa}; daftar lengkap juga gagal " . self::ringkasPesan($responSemua) . '.'];
    }

    /**
     * Versi panel FHIR: kode TK SATUSEHAT yang disarankan untuk diagnosa ini.
     * Hanya dari pemetaan per diagnosa — daftar lengkap tidak berguna sebagai
     * saran (panel FHIR sudah menampilkan 24 kelompok Lampiran 4).
     *
     * @return array{kodeList: list<string>, pesan: string}
     */
    public static function saranKodeSatuSehat(string $kodeDiagnosa): array
    {
        $respon = SisruteTrait::sisrute_get_kelompok_layanan_diagnosa($kodeDiagnosa)->getOriginalContent();
        if (self::kodeRespon($respon) != 200 && !self::diagnosaTakDipetakan($respon)) {
            return ['kodeList' => [], 'pesan' => 'Saran kelompok dari BPJS gagal dimuat ' . self::ringkasPesan($respon) . ' — pilih manual.'];
        }

        $kelompokList = self::ambilKelompokLayananList($respon);
        $kodePerKelompok = array_map(fn($kelompok) => RujukanKompetensiOptions::kodeSatuSehatDariKelompokBpjs($kelompok['id'], $kelompok['nama']), $kelompokList);

        // Satu saja tak cocok = tabel sudah tertinggal, jadi tidak ada yang disarankan (saran tunggal terisi otomatis di panel).
        if (in_array(null, $kodePerKelompok, true)) {
            $kelompokBpjs = implode(', ', array_map(fn($kelompok) => "{$kelompok['id']} = {$kelompok['nama']}", $kelompokList));

            return ['kodeList' => [], 'pesan' => "Nomor kelompok BPJS berubah ({$kelompokBpjs}) — pilih manual dan laporkan ke Tim IT."];
        }
        $kodeList = array_values(array_unique($kodePerKelompok));

        return [
            'kodeList' => $kodeList,
            'pesan' => $kodeList === [] ? "BPJS tidak memetakan diagnosa {$kodeDiagnosa} ke kelompok layanan — pilih manual." : '',
        ];
    }

    /** @return list<array{id: string, nama: string}> */
    private static function ambilKelompokLayananList($respon): array
    {
        if (self::kodeRespon($respon) != 200) {
            return [];
        }

        $isiRespon = $respon['response'] ?? [];
        $kelompokMentahList = collect([$isiRespon['list'] ?? null, $isiRespon['kelompokLayanan'] ?? null, $isiRespon['data'] ?? null, is_array($isiRespon) && array_is_list($isiRespon) ? $isiRespon : null])
            ->first(fn($kelompokList) => is_array($kelompokList) && $kelompokList !== []);

        return collect($kelompokMentahList ?? [])
            ->map(fn($kelompok) => [
                'id' => (string) ($kelompok['idKelompokLayanan'] ?? ($kelompok['IdKelompokLayanan'] ?? ($kelompok['id'] ?? ''))),
                'nama' => (string) ($kelompok['namaKelompokLayanan'] ?? ($kelompok['nmKelompokLayanan'] ?? ($kelompok['nama'] ?? ($kelompok['display'] ?? '')))),
            ])
            ->filter(fn($kelompok) => $kelompok['id'] !== '' && ctype_digit($kelompok['id']))
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * Diagnosa di luar pemetaan BPJS dibalas 400 "Data tidak ditemukan" (dev 30/11/26,
     * mis. Z99.9) — itu jawaban sah, bukan gangguan; bedakan supaya petugas tak mengira
     * BPJS sedang bermasalah.
     */
    private static function diagnosaTakDipetakan($respon): bool
    {
        $kodeRespon = self::kodeRespon($respon);

        return $kodeRespon == 200 || ($kodeRespon == 400 && str_contains(strtolower((string) ($respon['metadata']['message'] ?? '')), 'tidak ditemukan'));
    }

    private static function kodeRespon($respon): int
    {
        return (int) ($respon['metadata']['code'] ?? 0);
    }

    private static function ringkasPesan($respon): string
    {
        return '[' . self::kodeRespon($respon) . '] ' . ($respon['metadata']['message'] ?? 'tanpa pesan');
    }
}
