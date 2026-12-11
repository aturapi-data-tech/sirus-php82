<?php

namespace App\Support\Casemix;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unduhan CSV siap-Excel untuk daftar Casemix (BOM UTF-8 + pemisah ';', pola rekap kronis & piutang pasien).
 * Teks bebas (diagnosa, nama) yang diawali = + - @ diberi spasi di depan supaya Excel tidak
 * membacanya sebagai rumus; baris baru di dalam teks dijadikan spasi.
 */
final class UnduhCsv
{
    /** @param iterable<array<int, mixed>> $rows boleh generator — ditulis row demi row */
    public static function kirim(string $namaBerkas, array $kepala, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($kepala, $rows) {
            $keluaran = fopen('php://output', 'w');
            fwrite($keluaran, "\xEF\xBB\xBF"); // tanpa BOM Excel membaca sebagai ANSI
            fputcsv($keluaran, $kepala, ';');
            foreach ($rows as $row) {
                fputcsv($keluaran, array_map(self::rapikan(...), $row), ';');
            }
            fclose($keluaran);
        }, $namaBerkas, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function rapikan(mixed $nilai): mixed
    {
        if (!is_string($nilai)) {
            return $nilai;
        }
        $teks = trim(preg_replace('/\s+/u', ' ', $nilai) ?? $nilai);
        if ($teks === '-') {
            return '';
        }
        return preg_match('/^[=+\-@]/', $teks) ? ' ' . $teks : $teks;
    }
}
