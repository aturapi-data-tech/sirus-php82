<?php

namespace App\Support\SatuSehat;

use App\Services\SatuSehat\Location\LayananLocationSatuSehat;
use App\Support\Kamar\TempatTidurKamar;
use Illuminate\Support\Facades\DB;

/**
 * Pemetaan dua arah master SIRUS ⇄ Location SATUSEHAT untuk tab SATUSEHAT Kamar & SATUSEHAT Poli (Master Kamar).
 * Acuan = master RS. Kamar & poli dipetakan BERSAMAAN dari satu tarikan Location, supaya Location milik poli
 * tak terbaca "tak tertaut" di tab kamar dan sebaliknya.
 *
 * Penautan per baris master (berurutan):
 *   1. UUID di master (room_uuid / poli_uuid) ada di tarikan → tertaut.
 *   2. Belum tertaut, ada Location ber-identifier milik baris ini → status `tautan` (cukup simpan UUID-nya).
 *      Beberapa Location berkode sama → yang AKTIF diutamakan.
 *      Kamar: `kamar-{room_id}`, juga room_id polos (bentuk lama) bila room_id tak sama dengan poli_id mana pun.
 *      Poli : poli_id polos.
 *   3. UUID ada tapi tak ditemukan → `putus`.   4. Tak ada apa-apa → `belum` (hanya baris aktif).
 * Status baris tertaut: `nonaktif` (Location inactive, master aktif), `tanpaMaster` (master nonaktif, Location
 * masih active), `beda` (nama / kelas / physicalType / identifier beda dengan isi seharusnya).
 * Location yang tak tertaut ke kamar maupun poli = `lain` (tampil di kedua tab, hanya bisa dinonaktifkan manual).
 */
class PemetaanLocationSatuSehat
{
    public const LABEL_STATUS = [
        'belum' => 'Belum terdaftar',
        'tautan' => 'Belum tertaut',
        'beda' => 'Isi beda',
        'nonaktif' => 'Location nonaktif',
        'tanpaMaster' => 'Nonaktif di RS',
        'putus' => 'UUID putus',
        'lain' => 'Tak tertaut',
    ];

    /** Status yang ikut dikerjakan Selaraskan Semua. `putus` & `lain` butuh keputusan manusia. */
    public const STATUS_SELARASKAN = ['belum', 'tautan', 'beda', 'nonaktif', 'tanpaMaster'];

    /**
     * @param  'kamar'|'poli' $jenis
     * @param  array<string, array> $locationList hasil LayananLocationSatuSehat::tarikSemua()
     * @return array<int, array{kunci: string, master: ?array, location: ?array, status: string, perbedaan: array, alasan: string}>
     */
    public static function susun(string $jenis, array $locationList): array
    {
        $kamarList = self::masterKamar();
        $poliList = self::masterPoli();
        $poliIdList = array_flip(array_column($poliList, 'kode'));

        // Satu kode bisa dipakai beberapa Location (mis. POLI ANAK lama nonaktif + baru aktif, keduanya kode 11):
        // simpan SEMUA id per kode, yang aktif di depan — penautan lewat kode mengambil yang aktif dulu.
        $perIdentifier = [];
        foreach ($locationList as $idLocation => $location) {
            if ($location['identifier'] !== '') {
                $perIdentifier[$location['identifier']][] = $idLocation;
            }
        }
        foreach ($perIdentifier as $identifier => $idList) {
            usort($idList, fn ($idKiri, $idKanan) => (int) $locationList[$idKanan]['aktif'] <=> (int) $locationList[$idKiri]['aktif']);
            $perIdentifier[$identifier] = $idList;
        }

        $diklaim = [];
        $barisKamar = self::tautkan($kamarList, $locationList, $perIdentifier, $diklaim,
            fn (array $kamar) => array_values(array_filter([
                LayananLocationSatuSehat::identifierKamar($kamar['kode']),
                isset($poliIdList[$kamar['kode']]) ? '' : $kamar['kode'],
            ])));
        $barisPoli = self::tautkan($poliList, $locationList, $perIdentifier, $diklaim,
            fn (array $poli) => [$poli['kode']]);

        $baris = $jenis === 'kamar' ? $barisKamar : $barisPoli;
        foreach ($locationList as $idLocation => $location) {
            if (!isset($diklaim[$idLocation])) {
                $baris[] = ['kunci' => '|' . $idLocation, 'master' => null, 'location' => $location, 'status' => 'lain', 'perbedaan' => [], 'alasan' => ''];
            }
        }

        return $baris;
    }

    private static function tautkan(array $masterList, array $locationList, array $perIdentifier, array &$diklaim, callable $identifierMilik): array
    {
        $baris = [];
        foreach ($masterList as $master) {
            $location = null;
            $status = '';
            if ($master['uuid'] !== '' && isset($locationList[$master['uuid']])) {
                $location = $locationList[$master['uuid']];
            } else {
                foreach ($identifierMilik($master) as $identifier) {
                    foreach ($perIdentifier[$identifier] ?? [] as $idLocation) {
                        if (!isset($diklaim[$idLocation])) {
                            $location = $locationList[$idLocation];
                            $status = 'tautan';
                            break 2;
                        }
                    }
                }
                if ($location === null) {
                    $status = $master['uuid'] !== '' ? 'putus' : 'belum';
                }
            }
            if ($location === null && $status === 'belum' && !$master['aktif']) {
                continue;
            }
            if ($location !== null) {
                $diklaim[$location['id']] = true;
            }

            $perbedaan = $location !== null ? self::perbedaan($master['isi'], $location) : [];
            if ($status === '') {
                $status = match (true) {
                    !$master['aktif'] && $location['aktif'] => 'tanpaMaster',
                    $master['aktif'] && !$location['aktif'] => 'nonaktif',
                    $perbedaan !== [] => 'beda',
                    default => '',
                };
            }

            $baris[] = [
                'kunci' => $master['kode'] . '|' . ($location['id'] ?? ''),
                'master' => $master,
                'location' => $location,
                'status' => $status,
                'perbedaan' => $perbedaan,
                'alasan' => self::alasanTakBisaDaftar($master),
            ];
        }

        return $baris;
    }

    /** Daftar perbedaan isi Location dengan isi seharusnya — juga isi pesan konfirmasi Samakan. */
    public static function perbedaan(array $isi, array $location): array
    {
        $perbedaan = [];
        if (mb_strtoupper($location['nama']) !== mb_strtoupper($isi['nama'])) {
            $perbedaan[] = 'nama "' . $location['nama'] . '" → "' . $isi['nama'] . '"';
        }
        if ($isi['kelasKode'] !== '' && ($location['kelasSistem'] !== $isi['kelasSistem'] || $location['kelasKode'] !== $isi['kelasKode'])) {
            $perbedaan[] = 'kelas ' . ($location['kelasKode'] !== '' ? LayananLocationSatuSehat::displayKelas($location['kelasSistem'], $location['kelasKode']) : 'kosong')
                . ' → ' . LayananLocationSatuSehat::displayKelas($isi['kelasSistem'], $isi['kelasKode']);
        }
        if ($location['physicalType'] !== 'ro') {
            $perbedaan[] = 'tipe fisik ' . ($location['physicalType'] !== '' ? $location['physicalType'] : 'kosong') . ' → ro (Room)';
        }
        if ($location['identifier'] !== $isi['identifier']) {
            $perbedaan[] = 'kode ' . ($location['identifier'] !== '' ? $location['identifier'] : 'kosong') . ' → ' . $isi['identifier'];
        }

        return $perbedaan;
    }

    public static function alasanTakBisaDaftar(array $master): string
    {
        return match (true) {
            !$master['aktif'] => 'Non aktif di RS',
            $master['isi']['nama'] === '' => 'Nama kosong',
            $master['isi']['kelasKode'] === '' => 'Pilih kelas SATUSEHAT dulu',
            default => '',
        };
    }

    /** Kamar master (aktif & nonaktif) dalam bentuk baris pemetaan. */
    public static function masterKamar(): array
    {
        $uuidPerKamar = DB::table('rsmst_rooms')->whereNotNull('room_uuid')->pluck('room_uuid', 'room_id')
            ->mapWithKeys(fn ($uuid, $roomId) => [trim((string) $roomId) => trim((string) $uuid)])->all();
        $kelasPilihanPerKamar = LayananLocationSatuSehat::kolomKelasAda()
            ? DB::table('rsmst_rooms')->whereNotNull('satusehat_kelas')->pluck('satusehat_kelas', 'room_id')
                ->mapWithKeys(fn ($kelas, $roomId) => [trim((string) $roomId) => trim((string) $kelas)])->all()
            : [];

        $kamarList = [];
        foreach (TempatTidurKamar::semuaKamar() as $roomId => $kamar) {
            $kelasPilihan = $kelasPilihanPerKamar[(string) $roomId] ?? '';
            $kamarList[] = [
                'kode' => (string) $roomId,
                'nama' => $kamar['namaKamar'],
                'grup' => $kamar['namaBangsal'],
                'kelasRs' => $kamar['namaKelas'],
                'aktif' => $kamar['aktif'],
                'uuid' => $uuidPerKamar[(string) $roomId] ?? '',
                'kapasitas' => $kamar['kapasitas'],
                'kelasPilihan' => $kelasPilihan,
                'kelasOtomatis' => LayananLocationSatuSehat::kodeKelasKamar($kamar['classId']),
                'isi' => LayananLocationSatuSehat::isiKamar((string) $roomId, $kamar['namaKamar'], $kamar['classId'], $kelasPilihan),
            ];
        }

        return $kamarList;
    }

    /** Poli master (tak punya status aktif → semua aktif). */
    public static function masterPoli(): array
    {
        $kolom = LayananLocationSatuSehat::kolomKelasAda() ? ['poli_id', 'poli_desc', 'poli_uuid', 'satusehat_kelas'] : ['poli_id', 'poli_desc', 'poli_uuid'];

        return DB::table('rsmst_polis')->select($kolom)->orderBy('poli_desc')->get()
            ->map(fn ($row) => [
                'kode' => trim((string) $row->poli_id),
                'nama' => trim((string) $row->poli_desc),
                'grup' => '',
                'kelasRs' => '',
                'aktif' => true,
                'uuid' => trim((string) ($row->poli_uuid ?? '')),
                'kapasitas' => null,
                'kelasPilihan' => trim((string) ($row->satusehat_kelas ?? '')),
                'kelasOtomatis' => LayananLocationSatuSehat::KELAS_POLI,
                'isi' => LayananLocationSatuSehat::isiPoli((string) $row->poli_id, (string) $row->poli_desc, (string) ($row->satusehat_kelas ?? '')),
            ])->all();
    }
}
