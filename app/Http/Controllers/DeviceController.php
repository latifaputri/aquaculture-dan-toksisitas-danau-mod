<?php

namespace App\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use App\Http\Requests\StoreDeviceRequest;
use App\Models\SensorReading;

class DeviceController extends Controller
{
    public function index()
    {
        $devices = Device::where('user_id', Auth::id())
            ->select('id', 'device_code', 'name', 'location', 'description', 'created_at')
            ->latest()
            ->get();

        return view('devices.index', compact('devices'));
    }

    public function create()
    {
        return view('devices.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'device_code' => 'nullable|string|max:50|unique:devices,device_code',
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
        ]);

        $deviceCode = $request->filled('device_code')
            ? strtoupper(trim($request->device_code))
            : 'DEV-' . strtoupper(\Illuminate\Support\Str::random(8));

        $device = Device::create([
            'device_code' => $deviceCode,
            'name' => $request->name,
            'user_id' => Auth::id(),
            'description' => $request->description,
            'location' => $request->location,
        ]);

        return redirect()->route('devices.show', $device->id)
                        ->with([
                            'success' => 'Perangkat berhasil ditambahkan!',
                            'device_code' => $deviceCode
                        ]);
    }

    public function show($deviceId, Request $request)
    {
        $device = Device::where('id', $deviceId)
            ->select('id', 'device_code', 'name', 'location', 'description', 'user_id')
            ->firstOrFail();

        if ($device->user_id !== Auth::id()) {
            abort(403, 'Unauthorized');
        }

        // Ambil parameter filter / period (default: 24h)
        $period = $request->input('period', $request->input('filter', '24h'));

        $baseQuery = \App\Models\SensorReading::where('device_id', $device->id);

        $now = Carbon::now();
        switch ($period) {
            case '1h':
                $baseQuery->where('reading_time', '>=', $now->copy()->subHour());
                $periodLabel = '1 Jam Terakhir';
                break;
            case '24h':
            case 'daily':
                $baseQuery->where('reading_time', '>=', $now->copy()->subDay());
                $period = '24h';
                $periodLabel = '1 Hari / 24 Jam Terakhir';
                break;
            case '7d':
            case 'weekly':
                $baseQuery->where('reading_time', '>=', $now->copy()->subDays(7));
                $period = '7d';
                $periodLabel = '1 Minggu / 7 Hari Terakhir';
                break;
            case '30d':
            case 'monthly':
                $baseQuery->where('reading_time', '>=', $now->copy()->subDays(30));
                $period = '30d';
                $periodLabel = '1 Bulan / 30 Hari Terakhir';
                break;
            case 'yearly':
                $baseQuery->where('reading_time', '>=', $now->copy()->subYear());
                $period = 'yearly';
                $periodLabel = '1 Tahun Terakhir';
                break;
            case 'all':
            default:
                $period = 'all';
                $periodLabel = 'Semua Waktu';
                break;
        }

        // Ambil data untuk grafik (urutkan kronologis)
        $chartQuery = clone $baseQuery;
        $chartData = $chartQuery->latest('reading_time')
            ->limit(120)
            ->get()
            ->sortBy('reading_time')
            ->values();

        $hasDataInPeriod = $chartData->isNotEmpty();

        // Fallback jika periode spesifik kosong, tampilkan data terbaru agar grafik tetap informatif
        if (!$hasDataInPeriod && $period !== 'all') {
            $chartData = \App\Models\SensorReading::where('device_id', $device->id)
                ->latest('reading_time')
                ->take(20)
                ->get()
                ->sortBy('reading_time')
                ->values();
        }

        $chartLama = $chartData;
        $chartBaru = $chartData;

        // Ambil data untuk tabel dengan pagination
        $tableReadingLama = (clone $baseQuery)->latest('reading_time')
            ->paginate(20)
            ->withQueryString()
            ->fragment('sensor-table');

        $combinedReadings = $tableReadingLama;

        // Data pembacaan terbaru secara absolut
        $latestLama = \App\Models\SensorReading::where('device_id', $device->id)
            ->latest('reading_time')
            ->first();

        $latest = $latestLama ? (object) $latestLama->toArray() : null;

        $thresholds = [
            'ph' => ['min' => 6.5, 'max' => 8.5],
            'water_temperature' => ['min' => 20, 'max' => 30],
            'dissolved_oxygen' => ['min' => 4, 'max' => 10],
            'turbidity_ntu' => ['max' => 5],
            'ec_s_m' => ['max' => 0.005],
            'tds_ppm' => ['max' => 500],
            'orp_mv' => ['min' => 100, 'max' => 500],
        ];

        // === NOTIFIKASI: dari pembacaan sensor terbaru ===
        $notifications = [];

        if ($latestLama) {
            $timeStr = $latestLama->reading_time ? $latestLama->reading_time->format('d M Y H:i:s') : '';
            if ($latestLama->ph !== null && ($latestLama->ph < $thresholds['ph']['min'] || $latestLama->ph > $thresholds['ph']['max'])) {
                $notifications[] = "pH berada di luar batas normal ({$latestLama->ph}) pada {$timeStr}";
            }
            if ($latestLama->water_temperature !== null && ($latestLama->water_temperature < $thresholds['water_temperature']['min'] || $latestLama->water_temperature > $thresholds['water_temperature']['max'])) {
                $notifications[] = "Suhu air berada di luar batas normal ({$latestLama->water_temperature}°C) pada {$timeStr}";
            }
            if ($latestLama->dissolved_oxygen !== null && $latestLama->dissolved_oxygen < $thresholds['dissolved_oxygen']['min']) {
                $notifications[] = "Oksigen Terlarut rendah ({$latestLama->dissolved_oxygen} mg/L) pada {$timeStr}";
            }
            if ($latestLama->turbidity_ntu !== null && $latestLama->turbidity_ntu > $thresholds['turbidity_ntu']['max']) {
                $notifications[] = "Turbidity tinggi ({$latestLama->turbidity_ntu} NTU) pada {$timeStr}";
            }
            if ($latestLama->ec_s_m !== null && $latestLama->ec_s_m > $thresholds['ec_s_m']['max']) {
                $notifications[] = "Konduktivitas tinggi ({$latestLama->ec_s_m} us/m) pada {$timeStr}";
            }
            if ($latestLama->tds_ppm !== null && $latestLama->tds_ppm > $thresholds['tds_ppm']['max']) {
                $notifications[] = "TDS tinggi ({$latestLama->tds_ppm} PPM) pada {$timeStr}";
            }
            if ($latestLama->orp_mv !== null && ($latestLama->orp_mv < $thresholds['orp_mv']['min'] || $latestLama->orp_mv > $thresholds['orp_mv']['max'])) {
                $notifications[] = "ORP tidak ideal ({$latestLama->orp_mv} mV) pada {$timeStr}";
            }
        }

        return view('devices.show', compact(
            'device',
            'combinedReadings',
            'notifications',
            'chartLama',
            'chartBaru',
            'period',
            'periodLabel',
            'hasDataInPeriod',
            'latest'
        ));
    }

    public function edit(Device $device)
    {
        if ($device->user_id !== Auth::id()) {
            abort(403);
        }
        return view('devices.edit', compact('device'));
    }

    public function update(Request $request, Device $device)
    {
        if ($device->user_id !== Auth::id()) {
            abort(403);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
        ]);

        $device->update($request->only(['name', 'description', 'location']));

        return redirect()->route('devices.show', $device->id)
                        ->with('success', 'Device updated successfully!');
    }

    public function destroy(Device $device)
    {
        if ($device->user_id !== Auth::id()) {
            abort(403);
        }

        $device->delete();

        return redirect()->route('devices.index')
                        ->with('success', 'Perangkat berhasil dihapus!');
    }

    public function latestReadings(Device $device)
    {
        if ($device->user_id !== Auth::id()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $readings = SensorReading::where('device_id', $device->id)
            ->select('reading_time', 'env_temperature', 'water_temperature', 'ph', 'dissolved_oxygen', 'turbidity_ntu', 'ec_s_m', 'tds_ppm', 'tds_ec_mod', 'orp_mv', 'risk_level')
            ->orderBy('reading_time', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($reading) {
                return [
                    'time' => $reading->reading_time->format('d-m-Y H:i:s'),
                    'env_temperature' => $reading->env_temperature,
                    'water_temperature' => $reading->water_temperature,
                    'ph' => $reading->ph,
                    'do' => $reading->dissolved_oxygen,
                    'turbidity_ntu' => $reading->turbidity_ntu,
                    'ec_s_m' => $reading->ec_s_m,
                    'tds_ppm' => $reading->tds_ppm,
                    'tds_ec_mod' => $reading->tds_ec_mod,
                    'orp_mv' => $reading->orp_mv,
                    'risk' => $reading->risk_level
                ];
            });

        return response()->json($readings);
    }
}
