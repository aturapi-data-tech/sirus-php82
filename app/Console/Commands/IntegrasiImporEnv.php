<?php

namespace App\Console\Commands;

use App\Support\Integrasi\KatalogIntegrasi;
use App\Support\Integrasi\PengaturanIntegrasi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Pindahkan pengaturan aplikasi luar dari .env ke tabel RSMST_INTEGRASIS (sekali jalan, saat beralih ke layar
 * Sistem → Pengaturan Integrasi). Hanya variabel .env yang TERISI yang disalin; rahasia dienkripsi APP_KEY.
 * Nilai rahasia tak pernah dicetak. Baris yang sudah ada di tabel dilewati kecuali --timpa.
 *
 *   php artisan integrasi:impor-env --kering   # tampilkan saja apa yang akan disalin
 *   php artisan integrasi:impor-env            # salin
 *   php artisan integrasi:impor-env --timpa    # timpa baris yang sudah diatur dari layar
 *
 * Sesudahnya variabel itu boleh dihapus dari .env (daftar nama dicetak di akhir) — tapi tak wajib: selama
 * barisnya ada di tabel, nilai .env diabaikan.
 *
 * env() di sini disengaja: yang dibaca memang isi file .env, bukan config yang sudah ditimpa tabel.
 * Bila `config:cache` aktif env() selalu null → perintah menolak jalan (lihat handle()).
 */
class IntegrasiImporEnv extends Command
{
    protected $signature = 'integrasi:impor-env {--kering : Jangan simpan, tampilkan saja} {--timpa : Timpa baris yang sudah ada di tabel}';

    protected $description = 'Salin pengaturan aplikasi luar (BPJS, SATUSEHAT, iDRG, SIRS, ...) dari .env ke tabel RSMST_INTEGRASIS';

    public function handle(): int
    {
        if (app()->configurationIsCached()) {
            $this->error('Config sedang di-cache (env() tak terbaca). Jalankan php artisan config:clear dulu, lalu config:cache lagi sesudahnya.');

            return self::FAILURE;
        }
        if (!PengaturanIntegrasi::tabelTersedia()) {
            $this->error('Tabel RSMST_INTEGRASIS belum ada — jalankan database/sql/2026_12_06_create_rsmst_integrasis.sql dulu.');

            return self::FAILURE;
        }

        $sudahAda = DB::table(PengaturanIntegrasi::TABEL)->pluck('kunci')->flip();
        $disalin = $dilewati = $gagal = 0;
        $boleh = [];

        foreach (KatalogIntegrasi::kolom() as $kunci => $def) {
            $mentah = env($def['env']);
            if ($mentah === null || $mentah === '') {
                continue;   // tak diisi di .env → biarkan kosong / bawaan config
            }
            $nilai = match ($def['tipe']) {
                'bool' => filter_var($mentah, FILTER_VALIDATE_BOOL) ? '1' : '0',
                default => (string) $mentah,
            };
            $tampil = $def['tipe'] === 'rahasia' ? '(rahasia)' : $nilai;

            if (isset($sudahAda[$kunci]) && !$this->option('timpa')) {
                $this->line("  = {$def['env']} → sudah diatur di layar, dilewati");
                $dilewati++;
                $boleh[] = $def['env'];
                continue;
            }
            if ($this->option('kering')) {
                $this->line("  ~ {$def['env']} → {$kunci} = {$tampil}");
                continue;
            }
            try {
                PengaturanIntegrasi::simpan($kunci, $nilai, 'impor-env');
                $this->line("  + {$def['env']} → {$kunci}" . ($def['tipe'] === 'rahasia' ? ' (terenkripsi)' : ''));
                $disalin++;
                $boleh[] = $def['env'];
            } catch (InvalidArgumentException $e) {
                $this->warn("  ! {$def['env']}: {$e->getMessage()} — tidak disalin, tetap pakai .env");
                $gagal++;
            }
        }

        $this->newLine();
        $this->info(($this->option('kering') ? '[kering] ' : '') . "Disalin {$disalin}, sudah ada {$dilewati}, gagal {$gagal}.");
        if ($boleh !== [] && !$this->option('kering')) {
            $this->line('Variabel .env yang kini boleh dihapus (nilainya sudah di tabel):');
            $this->line('  ' . implode(' ', array_unique($boleh)));
        }

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
