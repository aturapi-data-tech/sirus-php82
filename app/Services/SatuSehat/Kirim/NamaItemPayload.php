<?php

namespace App\Services\SatuSehat\Kirim;

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Nama singkat item dari payload FHIR yang ditolak — "Ceftriaxone 1 g (20/12 08:00)" — supaya pesan gagal menyebut
 * baris EMR mana yang bermasalah. Hanya nama kode & waktu; narasi klinis (SOAP, terapi) sengaja tidak diambil.
 */
final class NamaItemPayload
{
    private const KUNCI_WAKTU = ['effectiveDateTime', 'effectivePeriod.start', 'performedDateTime', 'whenHandedOver', 'occurrenceDateTime', 'authoredOn', 'recordedDate', 'date', 'created'];

    /** Obat: nama ada di Medication yang di-contained, bukan di resource-nya sendiri. */
    private const KUNCI_NAMA = ['contained.0.code.coding.0.display', 'contained.0.code.text', 'medicationReference.display',
        'medicationCodeableConcept.coding.0.display', 'code.text', 'code.coding.0.display', 'type.coding.0.display', 'title'];

    /** '' bila payload tak punya nama maupun waktu (mis. Encounter — judul langkah sudah cukup). */
    public static function dari(array $payload): string
    {
        // Encounter & Episode hanya satu per kunjungan → judul langkah sudah menyebutnya.
        if (in_array($payload['resourceType'] ?? '', ['Encounter', 'EpisodeOfCare'], true)) {
            return '';
        }
        $nama = Str::limit(self::teksPertama($payload, self::KUNCI_NAMA), 60);
        $waktu = self::waktuLokal(self::teksPertama($payload, self::KUNCI_WAKTU));
        if ($nama === '') {
            return $waktu;
        }

        return $waktu === '' ? $nama : "{$nama} ({$waktu})";
    }

    /** @param  list<string>  $kunciList */
    private static function teksPertama(array $payload, array $kunciList): string
    {
        foreach ($kunciList as $kunciPayload) {
            $nilaiPayload = data_get($payload, $kunciPayload);
            if (is_string($nilaiPayload) && trim($nilaiPayload) !== '') {
                return trim($nilaiPayload);
            }
        }

        return '';
    }

    /** Payload sudah UTC → dikembalikan ke jam setempat, sama dengan yang tertulis di EMR. */
    private static function waktuLokal(string $waktuIso): string
    {
        if ($waktuIso === '') {
            return '';
        }
        try {
            return Carbon::parse($waktuIso)->setTimezone(config('app.timezone'))->format(strlen($waktuIso) > 10 ? 'd/m H:i' : 'd/m');
        } catch (\Throwable) {
            return '';
        }
    }
}
