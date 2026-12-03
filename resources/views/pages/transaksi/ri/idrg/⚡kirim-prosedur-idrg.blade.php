<?php
// resources/views/pages/transaksi/ri/idrg/kirim-prosedur-idrg.blade.php
// Coder Editor + Set/Get Prosedur iDRG (ICD-9-CM 2010 IM, support multiplicity & setting).
// Manual hal. 26-27: format "86.22+3#86.22+2" = debridement 3x di operasi 1, 2x di operasi 2.

use Livewire\Component;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use App\Http\Traits\Txn\Ri\EmrRITrait;
use App\Http\Traits\IDRG\iDrgTrait;

new class extends Component {
    use EmrRITrait, iDrgTrait;

    public ?string $riHdrNo = null;

    // State (mirror dari $idrg di JSON DB) — supaya UI Livewire reactive.
    public array $coderProsedur = [];
    public array $idrgProsedurExpanded = [];
    public ?string $idrgProsedurString = null;
    public bool $idrgFinal = false;
    public bool $hasClaim = false;

    /* ===============================
     | LIFECYCLE
     =============================== */
    public function mount(?string $riHdrNo = null): void
    {
        $this->riHdrNo = $riHdrNo;
        $this->reloadState();
    }


    private function reloadState(): void
    {
        if (empty($this->riHdrNo)) {
            $this->coderProsedur = [];
            $this->idrgProsedurString = null;
            $this->idrgFinal = false;
            $this->hasClaim = false;
            return;
        }
        $data = $this->findDataRI($this->riHdrNo);
        if (empty($data)) {
            return;
        }
        $idrg = $data['idrg'] ?? [];

        // Auto-sync dari EMR pertama kali modal dibuka (idempotent, dipandu syncedAt flag).
        if (empty($idrg['coderProsedurSyncedAt']) && empty($idrg['coderProsedur']) && !empty($data['procedure'])) {
            $this->persistEmrSync();
            $data = $this->findDataRI($this->riHdrNo);
            $idrg = $data['idrg'] ?? [];
        }

        $this->coderProsedur = $idrg['coderProsedur'] ?? [];
        $this->idrgProsedurExpanded = $idrg['idrgProsedurExpanded'] ?? [];
        $this->idrgProsedurString = $idrg['idrgProsedurString'] ?? null;
        $this->idrgFinal = !empty($idrg['idrgFinal']);
        $this->hasClaim = !empty($idrg['nomorSep']);
    }

    private function persistEmrSync(): void
    {
        DB::transaction(function () {
            $this->lockRIRow($this->riHdrNo);
            $data = $this->findDataRI($this->riHdrNo);
            $emrProc = $data['procedure'] ?? [];
            $coder = [];
            foreach ($emrProc as $p) {
                $code = trim((string) ($p['procedureId'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $coder[] = [
                    'code' => $code,
                    'desc' => (string) ($p['procedureDesc'] ?? ''),
                    'multiplicity' => max(1, (int) ($p['multiplicity'] ?? 1)),
                    'settingGroup' => max(1, (int) ($p['settingGroup'] ?? 1)),
                    'validcode' => null,
                ];
            }
            $data['idrg']['coderProsedur'] = $coder;
            $data['idrg']['coderProsedurSyncedAt'] = Carbon::now()->format('Y-m-d H:i:s');
            $this->updateJsonRI($this->riHdrNo, $data);
        });
    }

    /* ===============================
     | EDITOR (CODER) — CRUD
     =============================== */

    #[On('lov.selected.riFormProsedurIdrgCoder')]
    #[Authorize('idrg.kirim')]
    public function onLov(string $target, array $payload): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        $code = trim((string) ($payload['icd9'] ?? $payload['proc_id'] ?? $payload['icdx'] ?? ''));
        $desc = (string) ($payload['proc_desc'] ?? $payload['description'] ?? $payload['icd9_desc'] ?? '');
        if ($code === '') {
            $this->dispatch('toast', type: 'error', message: 'Kode prosedur tidak valid.');
            return;
        }
        $this->add($code, $desc);
    }

    #[Authorize('idrg.kirim')]
    public function add(string $code, string $desc, int $multiplicity = 1, int $settingGroup = 1): void
    {
        if (empty($this->riHdrNo) || empty($code)) {
            return;
        }
        $multiplicity = max(1, $multiplicity);
        $settingGroup = max(1, $settingGroup);
        $this->mutate(function ($coder) use ($code, $desc, $multiplicity, $settingGroup) {
            $coder[] = [
                'code' => $code,
                'desc' => $desc,
                'multiplicity' => $multiplicity,
                'settingGroup' => $settingGroup,
                'validcode' => null,
            ];
            return $coder;
        });
    }

    #[Authorize('idrg.kirim')]
    public function remove(int $index): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        $this->mutate(function ($coder) use ($index) {
            if (isset($coder[$index])) {
                unset($coder[$index]);
            }
            return array_values($coder);
        });
    }

    /**
     * Persist hasil inline-edit mult/setting (wire:model) ke DB.
     * Pola sama dgn administrasi: wire:model tanpa modifier sync state lokal saja,
     * commit-to-DB terjadi saat action button di-klik. Tidak ada wire:change per blur
     * → tidak ada 2 message dari komponen yang sama dalam 1 batch
     * → tidak collide dengan partition interceptor child reactive (LOV).
     */
    private function persistCoder(): void
    {
        DB::transaction(function () {
            $this->lockRIRow($this->riHdrNo);
            $data = $this->findDataRI($this->riHdrNo);
            $sanitized = [];
            foreach ($this->coderProsedur as $c) {
                $code = trim((string) ($c['code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $sanitized[] = [
                    'code' => $code,
                    'desc' => (string) ($c['desc'] ?? ''),
                    'multiplicity' => max(1, (int) ($c['multiplicity'] ?? 1)),
                    'settingGroup' => max(1, (int) ($c['settingGroup'] ?? 1)),
                    'validcode' => $c['validcode'] ?? null,
                ];
            }
            $data['idrg']['coderProsedur'] = $sanitized;
            $this->updateJsonRI($this->riHdrNo, $data);
        });
        $this->coderProsedur = $this->findDataRI($this->riHdrNo)['idrg']['coderProsedur'] ?? [];
    }

    #[Authorize('idrg.kirim')]
    public function syncFromEmr(): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        $this->persistEmrSync();
        $this->reloadState();
        $this->dispatch('toast', type: 'success', message: 'Coder prosedur di-sync dari EMR.');
        $this->dispatch('idrg-section-changed-ri', riHdrNo: (string) $this->riHdrNo);
    }

    private function mutate(callable $fn): void
    {
        DB::transaction(function () use ($fn) {
            $this->lockRIRow($this->riHdrNo);
            $data = $this->findDataRI($this->riHdrNo);
            $coder = $data['idrg']['coderProsedur'] ?? [];
            $coder = $fn($coder);
            $data['idrg']['coderProsedur'] = $coder;
            $this->updateJsonRI($this->riHdrNo, $data);
        });
        $this->reloadState();
        $this->dispatch('idrg-section-changed-ri', riHdrNo: (string) $this->riHdrNo);
    }

    /* ===============================
     | API ACTIONS — Set / Get / Search
     =============================== */

    #[On('idrg-prosedur-ri.set')]
    #[Authorize('idrg.kirim')]
    public function set(string $riHdrNo, ?string $procedure = null): void
    {
        try {
            [$dataRI, $idrg] = $this->loadData($riHdrNo);
            $nomorSep = $idrg['nomorSep'] ?? null;
            if (empty($nomorSep)) {
                $this->dispatch('toast', type: 'error', message: 'Klaim belum dibuat.');
                return;
            }

            // Prioritas: coderProsedur (editor coder) → fallback EMR procedure[]
            if ($procedure === null || $procedure === '') {
                $coder = $idrg['coderProsedur'] ?? [];
                $procedure = !empty($coder)
                    ? $this->buildString($coder, 'code')
                    : $this->buildString($dataRI['procedure'] ?? [], 'procedureId');
                if (empty($procedure)) {
                    // Manual hal. 26: kirim "#" untuk hapus semua, "" malah berarti no-change.
                    $procedure = '#';
                }
            }

            $res = $this->setProsedurIdrg($nomorSep, $procedure)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Set Prosedur iDRG'));
                return;
            }

            $response = $res['response'] ?? [];
            $idrg['idrgProsedur'] = $response;
            $idrg['idrgProsedurString'] = $procedure;

            // Update validcode + simpan info tambahan dari expanded[] response
            // (validcode adalah property kode — same code = same validcode di setting manapun).
            // validInfo menyimpan SEMUA field selain code/validcode untuk diagnosis kenapa tidak valid
            // (mis. description, message, im_only, dst.) — ditampilkan sebagai tooltip di badge.
            $expanded = $response['expanded'] ?? $response['data']['expanded'] ?? [];
            if (!empty($idrg['coderProsedur']) && !empty($expanded)) {
                $byCode = collect($expanded)->keyBy('code');
                foreach ($idrg['coderProsedur'] as &$c) {
                    $code = $c['code'] ?? '';
                    if (isset($byCode[$code])) {
                        $item = $byCode[$code];
                        $c['validcode'] = (string) ($item['validcode'] ?? '');
                        // Field tambahan: simpan tanpa code/validcode (sisanya boleh dilihat di tooltip/debug)
                        $extra = $item;
                        unset($extra['code'], $extra['validcode']);
                        $c['validInfo'] = $extra;
                    }
                }
                unset($c);
            }
            // Simpan raw expanded ke idrg root juga, biar bisa di-debug walau coderProsedur tidak match
            $idrg['idrgProsedurExpanded'] = $expanded;

            $this->saveResult($riHdrNo, $idrg);
            $this->dispatch('toast', type: 'success', message: "Prosedur iDRG tersimpan: {$procedure}");
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Set prosedur iDRG gagal: ' . $e->getMessage());
        }
    }

    #[Authorize('idrg.kirim')]
    public function setForCurrent(): void
    {
        if (empty($this->riHdrNo)) {
            return;
        }
        // Commit nilai mult/setting hasil inline-edit (wire:model) sebelum kirim ke API
        $this->persistCoder();
        $this->set($this->riHdrNo);
    }

    /**
     * Build "code+mult#code+mult#code...". Group by settingGroup ascending, lalu join semua dengan '#'.
     * Manual hal. 26: setting beda = kode muncul lagi di string, multiplicity = "+N" di belakang kode.
     * $codeKey: 'code' utk coder array, 'procedureId' utk EMR procedure[] array.
     */
    private function buildString(array $items, string $codeKey): string
    {
        if (empty($items)) {
            return '';
        }
        $groups = [];
        foreach ($items as $i) {
            $code = trim((string) ($i[$codeKey] ?? ''));
            if ($code === '') {
                continue;
            }
            $mult = max(1, (int) ($i['multiplicity'] ?? 1));
            $groupKey = max(1, (int) ($i['settingGroup'] ?? 1));
            $token = $mult > 1 ? "{$code}+{$mult}" : $code;
            $groups[$groupKey][] = $token;
        }
        ksort($groups);
        $parts = [];
        foreach ($groups as $tokens) {
            $parts[] = implode('#', $tokens);
        }
        return implode('#', $parts);
    }

    #[On('idrg-prosedur-ri.get')]
    public function get(string $riHdrNo): void
    {
        try {
            [, $idrg] = $this->loadData($riHdrNo);
            $nomorSep = $idrg['nomorSep'] ?? null;
            if (empty($nomorSep)) {
                $this->dispatch('toast', type: 'error', message: 'Klaim belum dibuat.');
                return;
            }

            $res = $this->getProsedurIdrg($nomorSep)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Ambil Prosedur iDRG'));
                return;
            }

            $idrg['idrgProsedur'] = $res['response'] ?? [];
            $this->saveResult($riHdrNo, $idrg);
            $this->dispatch('idrg-prosedur-ri.loaded', $idrg['idrgProsedur']);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Get prosedur iDRG gagal: ' . $e->getMessage());
        }
    }

    #[On('idrg-prosedur-ri.search')]
    public function search(string $keyword): void
    {
        try {
            $res = $this->searchProsedurIdrg($keyword)->getOriginalContent();
            if (($res['metadata']['code'] ?? 0) != 200) {
                $this->dispatch('toast', type: 'error', message: self::describeEklaimError($res['metadata'] ?? [], 'Cari Prosedur di iDRG'));
                return;
            }
            $this->dispatch('idrg-prosedur-ri.search-result', $res['response']['data'] ?? []);
        } catch (\Throwable $e) {
            $this->dispatch('toast', type: 'error', message: 'Search prosedur iDRG gagal: ' . $e->getMessage());
        }
    }

    private function loadData(string $riHdrNo): array
    {
        $dataRI = $this->findDataRI($riHdrNo);
        if (empty($dataRI)) {
            throw new \RuntimeException('Data RJ tidak ditemukan.');
        }
        return [$dataRI, $dataRI['idrg'] ?? []];
    }

    private function saveResult(string $riHdrNo, array $idrg): void
    {
        DB::transaction(function () use ($riHdrNo, $idrg) {
            $this->lockRIRow($riHdrNo);
            $data = $this->findDataRI($riHdrNo);
            $data['idrg'] = $idrg;
            $this->updateJsonRI($riHdrNo, $data);
        });

        $this->dispatch('idrg-section-changed-ri', riHdrNo: (string) $riHdrNo);
    }
};
?>

<div class="p-4 space-y-3 bg-canvas border border-hairline shadow-sm rounded-xl dark:bg-gray-900 dark:border-gray-700">
    {{-- Header --}}
    <div class="flex items-start justify-between gap-3">
        <div class="flex items-center gap-3">
            <div
                class="flex items-center justify-center w-8 h-8 rounded-full {{ !empty($idrgProsedurString) ? 'bg-emerald-100 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400' : 'bg-surface-soft text-muted-soft dark:bg-gray-800 dark:text-gray-500' }}">
                <span class="text-sm font-bold">5</span>
            </div>
            <div>
                <div class="font-semibold text-ink dark:text-gray-100">Set Prosedur iDRG</div>
                <div class="text-sm text-muted dark:text-gray-400">
                    Mult = berapa kali kode prosedur diulang (notasi "+N").
                </div>
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
            <button type="button" wire:click="syncFromEmr" wire:loading.attr="disabled" @disabled($idrgFinal)
                class="px-3 py-1.5 text-sm font-medium text-body bg-surface-soft rounded-lg hover:bg-gray-200 disabled:opacity-50 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                <span wire:loading.remove wire:target="syncFromEmr">↻ Sync dari EMR</span>
                <span wire:loading wire:target="syncFromEmr"><x-loading />...</span>
            </button>
        </div>
    </div>

    {{-- LOV tambah --}}
    @if (!$idrgFinal)
        <div wire:key="lov-procedure-idrg-coder-{{ $riHdrNo ?? 'none' }}">
            <livewire:lov.procedure.lov-procedure label="Cari Prosedur (untuk klaim iDRG)"
                target="riFormProsedurIdrgCoder"
                wire:key="lov-procedure-idrg-coder-inner-{{ $riHdrNo ?? 'none' }}" />
        </div>
    @endif

    {{-- Tabel coder --}}
    @if (!empty($coderProsedur))
        <div class="overflow-x-auto border border-hairline rounded-lg dark:border-gray-700">
            <table class="w-full text-sm text-left">
                <thead class="text-muted bg-surface-soft dark:bg-gray-800 dark:text-gray-300">
                    <tr>
                        <th class="px-2 py-1.5 font-medium">Kode</th>
                        <th class="px-2 py-1.5 font-medium">Deskripsi</th>
                        <th class="px-2 py-1.5 font-medium text-center" title="Multiplicity: berapa kali kode prosedur ini diulang (+N)">Mult.</th>
                        <th class="px-2 py-1.5 font-medium text-center">Keterangan</th>
                        @if (!$idrgFinal)
                            <th class="px-2 py-1.5 w-8"></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-hairline-soft dark:divide-gray-700">
                    @foreach ($coderProsedur as $i => $p)
                        <tr wire:key="coder-proc-{{ $i }}-{{ $p['code'] ?? 'x' }}" class="bg-canvas dark:bg-gray-900">
                            <td class="px-2 py-1.5 font-mono font-semibold text-ink dark:text-gray-100">
                                {{ $p['code'] ?? '' }}</td>
                            <td class="px-2 py-1.5 text-body dark:text-gray-300">{{ $p['desc'] ?? '' }}</td>
                            <td class="px-2 py-1.5 text-center">
                                <x-text-input type="number" min="1"
                                    wire:model="coderProsedur.{{ $i }}.multiplicity"
                                    :disabled="$idrgFinal" class="w-16 text-sm text-center" />
                            </td>
                            <td class="px-2 py-1.5 text-center align-top">
                                @php
                                    $vc = $p['validcode'] ?? null;
                                    $info = $p['validInfo'] ?? [];
                                    $desc = (string) ($p['desc'] ?? '');

                                    // Deteksi suffix "(IM)" di deskripsi master — kode IM-extension lokal
                                    $hasImSuffix = (bool) preg_match('/\(IM\)\s*$/i', $desc);
                                    // Deteksi flag im_only dari respons API (kalau ada)
                                    $apiImFlag = false;
                                    foreach (['im_only', 'imOnly', 'im', 'is_im', 'imonly'] as $k) {
                                        if (!empty($info[$k]) && (string) $info[$k] !== '0') {
                                            $apiImFlag = true;
                                            break;
                                        }
                                    }
                                    $isIm = $hasImSuffix || $apiImFlag;

                                    // Pesan reason: prioritaskan field dari API, fallback ke heuristic
                                    $reasonApi = $info['description'] ?? $info['message'] ?? $info['validcode_message'] ?? $info['reason'] ?? '';
                                    $reasonFinal = $reasonApi !== ''
                                        ? $reasonApi
                                        : ($isIm
                                            ? 'Kode IM tidak dikenali e-klaim. Coba kode ICD-9-CM standar tanpa suffix IM.'
                                            : 'Kode tidak dikenali e-klaim (cek typo / kode retired).');

                                    // Field debug lain (kalau ada) — tampilkan inline biar transparan
                                    $extraPairs = [];
                                    foreach ($info as $k => $v) {
                                        if (in_array($k, ['description', 'message', 'validcode_message', 'reason'], true)) {
                                            continue;
                                        }
                                        if ($v === null || $v === '' || $v === [] || $v === '0' || $v === 0) {
                                            continue;
                                        }
                                        $extraPairs[] = "{$k}: " . (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
                                    }
                                    $fullJson = !empty($info) ? json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
                                @endphp
                                @if ($vc === '1')
                                    <x-badge variant="success">Valid</x-badge>
                                @elseif ($vc === '0')
                                    <div class="inline-flex flex-col items-start gap-0.5 text-left"
                                        @if ($fullJson) title="{{ $fullJson }}" @endif>
                                        <x-badge variant="danger">{{ $isIm ? 'Kode IM tidak diakui' : 'Tidak Valid' }}</x-badge>
                                        <span class="text-[10px] text-red-600 dark:text-red-400 leading-tight max-w-[220px]">{{ $reasonFinal }}</span>
                                        {{-- Detail metadata API (display/no/metadata) di-hide — info diagnostic, noise utk user. --}}
                                    </div>
                                @else
                                    <span class="text-muted-soft">-</span>
                                @endif
                            </td>
                            @if (!$idrgFinal)
                                <td class="px-2 py-1.5">
                                    <x-icon-button color="red" wire:click="remove({{ $i }})"
                                        wire:confirm="Hapus prosedur {{ $p['code'] ?? '' }} dari coder?">
                                        <span class="text-base font-bold leading-none">×</span>
                                    </x-icon-button>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="py-2 text-sm text-center text-muted-soft dark:text-gray-500">
            Belum ada prosedur coder. Tambah via LOV atau klik "Sync dari EMR" (boleh kosong jika tidak ada tindakan).
        </p>
    @endif

    {{-- Response string yang terkirim --}}
    @if (!empty($idrgProsedurString))
        <div class="px-2 py-1.5 text-sm font-mono text-muted bg-surface-soft rounded dark:bg-gray-800 dark:text-gray-400">
            <span class="text-muted">Terkirim:</span> {{ $idrgProsedurString }}
        </div>
    @endif

    {{-- Debug: raw expanded[] dari respons API — buat tau persis field apa saja yang dikirim e-klaim --}}
    @if (!empty($idrgProsedurExpanded))
        <details class="px-2 py-1 text-sm border border-hairline rounded dark:border-gray-700">
            <summary class="text-muted cursor-pointer hover:text-body dark:hover:text-gray-300">[debug] raw expanded[] response</summary>
            <pre class="p-2 mt-1 overflow-x-auto text-[10px] leading-tight bg-surface-soft rounded dark:bg-gray-900">{{ json_encode($idrgProsedurExpanded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
        </details>
    @endif
</div>
