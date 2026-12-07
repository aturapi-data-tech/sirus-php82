<?php

namespace App\Support\Kamar;

/**
 * RENCANA SINKRON — master kamar SIRUS adalah sumber kebenaran; Aplicares & SIRS dibuat mengikutinya.
 * Murni hitung: membandingkan data online yang sudah ditarik dengan master, menghasilkan daftar langkah untuk
 * diperiksa pengguna sebelum dijalankan. Tidak memanggil API, tidak menulis DB.
 *
 * Langkah: ['jenis', 'judul', 'rincian', 'dicentang', 'bolehDipilih', 'data']
 *   jenis  tambah | perbarui | gantiKelas (Aplicares: kelas, SIRS: tipe TT) | hapus | lewati
 * Aturan pengaman:
 *   - hapus kamar yang tak lagi di master: TIDAK dicentang otomatis;
 *   - yang masih ada pasien dirawat / dipakai 90 hari terakhir: tidak boleh dihapus lewat sinkron (lewati);
 *   - hapus duplikat milik kamar yang masih aktif (Aplicares): dicentang (bagian dari merapikan yang dipakai).
 * Data kirim (payload) dihitung ulang dari master saat dijalankan — rencana hanya menyimpan kunci.
 */
final class RencanaSinkronKamar
{
    public const JENIS = [
        'tambah' => ['Tambah', 'success'],
        'perbarui' => ['Perbarui', 'info'],
        'gantiKelas' => ['Ganti kelas / tipe', 'warning'],
        'hapus' => ['Hapus', 'danger'],
        'lewati' => ['Dilewati', 'gray'],
    ];

    /**
     * @param array<int, array> $online baris GET ketersediaan Aplicares (semua halaman)
     * @return array{langkah: array<int, array>, sesuai: int}
     */
    public static function aplicares(array $online): array
    {
        $kamarList = TempatTidurKamar::semuaKamar();
        $petaKelas = TempatTidurKamar::petaKelasAplicares();

        $onlinePerRuang = [];
        foreach ($online as $ruangAplicares) {
            $kodeRuang = (string) ($ruangAplicares['koderuang'] ?? ($ruangAplicares['kode_ruang'] ?? ''));
            if ($kodeRuang !== '') {
                $onlinePerRuang[$kodeRuang][] = [
                    'kodeKelas' => (string) ($ruangAplicares['kodekelas'] ?? ($ruangAplicares['kode_kelas'] ?? '')),
                    'nama' => (string) ($ruangAplicares['namaruang'] ?? ($ruangAplicares['nama_ruang'] ?? '')),
                    'kapasitas' => (int) ($ruangAplicares['kapasitas'] ?? 0),
                ];
            }
        }

        $langkah = [];
        $sesuai = 0;
        foreach ($kamarList as $kamar) {
            $roomId = $kamar['roomId'];   // string — kunci array PHP mengubah '1' jadi int, Aplicares menolak koderuang int
            $daftarSana = $onlinePerRuang[$roomId] ?? [];
            unset($onlinePerRuang[$roomId]);
            $judul = "{$kamar['namaKamar']} ({$roomId}) · {$kamar['namaBangsal']}";

            // Kamar nonaktif / tanpa bed: tidak boleh ada di Aplicares.
            if (!$kamar['aktif'] || $kamar['kapasitas'] < 1) {
                $sebab = !$kamar['aktif'] ? 'nonaktif di master' : 'aktif tapi belum punya bed';
                if ($daftarSana === [] && $kamar['aktif']) {
                    $langkah[] = self::langkah('lewati', $judul, 'Kamar aktif belum punya bed — tambahkan bed di master kamar dulu.');
                }
                foreach ($daftarSana as $sana) {
                    $langkah[] = self::langkahHapus($kamar, $judul . ' · kelas ' . $sana['kodeKelas'], "Kamar {$sebab}, masih ada di Aplicares.",
                        ['kodeKelas' => $sana['kodeKelas'], 'kodeRuang' => $roomId]);
                }
                continue;
            }

            $kodeKelas = $kamar['kodeKelasAplicares'] !== '' ? $kamar['kodeKelasAplicares'] : ($petaKelas[$kamar['classId']] ?? '');
            if ($kodeKelas === '') {
                $langkah[] = self::langkah('lewati', $judul, 'Kode kelas Aplicares belum diisi dan tidak ada kamar sekelas yang punya — isi di detail kamar (Master Kamar).');
                continue;
            }
            $catatanKode = $kamar['kodeKelasAplicares'] === '' ? " (kode {$kodeKelas} diambil dari kamar sekelas, ikut disimpan)" : '';

            $cocok = null;
            $lain = [];
            foreach ($daftarSana as $sana) {
                if ($cocok === null && $sana['kodeKelas'] === $kodeKelas) {
                    $cocok = $sana;
                } else {
                    $lain[] = $sana;
                }
            }
            $payload = TempatTidurKamar::payloadAplicares($kamar, $kodeKelas);
            $data = ['roomId' => $roomId, 'kodeKelas' => $kodeKelas, 'simpanKode' => $kamar['kodeKelasAplicares'] === ''];

            if ($cocok === null && $lain !== []) {
                $langkah[] = self::langkah('gantiKelas', $judul,
                    'Kelas di Aplicares ' . implode(', ', array_column($lain, 'kodeKelas')) . " → {$kodeKelas}{$catatanKode}: hapus yang lama lalu daftarkan ulang, {$payload['kapasitas']} bed.",
                    $data + ['kodeKelasLama' => array_column($lain, 'kodeKelas')]);
                continue;
            }
            foreach ($lain as $sana) {   // duplikat kelas lain untuk kamar yang sama
                $langkah[] = self::langkah('hapus', $judul . ' · kelas ' . $sana['kodeKelas'], "Duplikat: kamar ini terdaftar juga sebagai kelas {$kodeKelas}.",
                    ['kodeKelas' => $sana['kodeKelas'], 'kodeRuang' => $roomId], true);
            }

            if ($cocok === null) {
                $langkah[] = self::langkah('tambah', $judul, "Kelas {$kodeKelas}{$catatanKode}, {$payload['kapasitas']} bed ({$payload['tersedia']} tersedia).", $data);
                continue;
            }

            $beda = [];
            if ($cocok['nama'] !== $payload['namaruang']) {
                $beda[] = "nama \u{201C}{$cocok['nama']}\u{201D} → \u{201C}{$payload['namaruang']}\u{201D}";
            }
            if ($cocok['kapasitas'] !== $payload['kapasitas']) {
                $beda[] = "kapasitas {$cocok['kapasitas']} → {$payload['kapasitas']}";
            }
            if ($beda === [] && $catatanKode === '') {
                $sesuai++;
                continue;
            }
            $langkah[] = self::langkah('perbarui', $judul, ($beda !== [] ? ucfirst(implode('; ', $beda)) : 'Data sudah sama') . $catatanKode . '.', $data);
        }

        foreach ($onlinePerRuang as $kodeRuang => $daftarSana) {   // ada di Aplicares, tidak ada di master
            foreach ($daftarSana as $sana) {
                $langkah[] = self::langkah('hapus', "{$sana['nama']} ({$kodeRuang}) · kelas {$sana['kodeKelas']}", 'Tidak ada di master kamar.',
                    ['kodeKelas' => $sana['kodeKelas'], 'kodeRuang' => (string) $kodeRuang]);
            }
        }

        return ['langkah' => self::urutkan($langkah), 'sesuai' => $sesuai];
    }

    /**
     * SIRS per KAMAR: tiap kamar aktif ber-bed satu baris SIRS dengan id_tt pilihan di detail kamar.
     *
     * @param array<int, array> $online baris GET Fasyankes
     * @return array{langkah: array<int, array>, sesuai: int}
     */
    public static function sirs(array $online): array
    {
        $kamarList = TempatTidurKamar::semuaKamar();
        $peta = TempatTidurKamar::petakanSirs($kamarList, $online);
        $langkah = [];
        $sesuai = 0;

        foreach ($kamarList as $kamar) {
            $roomId = $kamar['roomId'];
            $row = $peta['perKamar'][$roomId] ?? null;
            $judul = "{$kamar['namaKamar']} ({$roomId}) · {$kamar['namaBangsal']}";
            $labelTipe = TempatTidurKamar::LABEL_TIPE_SIRS[$kamar['idTtSirs']] ?? "tipe {$kamar['idTtSirs']}";

            if (!$kamar['aktif'] || $kamar['kapasitas'] < 1) {
                if ($row !== null) {
                    $langkah[] = self::langkahHapus($kamar, "{$judul} · id_t_tt {$row['idTTt']}",
                        $kamar['aktif'] ? 'Kamar belum punya bed tapi terdaftar di SIRS.' : 'Kamar nonaktif tapi masih terdaftar di SIRS.',
                        ['idTTt' => $row['idTTt']]);
                } elseif ($kamar['aktif']) {
                    $langkah[] = self::langkah('lewati', $judul, 'Kamar aktif belum punya bed — tidak dilaporkan ke SIRS.');
                }
                continue;
            }
            if ($kamar['idTtSirs'] === '') {
                $langkah[] = self::langkah('lewati', $judul, 'Tipe TT SIRS belum dipilih — pilih di detail kamar (Master Kamar).'
                    . ($row !== null ? " Di SIRS tercatat sebagai {$row['tipe']} (id_t_tt {$row['idTTt']})." : ''));
                continue;
            }
            $ringkas = "{$labelTipe}, {$kamar['kapasitas']} bed, {$kamar['terpakai']} terpakai";
            if ($row === null) {
                $langkah[] = self::langkah('tambah', $judul, "Daftarkan: {$ringkas}.", ['roomId' => $roomId]);
                continue;
            }
            if ($row['idTt'] !== $kamar['idTtSirs']) {
                $langkah[] = self::langkah('gantiKelas', $judul,
                    "Tipe di SIRS {$row['tipe']} → {$labelTipe}: baris lama (id_t_tt {$row['idTTt']}) dihapus lalu didaftarkan ulang ({$ringkas}).",
                    ['roomId' => $roomId, 'idTTtLama' => $row['idTTt']]);
                continue;
            }

            $beda = [];
            if ($row['jumlah'] !== $kamar['kapasitas']) {
                $beda[] = "jumlah TT {$row['jumlah']} → {$kamar['kapasitas']}";
            }
            if ($row['jumlahRuang'] !== 1) {
                $beda[] = "jumlah ruang {$row['jumlahRuang']} → 1";
            }
            if ($row['terpakai'] !== null && $row['terpakai'] !== $kamar['terpakai']) {
                $beda[] = "terpakai {$row['terpakai']} → {$kamar['terpakai']}";
            }
            $namaRuang = TempatTidurKamar::namaRuang($kamar);
            if ($row['ruang'] !== $namaRuang) {
                $beda[] = "nama \u{201C}{$row['ruang']}\u{201D} → \u{201C}{$namaRuang}\u{201D}";
            }
            if ($kamar['idTTtSirs'] !== $row['idTTt']) {
                $beda[] = "simpan id_t_tt {$row['idTTt']} di master";
            }
            if ($beda === []) {
                $sesuai++;
                continue;
            }
            $langkah[] = self::langkah('perbarui', $judul, ucfirst(implode('; ', $beda)) . '.', ['roomId' => $roomId, 'idTTt' => $row['idTTt']]);
        }

        foreach ($peta['sisa'] as $row) {
            $langkah[] = self::langkah('hapus', "{$row['ruang']} · {$row['tipe']} · id_t_tt {$row['idTTt']}",
                'Tidak cocok dengan kamar mana pun di master (nama kamar tidak ditemukan / duplikat).', ['idTTt' => $row['idTTt']]);
        }

        return ['langkah' => self::urutkan($langkah), 'sesuai' => $sesuai];
    }

    private static function langkahHapus(array $kamar, string $judul, string $sebab, array $data): array
    {
        if ($kamar['terpakaiTercatat'] > 0) {
            return self::langkah('lewati', $judul, "{$sebab} Masih ada {$kamar['terpakaiTercatat']} pasien dirawat — tidak dihapus.");
        }
        if ($kamar['dipakai90Hari'] > 0) {
            return self::langkah('lewati', $judul, "{$sebab} Dipakai {$kamar['dipakai90Hari']} kali 90 hari terakhir — tidak dihapus lewat sinkron; hapus manual di Data Terdaftar bila memang sudah tutup.");
        }

        return self::langkah('hapus', $judul, $sebab, $data);
    }

    private static function langkah(string $jenis, string $judul, string $rincian, array $data = [], ?bool $dicentang = null): array
    {
        $bolehDipilih = $jenis !== 'lewati';

        return [
            'jenis' => $jenis,
            'judul' => $judul,
            'rincian' => $rincian,
            'bolehDipilih' => $bolehDipilih,
            // hapus: tidak dicentang kecuali pemanggil menyatakan (duplikat milik yang masih aktif)
            'dicentang' => $bolehDipilih && ($dicentang ?? $jenis !== 'hapus'),
            'data' => $data,
        ];
    }

    private static function urutkan(array $langkah): array
    {
        $urutan = array_flip(['tambah', 'gantiKelas', 'perbarui', 'hapus', 'lewati']);
        usort($langkah, fn ($langkahA, $langkahB) => $urutan[$langkahA['jenis']] <=> $urutan[$langkahB['jenis']]);

        return $langkah;
    }
}
