{{-- Jejak langkah Kirim terakhir + hasil Cek di BPJS (daftar obat yang tersimpan di BPJS). --}}
                            {{-- Jejak Kirim terakhir --}}
                            @if (!empty($langkahKirim))
                                <ul class="p-3 space-y-1 text-sm border rounded-lg border-hairline dark:border-gray-700">
                                    @foreach ($langkahKirim as $langkah)
                                        <li @class(['text-success' => $langkah['ok'], 'text-error' => !$langkah['ok']])>{{ $langkah['ok'] ? '✓' : '✗' }} {{ $langkah['teks'] }}</li>
                                    @endforeach
                                </ul>
                            @endif

                            {{-- Hasil Cek di BPJS --}}
                            @if ($pesanHasilBpjs !== '')
                                <div class="p-3 space-y-2 border rounded-lg border-hairline dark:border-gray-700">
                                    <p @class(['text-sm', 'text-error' => $hasilBpjsGagal, 'text-success' => !$hasilBpjsGagal])>{{ $pesanHasilBpjs }}</p>
                                    @if (!empty($daftarObatBpjs))
                                        <table class="w-full text-sm">
                                            <thead><tr class="text-xs font-semibold text-left uppercase text-muted">
                                                @foreach (array_keys($daftarObatBpjs[0]) as $namaKolomBpjs)<th class="px-2 py-1">{{ $namaKolomBpjs }}</th>@endforeach
                                            </tr></thead>
                                            <tbody class="divide-y divide-hairline dark:divide-gray-700">
                                                @foreach ($daftarObatBpjs as $rowBpjs)
                                                    <tr>@foreach ($rowBpjs as $nilaiKolomBpjs)<td class="px-2 py-1">{{ is_scalar($nilaiKolomBpjs) ? $nilaiKolomBpjs : json_encode($nilaiKolomBpjs) }}</td>@endforeach</tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    @endif
                                </div>
                            @endif
