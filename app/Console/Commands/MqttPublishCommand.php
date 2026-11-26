<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\ConnectionSettings;

class MqttPublishCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'mqtt:publish
                            {--device=DEV-9TQZXJVL : Device code}
                            {--host= : MQTT Broker host}
                            {--port= : MQTT Broker port}
                            {--topic= : Topic to publish to}
                            {--temp=28.5 : Water temperature in C}
                            {--ph=7.2 : pH level}
                            {--do=6.5 : Dissolved Oxygen in mg/L}
                            {--turb=3.5 : Turbidity in NTU}
                            {--ec=420 : EC in uS/cm}
                            {--tds=210 : TDS in ppm}
                            {--orp=280 : ORP in mV}
                            {--days-ago=0 : Mundurkan waktu pembacaan sekian hari (untuk uji filter waktu)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Kirim data sensor tiruan (mock) ke MQTT broker untuk pengujian';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $host = $this->option('host') ?: config('mqtt.host', 'broker.emqx.io');
        $port = (int) ($this->option('port') ?: config('mqtt.port', 1883));
        $topic = $this->option('topic') ?: config('mqtt.topic', 'aquaculture/sensor-data');
        $clientId = 'laravel_pub_tester_' . substr(md5((string) microtime()), 0, 6);

        $daysAgo = (int) $this->option('days-ago');
        $readingTime = $daysAgo > 0 ? now()->subDays($daysAgo)->toDateTimeString() : now()->toDateTimeString();

        $payload = [
            'device_code'       => (string) $this->option('device'),
            'env_temperature'   => 0.00,
            'water_temperature' => (float) $this->option('temp'),
            'ph'                => (float) $this->option('ph'),
            'dissolved_oxygen'  => (float) $this->option('do'),
            'turbidity_ntu'     => (float) $this->option('turb'),
            'ec_s_m'            => (float) $this->option('ec'),
            'tds_ppm'           => (float) $this->option('tds'),
            'tds_ec_mod'        => round(((float) $this->option('tds')) * 0.95, 1),
            'orp_mv'            => (float) $this->option('orp'),
            'risk_level'        => 0.00,
            'reading_time'      => $readingTime,
        ];

        $jsonPayload = json_encode($payload);

        $this->info("Menghubungkan ke broker {$host}:{$port}...");

        try {
            $mqtt = new MqttClient($host, $port, $clientId);

            $settings = (new ConnectionSettings())
                ->setConnectTimeout(5)
                ->setSocketTimeout(10);

            if (config('mqtt.username')) {
                $settings = $settings
                    ->setUsername(config('mqtt.username'))
                    ->setPassword(config('mqtt.password'));
            }

            $mqtt->connect($settings, true);

            $this->info("Mengirim payload ke topik [{$topic}]:");
            $this->line($jsonPayload);

            $mqtt->publish($topic, $jsonPayload, config('mqtt.qos', 0));
            $mqtt->disconnect();

            $this->info("[OK] Berhasil terkirim!");
        } catch (\Throwable $e) {
            $this->error("[ERR] Gagal mengirim: " . $e->getMessage());
            return 1;
        }

        return 0;
    }
}
