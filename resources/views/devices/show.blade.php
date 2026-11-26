<x-app-layout>
    @php
        $latestReading = $chartLama->last();
        $isOnline = false;
        if ($latestReading && $latestReading->reading_time) {
            $diffMinutes = \Carbon\Carbon::parse($latestReading->reading_time)->diffInMinutes(now());
            $isOnline = $diffMinutes <= 15;
        }

        $latestSync = $latestReading?->reading_time ? \Carbon\Carbon::parse($latestReading->reading_time)->format('d M Y H:i:s') : '--';
        $rowCount = $combinedReadings->total();
        $pageFirstItem = $combinedReadings->firstItem() ?? 0;
        $pageLastItem = $combinedReadings->lastItem() ?? 0;

        $formatMetric = function ($value, $decimals = 1, $suffix = '') {
            if ($value === null) {
                return '--';
            }
            $formatted = number_format((float) $value, $decimals);
            $formatted = rtrim(rtrim($formatted, '0'), '.');
            return $formatted . $suffix;
        };

        $resolveRiskTone = function ($risk) {
            if ($risk === null) {
                return [
                    'label' => __('ui.risk_not_assessed'),
                    'class' => 'bg-slate-100 text-slate-700 border-slate-200',
                    'score' => '--',
                ];
            }
            $score = number_format((float) $risk * 100, 0) . '%';
            if ($risk >= 0.7) {
                return [
                    'label' => __('ui.risk_critical'),
                    'class' => 'bg-red-50 text-red-700 border-red-200',
                    'score' => $score,
                ];
            }
            if ($risk >= 0.35) {
                return [
                    'label' => __('ui.risk_warning'),
                    'class' => 'bg-amber-50 text-amber-700 border-amber-200',
                    'score' => $score,
                ];
            }
            return [
                'label' => __('ui.risk_optimal'),
                'class' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                'score' => $score,
            ];
        };

        // Format waktu label grafik berdasarkan periode
        $labelDateFormat = match($period) {
            '1h' => 'H:i:s',
            '24h', 'daily' => 'H:i',
            '7d', 'weekly', '30d', 'monthly' => 'd M H:i',
            default => 'd M H:i',
        };
    @endphp

    <div class="py-8 bg-slate-50 min-h-screen">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">

            {{-- 1. Top Bar / Breadcrumb & Action Buttons --}}
            <div class="flex flex-wrap items-center justify-between gap-4">
                <a href="{{ route('devices.index') }}"
                   class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-sm font-semibold text-slate-700 bg-white hover:bg-slate-100 border border-slate-200 shadow-sm transition">
                    <i class="fa-solid fa-arrow-left"></i>
                    <span>{{ __('ui.my_devices') }}</span>
                </a>

                <div class="flex items-center gap-2">
                    <a href="{{ route('devices.edit', $device->id) }}"
                       class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-semibold text-amber-800 bg-amber-50 hover:bg-amber-100 border border-amber-200 shadow-sm transition">
                        <i class="fa-solid fa-pen-to-square"></i>
                        <span>{{ __('ui.edit_device') }}</span>
                    </a>

                    <form action="{{ route('devices.destroy', $device->id) }}" method="POST" onsubmit="return confirm('{{ __('ui.confirm_delete') }}')" class="inline">
                        @csrf
                        @method('DELETE')
                        <button type="submit"
                                class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-semibold text-red-800 bg-red-50 hover:bg-red-100 border border-red-200 shadow-sm transition">
                            <i class="fa-solid fa-trash-can"></i>
                            <span>{{ __('ui.delete') }}</span>
                        </button>
                    </form>
                </div>
            </div>

            {{-- Alert Success Flash --}}
            @if (session('success'))
                <div class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm flex items-center gap-3 shadow-sm">
                    <i class="fa-solid fa-circle-check text-emerald-600 text-lg"></i>
                    <span class="font-medium">{{ session('success') }}</span>
                </div>
            @endif

            {{-- 2. Device Identity Header Card --}}
            <div class="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-6">
                    <div class="space-y-3">
                        <div class="flex flex-wrap items-center gap-3">
                            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                                {{ $device->name }}
                            </h1>
                            @if ($isOnline)
                                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                                    ONLINE
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-slate-100 text-slate-600 border border-slate-200">
                                    <span class="w-2 h-2 rounded-full bg-slate-400"></span>
                                    OFFLINE
                                </span>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-4 text-sm text-slate-600">
                            {{-- Device Code with 1-click copy --}}
                            <div class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-slate-100 border border-slate-200 font-mono text-xs text-slate-800">
                                <i class="fa-solid fa-microchip text-slate-500"></i>
                                <span id="deviceCodeText">{{ $device->device_code }}</span>
                                <button type="button" onclick="copyDeviceCode()" class="text-blue-600 hover:text-blue-800 ml-1 font-sans text-xs underline" title="Salin Kode Perangkat">
                                    <i class="fa-regular fa-copy"></i> <span id="copyBtnText">Salin</span>
                                </button>
                            </div>

                            @if ($device->location)
                                <span class="inline-flex items-center gap-1.5">
                                    <i class="fa-solid fa-location-dot text-slate-400"></i>
                                    <span>{{ $device->location }}</span>
                                </span>
                            @endif

                            <span class="inline-flex items-center gap-1.5">
                                <i class="fa-regular fa-clock text-slate-400"></i>
                                <span>Sinkron: {{ $latestSync }}</span>
                            </span>
                        </div>

                        @if ($device->description)
                            <p class="text-sm text-slate-500 leading-relaxed max-w-3xl pt-1">
                                {{ $device->description }}
                            </p>
                        @endif
                    </div>

                    {{-- Quick Stats Pills --}}
                    <div class="flex sm:flex-col items-end gap-2 text-right">
                        <div class="px-4 py-2 rounded-2xl bg-gradient-to-br from-blue-50 to-indigo-50 border border-blue-100 text-right">
                            <span class="block text-xs uppercase tracking-wider font-bold text-blue-600">Total Data Log</span>
                            <strong class="text-lg font-black text-slate-800">{{ number_format($rowCount, 0, ',', '.') }}</strong>
                        </div>
                    </div>
                </div>
            </div>

            {{-- 3. Alert / Threshold Warnings Panel --}}
            @if (count($notifications) > 0)
                <div class="bg-red-50/80 rounded-2xl p-5 border border-red-200 shadow-sm space-y-2">
                    <div class="flex items-center gap-2 text-red-800 font-bold text-sm">
                        <i class="fa-solid fa-triangle-exclamation text-red-600"></i>
                        <span>Peringatan Parameter Kualitas Air</span>
                    </div>
                    <ul class="space-y-1.5 pl-6 list-disc text-xs sm:text-sm text-red-700">
                        @foreach ($notifications as $note)
                            <li>{{ $note }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- 4. Trend Monitor & Period Selector (Request #1 & #2) --}}
            <div class="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-sm space-y-6">
                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-100 pb-5">
                    <div>
                        <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-blue-50 text-blue-700 border border-blue-100 mb-1">
                            <i class="fa-solid fa-chart-line"></i> {{ __('ui.trend_monitor') }}
                        </div>
                        <h2 class="text-xl sm:text-2xl font-black text-slate-900 tracking-tight">
                            {{ __('ui.trend_title') }}
                        </h2>
                        <p class="text-xs sm:text-sm text-slate-500">
                            Menampilkan tren sensor untuk <strong>{{ $periodLabel }}</strong> ({{ $chartLama->count() }} titik data).
                        </p>
                    </div>

                    {{-- Periode Selector Buttons (1 Jam, 1 Hari, 1 Minggu, 1 Bulan, Semua) --}}
                    <div class="inline-flex p-1 rounded-2xl bg-slate-100 border border-slate-200 gap-1 text-xs font-bold">
                        <a href="{{ route('devices.show', ['deviceId' => $device->id, 'period' => '1h']) }}"
                           class="px-3.5 py-2 rounded-xl transition {{ $period === '1h' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900 hover:bg-white/60' }}">
                            1 Jam
                        </a>
                        <a href="{{ route('devices.show', ['deviceId' => $device->id, 'period' => '24h']) }}"
                           class="px-3.5 py-2 rounded-xl transition {{ $period === '24h' || $period === 'daily' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900 hover:bg-white/60' }}">
                            1 Hari (24 Jam)
                        </a>
                        <a href="{{ route('devices.show', ['deviceId' => $device->id, 'period' => '7d']) }}"
                           class="px-3.5 py-2 rounded-xl transition {{ $period === '7d' || $period === 'weekly' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900 hover:bg-white/60' }}">
                            1 Minggu (7 Hari)
                        </a>
                        <a href="{{ route('devices.show', ['deviceId' => $device->id, 'period' => '30d']) }}"
                           class="px-3.5 py-2 rounded-xl transition {{ $period === '30d' || $period === 'monthly' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900 hover:bg-white/60' }}">
                            1 Bulan
                        </a>
                        <a href="{{ route('devices.show', ['deviceId' => $device->id, 'period' => 'all']) }}"
                           class="px-3.5 py-2 rounded-xl transition {{ $period === 'all' ? 'bg-blue-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900 hover:bg-white/60' }}">
                            Semua
                        </a>
                    </div>
                </div>

                @if (!$hasDataInPeriod && $period !== 'all')
                    <div class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs flex items-center gap-2">
                        <i class="fa-solid fa-circle-info text-amber-600"></i>
                        <span>Belum ada data sensor tercatat dalam <strong>{{ $periodLabel }}</strong>. Menampilkan data historis terakhir di bawah ini:</span>
                    </div>
                @endif

                {{-- 8 Metric Cards & Charts Grid --}}
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-5">

                    {{-- 1. Suhu Air --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-red-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-red-500"></span> Suhu Air
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-red-100 text-red-700 text-[10px]">20–30°C</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->water_temperature, 1) }} <span class="text-sm font-semibold text-slate-500">°C</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="tempChart"></canvas>
                        </div>
                    </div>

                    {{-- 2. pH --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-blue-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-blue-500"></span> Derajat Keasaman (pH)
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-blue-100 text-blue-700 text-[10px]">6.5–8.5</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->ph, 2) }}
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="phChart"></canvas>
                        </div>
                    </div>

                    {{-- 3. DO --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-emerald-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span> DO (Oksigen Terlarut)
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-700 text-[10px]">> 4 mg/L</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->dissolved_oxygen, 2) }} <span class="text-sm font-semibold text-slate-500">mg/L</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="doChart"></canvas>
                        </div>
                    </div>

                    {{-- 4. Turbidity --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-amber-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span> Kekeruhan (Turbidity)
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-amber-100 text-amber-700 text-[10px]">&lt; 5 NTU</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->turbidity_ntu, 1) }} <span class="text-sm font-semibold text-slate-500">NTU</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="turbidityChart"></canvas>
                        </div>
                    </div>

                    {{-- 5. EC --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-purple-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-purple-500"></span> Konduktivitas (EC)
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-purple-100 text-purple-700 text-[10px]">µS/cm</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->ec_s_m, 0) }} <span class="text-sm font-semibold text-slate-500">µS/cm</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="ecChart"></canvas>
                        </div>
                    </div>

                    {{-- 6. TDS Standalone --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-pink-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-pink-500"></span> TDS Standalone
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-pink-100 text-pink-700 text-[10px]">&lt; 500 ppm</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->tds_ppm, 0) }} <span class="text-sm font-semibold text-slate-500">ppm</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="tdsChart"></canvas>
                        </div>
                    </div>

                    {{-- 7. TDS EC Mod --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-cyan-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-cyan-500"></span> TDS dari Modul EC
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-cyan-100 text-cyan-700 text-[10px]">mg/L</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->tds_ec_mod, 0) }} <span class="text-sm font-semibold text-slate-500">mg/L</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="tdsEcModChart"></canvas>
                        </div>
                    </div>

                    {{-- 8. ORP --}}
                    <div class="bg-slate-50/70 rounded-2xl p-4 border border-slate-200/90 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between text-xs font-bold text-slate-500 mb-1">
                                <span class="flex items-center gap-1.5 text-slate-600">
                                    <span class="w-2.5 h-2.5 rounded-full bg-slate-500"></span> ORP (Redoks)
                                </span>
                                <span class="px-2 py-0.5 rounded-md bg-slate-200 text-slate-700 text-[10px]">100–500 mV</span>
                            </div>
                            <div class="text-2xl font-black text-slate-800 tracking-tight">
                                {{ $formatMetric($latestReading?->orp_mv, 0) }} <span class="text-sm font-semibold text-slate-500">mV</span>
                            </div>
                        </div>
                        <div class="h-32 mt-3">
                            <canvas id="orpChart"></canvas>
                        </div>
                    </div>

                </div>
            </div>

            {{-- 5. Sensor Readings Table Section (Request #2 & #3) --}}
            <div id="sensor-table" class="bg-white rounded-3xl p-6 sm:p-8 border border-slate-200/80 shadow-sm space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-100 pb-5">
                    <div>
                        <div class="inline-flex items-center gap-1.5 text-xs font-bold text-blue-600 uppercase tracking-wider mb-1">
                            <i class="fa-solid fa-table-list"></i> {{ __('ui.sensor_log') }}
                        </div>
                        <h3 class="text-xl font-bold text-slate-900 tracking-tight">
                            {{ __('ui.all_sensor_readings') }}
                        </h3>
                        <p class="text-xs sm:text-sm text-slate-500">
                            Menampilkan riwayat data untuk periode: <strong>{{ $periodLabel }}</strong>
                        </p>
                    </div>

                    {{-- Dropdown Filter Waktu yang berfungsi langsung --}}
                    <div class="flex items-center gap-2">
                        <label for="tablePeriodFilter" class="text-xs font-bold text-slate-600 whitespace-nowrap">
                            <i class="fa-solid fa-filter text-slate-400"></i> Filter Waktu:
                        </label>
                        <select id="tablePeriodFilter"
                                onchange="window.location.href = '{{ route('devices.show', $device->id) }}?period=' + this.value + '#sensor-table'"
                                class="text-xs font-semibold px-3 py-2 border border-slate-200 rounded-xl bg-slate-50 hover:bg-white text-slate-800 focus:ring-2 focus:ring-blue-500 focus:outline-none">
                            <option value="1h" {{ $period === '1h' ? 'selected' : '' }}>1 Jam Terakhir</option>
                            <option value="24h" {{ $period === '24h' || $period === 'daily' ? 'selected' : '' }}>1 Hari (24 Jam) Terakhir</option>
                            <option value="7d" {{ $period === '7d' || $period === 'weekly' ? 'selected' : '' }}>1 Minggu (7 Hari) Terakhir</option>
                            <option value="30d" {{ $period === '30d' || $period === 'monthly' ? 'selected' : '' }}>1 Bulan (30 Hari) Terakhir</option>
                            <option value="all" {{ $period === 'all' ? 'selected' : '' }}>Semua Waktu</option>
                        </select>
                    </div>
                </div>

                <div class="overflow-x-auto rounded-2xl border border-slate-200">
                    <table class="min-w-full text-xs sm:text-sm text-left divide-y divide-slate-200">
                        <thead class="bg-slate-50 text-slate-600 uppercase text-[11px] font-bold tracking-wider">
                            <tr>
                                <th class="px-4 py-3.5">Waktu</th>
                                <th class="px-3 py-3.5 text-center">Suhu (°C)</th>
                                <th class="px-3 py-3.5 text-center">pH</th>
                                <th class="px-3 py-3.5 text-center">DO (mg/L)</th>
                                <th class="px-3 py-3.5 text-center">Turbidity (NTU)</th>
                                <th class="px-3 py-3.5 text-center">EC (µS/cm)</th>
                                <th class="px-3 py-3.5 text-center">TDS (ppm)</th>
                                <th class="px-3 py-3.5 text-center">TDS Mod</th>
                                <th class="px-3 py-3.5 text-center">ORP (mV)</th>
                                <th class="px-3 py-3.5 text-center">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white font-medium">
                            @forelse ($combinedReadings as $reading)
                                @php
                                    $timeObj = $reading->reading_time ? \Carbon\Carbon::parse($reading->reading_time) : null;
                                    $riskTone = $resolveRiskTone($reading->risk_level);
                                @endphp
                                <tr class="hover:bg-blue-50/40 transition">
                                    <td class="px-4 py-3 whitespace-nowrap text-slate-800">
                                        <div class="font-bold">{{ $timeObj ? $timeObj->format('d M Y') : '--' }}</div>
                                        <div class="text-[11px] text-slate-500 font-mono">{{ $timeObj ? $timeObj->format('H:i:s') : '--' }}</div>
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->water_temperature, 1) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->ph, 2) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->dissolved_oxygen, 2) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->turbidity_ntu, 1) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->ec_s_m, 0) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->tds_ppm, 0) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->tds_ec_mod, 0) }}
                                    </td>
                                    <td class="px-3 py-3 text-center text-slate-700 font-semibold">
                                        {{ $formatMetric($reading->orp_mv, 0) }}
                                    </td>
                                    <td class="px-3 py-3 text-center">
                                        <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-bold border {{ $riskTone['class'] }}">
                                            {{ $riskTone['label'] }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="px-6 py-12 text-center text-slate-400">
                                        <i class="fa-solid fa-inbox text-3xl mb-2 block text-slate-300"></i>
                                        {{ __('ui.no_sensor_readings') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- Pagination Links --}}
                @if ($combinedReadings->hasPages())
                    <div class="pt-2">
                        {{ $combinedReadings->links() }}
                    </div>
                @endif
            </div>

        </div>
    </div>

    {{-- Script Chart.js & Copy Code --}}
    <script>
        function copyDeviceCode() {
            const code = document.getElementById('deviceCodeText').innerText;
            navigator.clipboard.writeText(code).then(() => {
                const btn = document.getElementById('copyBtnText');
                btn.innerText = 'Tersalin!';
                setTimeout(() => { btn.innerText = 'Salin'; }, 2000);
            });
        }

        function safeNum(val) {
            return val == null ? null : parseFloat(val);
        }

        function renderSparkline(canvasId, labels, data, label, strokeColor, fillColor, minVal = null, maxVal = null) {
            const canvas = document.getElementById(canvasId);
            if (!canvas) return;

            const ctx = canvas.getContext('2d');
            const gradient = ctx.createLinearGradient(0, 0, 0, canvas.clientHeight || 120);
            gradient.addColorStop(0, fillColor);
            gradient.addColorStop(1, 'rgba(255, 255, 255, 0.02)');

            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: label,
                        data: data.map(safeNum),
                        borderColor: strokeColor,
                        backgroundColor: gradient,
                        borderWidth: 2.2,
                        pointRadius: labels.length > 50 ? 0 : 2,
                        pointHoverRadius: 4,
                        pointBackgroundColor: '#fff',
                        pointBorderColor: strokeColor,
                        fill: true,
                        tension: 0.35
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        intersect: false,
                        mode: 'index'
                    },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: 'rgba(15, 23, 42, 0.9)',
                            padding: 8,
                            titleFont: { size: 11 },
                            bodyFont: { size: 11 }
                        }
                    },
                    scales: {
                        x: {
                            display: true,
                            grid: { display: false },
                            ticks: {
                                maxTicksLimit: 6,
                                color: '#94a3b8',
                                font: { size: 10 }
                            }
                        },
                        y: {
                            display: true,
                            min: minVal,
                            max: maxVal,
                            grid: {
                                color: 'rgba(226, 232, 240, 0.8)'
                            },
                            ticks: {
                                color: '#94a3b8',
                                font: { size: 10 },
                                maxTicksLimit: 5
                            }
                        }
                    }
                }
            });
        }

        document.addEventListener('DOMContentLoaded', function () {
            const chartLabels = @json($chartLama->pluck('reading_time')->map(fn($t) => \Carbon\Carbon::parse($t)->format($labelDateFormat)));

            const tempData = @json($chartLama->pluck('water_temperature'));
            const phData = @json($chartLama->pluck('ph'));
            const doData = @json($chartLama->pluck('dissolved_oxygen'));
            const turbData = @json($chartLama->pluck('turbidity_ntu'));
            const ecData = @json($chartLama->pluck('ec_s_m'));
            const tdsData = @json($chartLama->pluck('tds_ppm'));
            const tdsEcModData = @json($chartLama->pluck('tds_ec_mod'));
            const orpData = @json($chartLama->pluck('orp_mv'));

            renderSparkline('tempChart', chartLabels, tempData, 'Suhu Air (°C)', '#ef4444', 'rgba(239, 68, 68, 0.2)');
            renderSparkline('phChart', chartLabels, phData, 'pH', '#3b82f6', 'rgba(59, 130, 246, 0.2)', 0, 14);
            renderSparkline('doChart', chartLabels, doData, 'DO (mg/L)', '#10b981', 'rgba(16, 185, 129, 0.2)');
            renderSparkline('turbidityChart', chartLabels, turbData, 'Turbidity (NTU)', '#f59e0b', 'rgba(245, 158, 11, 0.2)');
            renderSparkline('ecChart', chartLabels, ecData, 'EC (µS/cm)', '#8b5cf6', 'rgba(139, 92, 246, 0.2)');
            renderSparkline('tdsChart', chartLabels, tdsData, 'TDS (ppm)', '#ec4899', 'rgba(236, 72, 153, 0.2)');
            renderSparkline('tdsEcModChart', chartLabels, tdsEcModData, 'TDS EC Mod (mg/L)', '#06b6d4', 'rgba(6, 182, 212, 0.2)');
            renderSparkline('orpChart', chartLabels, orpData, 'ORP (mV)', '#64748b', 'rgba(100, 116, 139, 0.2)');
        });
    </script>
</x-app-layout>
