<?php

namespace App\Services\SatuSehat\Location;

use App\Http\Traits\SATUSEHAT\LocationTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Location SATUSEHAT untuk master kamar (rawat inap) & master poli (rawat jalan) — SATU tempat untuk
 * menarik, mendaftarkan, dan memperbarui Location. Dipakai tab SATUSEHAT Kamar / Poli di Master Kamar,
 * detail kamar (Master Bangsal), dan form Master Poli, supaya isi Location selalu sama dari mana pun didaftarkan.
 *
 * Isi Location yang dikirim (uji staging 2026-12-20 & 21):
 *   - extension LocationServiceClass (WAJIB menurut halaman Location SATUSEHAT), valueCodeableConcept:
 *       kamar → locationServiceClass-Inpatient  1 · 2 · 3 · vip · vvip
 *       poli  → locationServiceClass-Outpatient reguler · eksekutif
 *       kamar KRIS → system SISTEM_KELAS_KRIS (tanpa /CodeSystem/…)  kris-a · kris-b · kris-c. HANYA untuk RS piloting
 *                    KRIS (draf sosialisasi Kemenkes Nov 2026) — karena itu tak pernah otomatis, selalu dipilih manual.
 *     Kode lain, atau kode KRIS dengan system locationServiceClass-Inpatient, ditolak RuleNumber 10163.
 *     Kelas bisa DIPILIH per kamar/poli di kolom `satusehat_kelas` (rsmst_rooms / rsmst_polis,
 *     docs/ddl-satusehat-kelas-location.sql); kosong = otomatis (kamar dari class_id, poli reguler).
 *   - physicalType `ro` (Room) — kamar dan poli. (Dulu kamar didaftarkan `bd`/Bed; Samakan membetulkannya.)
 *   - identifier `http://sys-ids.kemkes.go.id/location/{org}`:
 *       kamar → `kamar-{room_id}` · poli → `{poli_id}` (bentuk lama, 19 poli sudah terdaftar begitu).
 *     Awalan `kamar-` WAJIB: room_id 1 & 2 sama dengan poli_id 1 & 2 (Poli Umum / Gigi) — dengan nilai
 *     polos, pencarian identifier kamar 1 menemukan Location Poli Umum.
 *
 * Layanan TIDAK memanggil toast/dispatch: galat dilempar sebagai \RuntimeException berpesan ringkas.
 */
class LayananLocationSatuSehat
{
    use LocationTrait;

    public const URL_KELAS = 'https://fhir.kemkes.go.id/r4/StructureDefinition/LocationServiceClass';
    public const SISTEM_KELAS_RAWAT_INAP = 'http://terminology.kemkes.go.id/CodeSystem/locationServiceClass-Inpatient';
    public const SISTEM_KELAS_RAWAT_JALAN = 'http://terminology.kemkes.go.id/CodeSystem/locationServiceClass-Outpatient';

    /** System kode KRIS — sengaja BEDA dari SISTEM_KELAS_RAWAT_INAP. */
    public const SISTEM_KELAS_KRIS = 'http://terminology.kemkes.go.id';

    /** Kode kelas KRIS → display (hanya RS piloting KRIS). */
    public const KELAS_KRIS = ['kris-a' => 'KRIS A', 'kris-b' => 'KRIS B', 'kris-c' => 'KRIS C'];

    /** Semua kode kelas kamar yang bisa dipilih → display. System per kode: sistemKelasKamar(). */
    public const KELAS_RAWAT_INAP = ['1' => 'Kelas 1', '2' => 'Kelas 2', '3' => 'Kelas 3', 'vip' => 'Kelas VIP', 'vvip' => 'Kelas VVIP'] + self::KELAS_KRIS;

    /** Kode kelas rawat jalan yang diterima SATUSEHAT → display. */
    public const KELAS_RAWAT_JALAN = ['reguler' => 'Reguler', 'eksekutif' => 'Eksekutif'];

    /**
     * rsmst_class.class_id → kode kelas SATUSEHAT. class_id 1–5 baku dari Oracle Dev 6i
     * (KELAS SATU, KELAS DUA, KELAS TIGA, VIP, VVIP); 6–15 kosong → belum dipetakan.
     */
    public const KELAS_DARI_CLASS_ID = ['1' => '1', '2' => '2', '3' => '3', '4' => 'vip', '5' => 'vvip'];

    /** Semua poli dikirim reguler — belum ada poli eksekutif di master. */
    public const KELAS_POLI = 'reguler';

    public const AWALAN_IDENTIFIER_KAMAR = 'kamar-';

    private bool $sudahSiap = false;

    private function siapkan(): void
    {
        if ($this->sudahSiap) {
            return;
        }
        $this->initializeSatuSehat();
        if ((string) $this->organizationId === '') {
            throw new \RuntimeException('Organization ID SATUSEHAT belum diisi (Sistem → Pengaturan Integrasi).');
        }
        $this->sudahSiap = true;
    }

    public function sistemIdentifier(): string
    {
        $this->siapkan();

        return 'http://sys-ids.kemkes.go.id/location/' . $this->organizationId;
    }

    public static function identifierKamar(string $roomId): string
    {
        return self::AWALAN_IDENTIFIER_KAMAR . trim($roomId);
    }

    /**
     * Identifier lama (room_id polos) yang boleh ikut dicari saat mendaftarkan kamar: room_id itu sendiri,
     * KECUALI sama dengan salah satu poli_id (kamar 1/2 vs Poli Umum/Gigi) → ''.
     * RSMST_POLIS.POLI_ID kolom ANGKA: room_id berhuruf (1G, H5) dibandingkan langsung → ORA-01722,
     * padahal kode berhuruf memang tak mungkin sama dengan poli mana pun — jadi query hanya untuk room_id angka.
     */
    public static function identifierLamaKamar(string $roomId): string
    {
        $roomId = trim($roomId);
        if ($roomId === '' || !ctype_digit($roomId)) {
            return $roomId;
        }

        return DB::table('rsmst_polis')->where('poli_id', (int) $roomId)->exists() ? '' : $roomId;
    }

    public static function kodeKelasKamar(string $classId): string
    {
        return self::KELAS_DARI_CLASS_ID[trim($classId)] ?? '';
    }

    /** Kelas pilihan kamar bila sah (ada di KELAS_RAWAT_INAP), selain itu otomatis dari class_id. */
    public static function kelasKamar(string $classId, string $kelasPilihan = ''): string
    {
        $kelasPilihan = trim($kelasPilihan);

        return isset(self::KELAS_RAWAT_INAP[$kelasPilihan]) ? $kelasPilihan : self::kodeKelasKamar($classId);
    }

    /** System kode kelas kamar: KRIS punya system sendiri. */
    public static function sistemKelasKamar(string $kodeKelas): string
    {
        return isset(self::KELAS_KRIS[$kodeKelas]) ? self::SISTEM_KELAS_KRIS : self::SISTEM_KELAS_RAWAT_INAP;
    }

    /** Kelas pilihan poli bila sah (ada di KELAS_RAWAT_JALAN), selain itu reguler. */
    public static function kelasPoli(string $kelasPilihan = ''): string
    {
        $kelasPilihan = trim($kelasPilihan);

        return isset(self::KELAS_RAWAT_JALAN[$kelasPilihan]) ? $kelasPilihan : self::KELAS_POLI;
    }

    private static ?bool $kolomKelasAda = null;

    /**
     * Kolom satusehat_kelas sudah ada? Dicek sekali per proses — server yang belum menjalankan
     * docs/ddl-satusehat-kelas-location.sql tetap jalan (kelas otomatis), bukan ORA-00904.
     */
    public static function kolomKelasAda(): bool
    {
        return self::$kolomKelasAda ??= Schema::hasColumn('rsmst_rooms', 'satusehat_kelas') && Schema::hasColumn('rsmst_polis', 'satusehat_kelas');
    }

    /** Kelas pilihan tersimpan satu kamar/poli ('' = otomatis / kolom belum ada). */
    public static function kelasTersimpan(string $jenis, string $kode): string
    {
        if (!self::kolomKelasAda()) {
            return '';
        }
        $nilai = match ($jenis) {
            'kamar' => DB::table('rsmst_rooms')->where('room_id', $kode)->value('satusehat_kelas'),
            // POLI_ID kolom angka — kode bukan angka tak mungkin ada (dan memicu ORA-01722).
            'poli' => ctype_digit(trim($kode)) ? DB::table('rsmst_polis')->where('poli_id', (int) trim($kode))->value('satusehat_kelas') : '',
            default => '',
        };

        return trim((string) $nilai);
    }

    /**
     * Isi Location yang SEHARUSNYA untuk satu kamar. Kelas kosong = kamar belum bisa didaftarkan.
     *
     * @return array{identifier: string, nama: string, deskripsi: string, kelasSistem: string, kelasKode: string}
     */
    public static function isiKamar(string $roomId, string $namaKamar, string $classId, string $kelasPilihan = ''): array
    {
        $kodeKelas = self::kelasKamar($classId, $kelasPilihan);

        return [
            'identifier' => self::identifierKamar($roomId),
            'nama' => trim($namaKamar),
            'deskripsi' => 'Kamar Rawat Inap ' . trim($namaKamar),
            'kelasSistem' => self::sistemKelasKamar($kodeKelas),
            'kelasKode' => $kodeKelas,
        ];
    }

    /** @return array{identifier: string, nama: string, deskripsi: string, kelasSistem: string, kelasKode: string} */
    public static function isiPoli(string $poliId, string $namaPoli, string $kelasPilihan = ''): array
    {
        return [
            'identifier' => trim($poliId),
            'nama' => trim($namaPoli),
            'deskripsi' => 'Poli ' . trim($namaPoli),
            'kelasSistem' => self::SISTEM_KELAS_RAWAT_JALAN,
            'kelasKode' => self::kelasPoli($kelasPilihan),
        ];
    }

    public static function displayKelas(string $sistem, string $kode): string
    {
        return match ($sistem) {
            self::SISTEM_KELAS_RAWAT_INAP => self::KELAS_RAWAT_INAP[$kode] ?? $kode,
            self::SISTEM_KELAS_KRIS => self::KELAS_KRIS[$kode] ?? $kode,
            self::SISTEM_KELAS_RAWAT_JALAN => self::KELAS_RAWAT_JALAN[$kode] ?? $kode,
            default => $kode,
        };
    }

    /**
     * Tarik semua Location milik organisasi RS (GET Location?organization=…, ikuti link "next").
     *
     * @return array<string, array{id: string, nama: string, aktif: bool, identifier: string, physicalType: string, kelasSistem: string, kelasKode: string}>
     */
    public function tarikSemua(): array
    {
        $this->siapkan();
        $sistemIdentifier = $this->sistemIdentifier();
        $endpoint = 'Location?organization=' . rawurlencode((string) $this->organizationId);
        $semua = [];

        for ($halaman = 0; $endpoint !== null && $halaman < 30; $halaman++) {
            $bundle = $this->makeRequest('get', $endpoint);
            foreach ($bundle['entry'] ?? [] as $entry) {
                $location = $entry['resource'] ?? [];
                $idLocation = (string) ($location['id'] ?? '');
                if ($idLocation === '' || isset($semua[$idLocation])) {
                    continue;
                }
                $semua[$idLocation] = $this->ringkas($location, $sistemIdentifier);
            }

            // Halaman berikutnya: link "next" berupa URL penuh → jadikan endpoint relatif base URL.
            $endpoint = null;
            foreach ($bundle['link'] ?? [] as $link) {
                if (($link['relation'] ?? '') === 'next' && !empty($link['url'])) {
                    $url = (string) $link['url'];
                    $endpoint = str_starts_with($url, (string) $this->baseUrl) ? substr($url, strlen((string) $this->baseUrl)) : null;
                }
            }
        }

        return $semua;
    }

    private function ringkas(array $location, string $sistemIdentifier): array
    {
        $identifier = '';
        foreach ($location['identifier'] ?? [] as $isiIdentifier) {
            if (($isiIdentifier['system'] ?? '') === $sistemIdentifier) {
                $identifier = trim((string) ($isiIdentifier['value'] ?? ''));
                break;
            }
        }
        $kelas = [];
        foreach ($location['extension'] ?? [] as $extension) {
            if (($extension['url'] ?? '') === self::URL_KELAS) {
                $kelas = $extension['valueCodeableConcept']['coding'][0] ?? [];
                break;
            }
        }

        return [
            'id' => (string) ($location['id'] ?? ''),
            'nama' => trim((string) ($location['name'] ?? '')),
            'aktif' => ($location['status'] ?? 'active') === 'active',
            'identifier' => $identifier,
            'physicalType' => (string) ($location['physicalType']['coding'][0]['code'] ?? ''),
            'kelasSistem' => (string) ($kelas['system'] ?? ''),
            'kelasKode' => (string) ($kelas['code'] ?? ''),
        ];
    }

    /**
     * Daftarkan Location. Idempoten: cari dulu lewat identifier; ada → id itu dipakai (isinya disamakan
     * bila beda), belum ada → POST. Untuk kamar, identifier lama tanpa awalan ikut dicari hanya bila
     * $identifierLama diisi (pemanggil memastikan tak bentrok dengan poli).
     *
     * @param  array{identifier: string, nama: string, deskripsi: string, kelasSistem: string, kelasKode: string} $isi
     * @return array{id: string, ditemukan: bool}
     */
    public function daftarkan(array $isi, string $identifierLama = ''): array
    {
        $this->periksaIsi($isi);
        $this->siapkan();

        $idDitemukan = $this->cariLewatIdentifier($isi['identifier']);
        if ($idDitemukan === '' && $identifierLama !== '') {
            $idDitemukan = $this->cariLewatIdentifier($identifierLama);
        }
        if ($idDitemukan !== '') {
            $this->samakan($idDitemukan, $isi);

            return ['id' => $idDitemukan, 'ditemukan' => true];
        }

        $respons = $this->makeRequest('post', 'Location', $this->payloadBaru($isi));
        $idBaru = (string) ($respons['id'] ?? '');
        if ($idBaru === '') {
            throw new \RuntimeException('SATUSEHAT tidak mengembalikan id Location.');
        }

        return ['id' => $idBaru, 'ditemukan' => false];
    }

    private function cariLewatIdentifier(string $nilai): string
    {
        if (trim($nilai) === '') {
            return '';
        }
        $pencarian = $this->searchLocation(['identifier' => $this->sistemIdentifier() . '|' . trim($nilai)]);

        // Kode bisa dipakai beberapa Location (yang lama sudah dinonaktifkan) → utamakan yang aktif.
        $locationList = collect($pencarian['entry'] ?? [])->pluck('resource')->filter(fn ($location) => !empty($location['id']));
        $location = $locationList->first(fn ($location) => ($location['status'] ?? 'active') === 'active') ?? $locationList->first();

        return (string) ($location['id'] ?? '');
    }

    /** Samakan isi Location yang sudah ada (nama, deskripsi, identifier, physicalType, kelas). UUID tetap. */
    public function samakan(string $idLocation, array $isi): void
    {
        $this->periksaIsi($isi);
        $sistemIdentifier = $this->sistemIdentifier();
        $this->perbarui($idLocation, function (array $location) use ($isi, $sistemIdentifier) {
            $location['name'] = $isi['nama'];
            $location['description'] = $isi['deskripsi'];
            $location['physicalType'] = $this->physicalTypeRuang();
            $identifierLain = array_values(array_filter($location['identifier'] ?? [], fn ($isiIdentifier) => ($isiIdentifier['system'] ?? '') !== $sistemIdentifier));
            $location['identifier'] = array_merge([$this->identifierResmi($isi['identifier'])], $identifierLain);
            $extensionLain = array_values(array_filter($location['extension'] ?? [], fn ($extension) => ($extension['url'] ?? '') !== self::URL_KELAS));
            $location['extension'] = array_merge([$this->extensionKelas($isi)], $extensionLain);

            return $location;
        });
    }

    public function ubahStatus(string $idLocation, bool $aktif): void
    {
        $this->perbarui($idLocation, fn (array $location) => ['status' => $aktif ? 'active' : 'inactive'] + $location);
    }

    /**
     * GET Location lalu PUT resource UTUH hasil $ubah — PUT sebagian ({id,status} saja) menghapus
     * nama/identifier/physicalType dll. di SATUSEHAT. meta dibuang (versionId diatur server).
     */
    private function perbarui(string $idLocation, callable $ubah): void
    {
        $this->siapkan();
        if (trim($idLocation) === '') {
            throw new \RuntimeException('Id Location kosong.');
        }
        $location = $this->makeRequest('get', 'Location/' . rawurlencode($idLocation));
        if (($location['resourceType'] ?? '') !== 'Location') {
            throw new \RuntimeException("Location {$idLocation} tidak ditemukan di SATUSEHAT.");
        }
        unset($location['meta']);
        $hasil = $this->makeRequest('put', 'Location/' . rawurlencode($idLocation), $ubah($location));
        if (($hasil['resourceType'] ?? '') === 'OperationOutcome') {
            throw new \RuntimeException((string) ($hasil['issue'][0]['details']['text'] ?? ($hasil['issue'][0]['diagnostics'] ?? 'ditolak SATUSEHAT')));
        }
    }

    private function periksaIsi(array $isi): void
    {
        if (trim((string) ($isi['nama'] ?? '')) === '') {
            throw new \RuntimeException('Nama kosong — isi nama di master dulu.');
        }
        if (trim((string) ($isi['identifier'] ?? '')) === '') {
            throw new \RuntimeException('Kode master kosong.');
        }
        if (trim((string) ($isi['kelasKode'] ?? '')) === '') {
            throw new \RuntimeException('Kelas belum dipetakan ke kelas SATUSEHAT.');
        }
    }

    private function payloadBaru(array $isi): array
    {
        return [
            'resourceType' => 'Location',
            'identifier' => [$this->identifierResmi($isi['identifier'])],
            'status' => 'active',
            'name' => $isi['nama'],
            'description' => $isi['deskripsi'],
            'mode' => 'instance',
            'physicalType' => $this->physicalTypeRuang(),
            'managingOrganization' => ['reference' => 'Organization/' . $this->organizationId],
            'extension' => [$this->extensionKelas($isi)],
        ];
    }

    private function identifierResmi(string $nilai): array
    {
        return ['use' => 'official', 'system' => $this->sistemIdentifier(), 'value' => trim($nilai)];
    }

    private function physicalTypeRuang(): array
    {
        return ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/location-physical-type', 'code' => 'ro', 'display' => 'Room']]];
    }

    private function extensionKelas(array $isi): array
    {
        return [
            'url' => self::URL_KELAS,
            'valueCodeableConcept' => ['coding' => [[
                'system' => $isi['kelasSistem'],
                'code' => $isi['kelasKode'],
                'display' => self::displayKelas($isi['kelasSistem'], $isi['kelasKode']),
            ]]],
        ];
    }

    public function ringkasError(\Throwable $error): string
    {
        return $error instanceof \RuntimeException && !str_contains($error->getMessage(), '{')
            ? $error->getMessage()
            : $this->ringkasErrorSatuSehat($error);
    }
}
