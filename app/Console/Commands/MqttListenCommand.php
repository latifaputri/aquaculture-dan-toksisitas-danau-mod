<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use App\Models\Device;
use App\Models\SensorReading;
use Illuminate\Support\Facades\Log;

class MqttListenCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'mqtt:listen
                            {--topic= : Topic MQTT yang ingin didengarkan}
                            {--host= : Host broker MQTT}
                            {--port= : Port broker MQTT}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Mendengarkan data sensor aquaculture via MQTT broker dan menyimpannya ke database';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $host = $this->option('host') ?: config('mqtt.host', 'broker.emqx.io');
        $port = (int) ($this->option('port') ?: config('mqtt.port', 1883));
        $topic = $this->option('topic') ?: config('mqtt.topic', 'aquaculture/sensor-data');
        $clientId = config('mqtt.client_id', 'laravel_aqua_' . substr(md5((string) microtime()), 0, 8));

        $this->info("=================================================");
        $this->info("   STAS-RG AQUACULTURE - MQTT LISTENER DAEMON   ");
        $this->info("=================================================");
        $this->line("Broker Host : <fg=cyan>{$host}:{$port}</>");
        $this->line("Topik       : <fg=yellow>{$topic}</>");
        $this->line("Client ID   : <fg=gray>{$clientId}</>");
        $this->line("Menghubungkan ke broker...");

        try {
            $mqtt = new MqttClient($host, $port, $clientId);

            $settings = (new ConnectionSettings())
                ->setKeepAliveInterval(config('mqtt.keep_alive', 60))
                ->setConnectTimeout(10)
                ->setSocketTimeout(30);

            if (config('mqtt.username')) {
                $settings = $settings
                    ->setUsername(config('mqtt.username'))
                    ->setPassword(config('mqtt.password'));
            }

            $mqtt->connect($settings, config('mqtt.clean_session', true));

            $this->info("[OK] Berhasil terhubung ke broker MQTT!");
            $this->info("[OK] Berlangganan (Subscribe) ke topik: {$topic}");
            $this->comment("Menunggu pesan sensor masuk... (Tekan Ctrl+C untuk berhenti)\n");

            $mqtt->subscribe($topic, function (string $recvTopic, string $message) {
                $now = date('Y-m-d H:i:s');
                $this->line("<fg=gray>[{$now}]</> <fg=cyan>[MQTT IN]</> Topik: <fg=yellow>{$recvTopic}</>");

                try {
                    $payload = json_decode($message, true);

                    if (!is_array($payload)) {
                        $this->warn("  [!] Format JSON tidak valid: {$message}");
                        return;
                    }

                    if (empty($payload['device_code'])) {
                        $this->warn("  [!] device_code kosong dalam pesan.");
                        return;
                    }

                    $deviceCode = trim((string) $payload['device_code']);
                    $device = Device::where('device_code', $deviceCode)->first();

                    if (!$device) {
                        $this->error("  [X] Perangkat dengan kode [{$deviceCode}] tidak ditemukan di database.");
                        return;
                    }

                    // Siapkan data pembacaan sensor
                    $insertData = [
                        'device_id'         => $device->id,
                        'water_temperature' => isset($payload['water_temperature']) ? (float) $payload['water_temperature'] : null,
                        'ph'                => isset($payload['ph']) ? (float) $payload['ph'] : null,
                        'dissolved_oxygen'  => isset($payload['dissolved_oxygen']) ? (float) $payload['dissolved_oxygen'] : null,
                        'turbidity_ntu'     => isset($payload['turbidity_ntu']) ? (float) $payload['turbidity_ntu'] : null,
                        'ec_s_m'            => isset($payload['ec_s_m']) ? (float) $payload['ec_s_m'] : null,
                        'tds_ppm'           => isset($payload['tds_ppm']) ? (float) $payload['tds_ppm'] : null,
                        'tds_ec_mod'        => isset($payload['tds_ec_mod']) ? (float) $payload['tds_ec_mod'] : null,
                        'orp_mv'            => isset($payload['orp_mv']) ? (float) $payload['orp_mv'] : null,
                        'risk_level'        => isset($payload['risk_level']) ? (float) $payload['risk_level'] : 0.0,
                        'reading_time'      => !empty($payload['reading_time']) ? \Carbon\Carbon::parse($payload['reading_time']) : now(),
                    ];

                    // Cek jika kolom env_temperature ada di tabel
                    if (\Illuminate\Support\Facades\Schema::hasColumn('sensor_readings', 'env_temperature')) {
                        $insertData['env_temperature'] = isset($payload['env_temperature']) ? (float) $payload['env_temperature'] : null;
                    }

                    $reading = SensorReading::create($insertData);

                    $this->info("  [V] Tersimpan untuk [{$device->name}] (ID: {$reading->id}) -> Suhu: {$reading->water_temperature}°C | pH: {$reading->ph} | DO: {$reading->dissolved_oxygen} | Turb: {$reading->turbidity_ntu}");
                } catch (\Throwable $e) {
                    $this->error("  [ERR] Terjadi kesalahan: " . $e->getMessage());
                    Log::error("MQTT Processing Error: " . $e->getMessage(), ['exception' => $e]);
                }
            }, config('mqtt.qos', 0));

            // Jalankan loop event MQTT
            $mqtt->loop(true);

            $mqtt->disconnect();
        } catch (MqttClientException $e) {
            $this->error("[ERROR MQTT] " . $e->getMessage());
            return 1;
        } catch (\Throwable $e) {
            $this->error("[ERROR SYSTEM] " . $e->getMessage());
            return 1;
        }

        return 0;
    }
}
