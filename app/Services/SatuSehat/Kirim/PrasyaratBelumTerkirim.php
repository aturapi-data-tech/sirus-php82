<?php

namespace App\Services\SatuSehat\Kirim;

/**
 * Langkah yang menjadi syarat (Encounter, Resep untuk dispense) BELUM terkirim.
 *
 * Turunan \DomainException: dari tombol manual tetap "gagal data" seperti biasa (pesan menyuruh kirim
 * langkah sebelumnya). Bedanya di antrean: job MENUNDA lalu mencoba lagi, karena langkah syarat bisa
 * saja masih antre / sedang dikirim — urutan antar-job tidak dijamin saat antrean menumpuk (mis. Horizon
 * baru hidup: semua job tertunda jatuh tempo bersamaan). Kasus nyata PROD 2026-12-19: dispense RJ 720276
 * jalan sebelum MedicationRequest-nya selesai dan berhenti permanen.
 */
final class PrasyaratBelumTerkirim extends \DomainException
{
    public static function encounter(): self
    {
        return new self('Kirim Encounter terlebih dahulu.');
    }
}
