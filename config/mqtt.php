<?php

return [
    /*
    |--------------------------------------------------------------------------
    | MQTT Configuration
    |--------------------------------------------------------------------------
    |
    | Pengaturan koneksi ke MQTT Broker untuk monitoring sensor aquaculture.
    | Default host menggunakan broker publik jika belum dikonfigurasi.
    |
    */

    'host' => env('MQTT_HOST', 'broker.emqx.io'),
    'port' => (int) env('MQTT_PORT', 1883),
    'client_id' => env('MQTT_CLIENT_ID', 'laravel_aqua_' . substr(md5(gethostname() . microtime()), 0, 8)),
    'username' => env('MQTT_USERNAME', null),
    'password' => env('MQTT_PASSWORD', null),
    'clean_session' => (bool) env('MQTT_CLEAN_SESSION', true),
    'topic' => env('MQTT_TOPIC', 'aquaculture/sensor-data'),
    'qos' => (int) env('MQTT_QOS', 0),
    'keep_alive' => (int) env('MQTT_KEEP_ALIVE', 60),
    'use_tls' => (bool) env('MQTT_USE_TLS', false),
];
